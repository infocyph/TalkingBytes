#!/usr/bin/env bash
set -Eeuo pipefail

docker build -t tb-dovecot tests/Fixtures/dovecot
docker run -d --name tb-dovecot -p 127.0.0.1:11430:143 -p 127.0.0.1:11110:110 tb-dovecot
docker exec tb-dovecot dovecot --version

for i in $(seq 1 12); do
  printf 'From: billing@example.test\r\nTo: labmail@example.test\r\nSubject: Lab invoice %s\r\nMessage-ID: <invoice-%s@example.test>\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nInvoice %s\r\n.dot-prefixed line\r\n' "$i" "$i" "$i" |
    docker exec -i -u labmail tb-dovecot sh -c 'cat > "/home/labmail/Maildir/tmp/$1" && mv "/home/labmail/Maildir/tmp/$1" "/home/labmail/Maildir/new/$1"' sh "fixture-$i"
done

python3 - <<'PY'
import imaplib
import poplib
import socket
import time

for attempt in range(30):
    try:
        with socket.create_connection(("127.0.0.1", 11430), 1), socket.create_connection(("127.0.0.1", 11110), 1):
            break
    except OSError:
        time.sleep(1)
else:
    raise RuntimeError("Dovecot did not become ready")

with imaplib.IMAP4("127.0.0.1", 11430, timeout=5) as imap:
    imap.login("labmail", "fixture-only-password")
    status, capabilities = imap.capability()
    print("Independent authenticated IMAP capabilities:", capabilities)
    assert status == "OK" and {b"MOVE", b"UIDPLUS"} & set(b" ".join(capabilities).split())
    assert imap.select("INBOX", readonly=True) == ("OK", [b"12"])

pop = poplib.POP3("127.0.0.1", 11110, timeout=5)
try:
    pop.user("labmail")
    pop.pass_("fixture-only-password")
    assert pop.stat()[0] == 12
finally:
    pop.quit()
PY

RUN_DOVECOT_INTEGRATION=1 vendor/bin/pest \
  --configuration=vendor/infocyph/phpforge/resources/pest.xml \
  --bootstrap=vendor/autoload.php --fail-on-skipped --filter='qualifies POP3' tests/DovecotIntegrationTest.php
RUN_DOVECOT_INTEGRATION=1 vendor/bin/pest \
  --configuration=vendor/infocyph/phpforge/resources/pest.xml \
  --bootstrap=vendor/autoload.php --fail-on-skipped --filter='authenticated IMAP|invalid IMAP credentials' tests/DovecotIntegrationTest.php

python3 - <<'PY'
import imaplib

def message_ids(client, folder):
    status, count = client.select(folder, readonly=True)
    assert status == "OK"
    status, uids = client.uid("search", None, "ALL")
    assert status == "OK"
    ids = set()
    for uid in uids[0].split():
        status, parts = client.uid("fetch", uid, "(BODY.PEEK[HEADER.FIELDS (MESSAGE-ID)])")
        assert status == "OK"
        for part in parts:
            if isinstance(part, tuple):
                ids.add(part[1].decode().strip().split(": ", 1)[1])
    assert len(ids) == int(count[0])
    return ids

with imaplib.IMAP4("127.0.0.1", 11430, timeout=5) as imap:
    imap.login("labmail", "fixture-only-password")
    expected = {f"<invoice-{i}@example.test>" for i in range(1, 13)}
    assert message_ids(imap, "INBOX") == expected - {"<invoice-2@example.test>"}
    assert message_ids(imap, "LabArchive") == {"<invoice-2@example.test>", "<invoice-3@example.test>"}
    print("Independent message identity and unrelated source retention verified")
PY
