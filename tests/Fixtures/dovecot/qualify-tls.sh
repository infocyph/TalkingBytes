#!/usr/bin/env bash
set -Eeuo pipefail
umask 077
tls_root="$(mktemp -d "${RUNNER_TEMP:-/tmp}/tb-dovecot-tls.XXXXXXXX")"
worker=""
mkdir -p build
ready=build/dovecot-idle-ready
cleanup() {
  if [[ -n "$worker" ]]; then kill "$worker" 2>/dev/null || :; wait "$worker" 2>/dev/null || :; fi
  docker logs tb-dovecot-tls || :
  docker rm -f tb-dovecot-tls >/dev/null 2>&1 || :
  rm -f "$ready"
  rm -rf "$tls_root"
}
trap cleanup EXIT
rm -f "$ready"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=localhost' -addext 'subjectAltName=DNS:localhost' -keyout "$tls_root/key.pem" -out "$tls_root/cert.pem" >/dev/null 2>&1
cat > "$tls_root/dovecot.conf" <<'CONF'
protocols = imap pop3
listen = *
ssl = required
ssl_cert = </tls/cert.pem
ssl_key = </tls/key.pem
disable_plaintext_auth = yes
mail_location = maildir:~/Maildir
auth_mechanisms = plain login
passdb {
  driver = pam
}
userdb {
  driver = passwd
}
first_valid_uid = 1000
CONF
docker rm -f tb-dovecot >/dev/null
docker run -d --name tb-dovecot-tls -p 127.0.0.1:11430:143 -p 127.0.0.1:11110:110 -p 127.0.0.1:11993:993 -p 127.0.0.1:11995:995 -v "$tls_root:/tls:ro" tb-dovecot /usr/sbin/dovecot -F -c /tls/dovecot.conf
seed() {
  printf 'From: billing@example.test\r\nTo: labmail@example.test\r\nSubject: TLS fixture\r\nMessage-ID: <%s@example.test>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain\r\n\r\nFixture\r\n' "$1" |
    docker exec -i -u labmail tb-dovecot-tls sh -c 'cat > "/home/labmail/Maildir/tmp/$1" && mv "/home/labmail/Maildir/tmp/$1" "/home/labmail/Maildir/new/$1"' sh "$1"
}
seed initial
started=0
for i in $(seq 1 30); do
  if openssl s_client -connect localhost:11993 -servername localhost -CAfile "$tls_root/cert.pem" -verify_return_error </dev/null >/dev/null 2>&1; then started=1; break; fi
  sleep 1
done
test "$started" = 1
python3 - "$tls_root/cert.pem" <<'PY'
import imaplib
import poplib
import ssl
import sys

context = ssl.create_default_context(cafile=sys.argv[1])
with imaplib.IMAP4_SSL("localhost", 11993, ssl_context=context, timeout=5) as imap:
    imap.login("labmail", "fixture-only-password")
    assert imap.select("INBOX", readonly=True) == ("OK", [b"1"])
pop = poplib.POP3_SSL("localhost", 11995, context=context, timeout=5)
try:
    pop.user("labmail")
    pop.pass_("fixture-only-password")
    assert pop.stat()[0] == 1
finally:
    pop.quit()
PY
export RUN_DOVECOT_TLS=1
args=(--configuration=vendor/infocyph/phpforge/resources/pest.xml --bootstrap=vendor/autoload.php --fail-on-skipped tests/DovecotTlsIntegrationTest.php)
vendor/bin/pest "${args[@]}" --filter='rejects untrusted'
php -d "openssl.cafile=$tls_root/cert.pem" vendor/bin/pest "${args[@]}" --filter='qualifies trusted'
php -d "openssl.cafile=$tls_root/cert.pem" vendor/bin/pest "${args[@]}" --filter='receives an IDLE arrival' &
worker=$!
for i in $(seq 1 100); do
  if [[ -f "$ready" ]]; then break; fi
  kill -0 "$worker"
  sleep 0.1
done
test -f "$ready"
sleep 2
seed arrival
wait "$worker"
worker=""
