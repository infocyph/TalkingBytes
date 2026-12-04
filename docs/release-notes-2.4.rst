TalkingBytes 2.4.0
==================

Release scope
-------------

TalkingBytes 2.4.0 modernizes the optional integrations, hardens protocol
boundaries and reduces unnecessary runtime work while retaining the existing
public protocol entry points. Read :doc:`upgrade-from-2.3.1` before upgrading,
especially if using Runwire, strict HTTP policies or reflection-based factories.

Runtime and integration changes
-------------------------------

- PHP 8.4 remains the minimum; hosted QA and static analysis cover PHP 8.4,
  8.5 and 8.6 with supported dependency resolution modes.
- The required extensions are ctype, curl, fileinfo, filter and openssl.
- Optional Runwire bindings target the supported 4.0.1+ 4.x line. Applications
  using earlier Runwire integration versions must migrate; unbound use does
  not require Runwire.
- Native gRPC remains optional. Hosting-style packaged and versioned extension
  lanes independently exercise the real native call objects with version
  1.86.0. No runtime extension compilation is required by TalkingBytes.

Protocol and security changes
-----------------------------

- Strict HTTP admission validates the actual connected peer and port before
  HTTP payload transmission, rejects conflicting Host headers and proxies,
  and conservatively rejects known translation/transition address ranges.
  Redirect validation, credential provenance and bounded transfers remain
  explicit security boundaries.
- Empty final HTTP header blocks replace informational headers, including
  cookies. MIME header decoding remains available when iconv is absent.
- Outbound mailbox local parts reject malformed UTF-8 before transport.
- MIME message and multipart splitting preserve identity-encoded attachment
  bytes, including bare CR, bare LF and binary data.
- IMAP refreshes authenticated capabilities and uses native MOVE or UID-scoped
  fallback; it refuses unsafe broad expunge. Shared IMAP/POP3 deadline handling
  fails closed when a socket timeout cannot be enforced.
- SMTP, MIME, DKIM and spool behavior have expanded regression and independent
  peer coverage. Spool publication and recovery require trusted local
  directories and do not provide exactly-once delivery.
- Native gRPC qualification covers unary and all streaming shapes, trusted and
  untrusted TLS, hostname rejection, native status mapping, deadlines,
  cancellation and clean process shutdown. Webhook tamper and replay controls
  retain explicit verification and replay-store boundaries.
- Optional default dependencies are resolved at their owning construction
  boundary. Explicit null selects the default for affected parameters;
  reflection-visible signatures/defaults may differ from 2.3.1.

Structure and performance
-------------------------

The concurrent HTTP failure settlement, pool counters, dispatcher construction,
header replacement validation and mailbox timeout handling avoid duplicated
work while preserving protocol ownership. Existing public extension and value
types are retained where they represent meaningful contracts. The 2% sustained
HTTP unbound regression gate remains unchanged. See :doc:`performance` for
checkpoint results and hosted variance; these are not production capacity
claims.

Qualification evidence
----------------------

The implementation checkpoint
``360933190500f9225a57096ab721dd61888db3a2`` passed
`run 47279351572 <https://github.com/infocyph/TalkingBytes/actions/runs/47279351572>`_
with 24 successful jobs, zero failures and two non-applicable skips.
Release acceptance recorded 542 tests and 3,140 assertions; each native gRPC
lane passed three tests and 55 assertions. PHPStan, Psalm, the QA matrix,
dependency advisory audit, Dovecot, Mailpit, optional capability checks,
documentation and sustained performance passed. The development toolchain
reports one abandoned transitive package, with zero security advisories.

These results identify the verified implementation checkpoint, not a claim
that a later commit or published package has already been certified. The
final release head requires green checks; published-package consumer
qualification is performed separately before application rollout. See
:doc:`release-checklist`.
