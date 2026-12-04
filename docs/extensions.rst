Extension Policy
================

Required extensions
-------------------

From ``composer.json``:

- ``ext-ctype``
- ``ext-curl``
- ``ext-fileinfo``
- ``ext-filter``
- ``ext-openssl``

Suggested extensions/packages
-----------------------------

- ``ext-grpc`` for native gRPC transport
- ``grpc/grpc`` for generated PHP gRPC clients
- ``infocyph/runwire`` for optional host-runtime binding (supported 4.0.1+ 4.x)
- ``ext-mbstring`` for robust charset conversion
- ``ext-posix`` for best-effort Unix sendmail process-group cleanup
- ``ext-iconv`` as charset fallback when mbstring is unavailable
- ``ext-imap`` for optional address parsing and UTF7-IMAP fallback helpers
- ``ext-sodium`` only for Ed25519-SHA256 DKIM signing and verification

``ext-pcntl`` is deliberately neither required nor suggested. TalkingBytes does
not install signal handlers or use fork-based protocol concurrency. Worker and
supervisor signal ownership belongs to the host runtime.

Cold capability behavior
------------------------

Optional capabilities are selected lazily.

- HTTP and webhook graphs do not require or initialize native gRPC packages.
- basic outbound email and SMTP composition do not require IMAP, POSIX, PCNTL,
  or Sodium.
- RSA-SHA256 DKIM uses OpenSSL and does not require Sodium.
- Ed25519-SHA256 DKIM checks for Sodium only when that algorithm is selected and
  fails with a clear runtime error when it is unavailable.
- generated/native gRPC adapters are not probed by unrelated HTTP, webhook, or
  email graphs.
- IMAP helper fallbacks are evaluated only by mailbox code that needs them.
- MIME headers remain parseable without iconv. Encoded words use the available
  charset converter; when neither iconv nor mbstring can convert a charset,
  the decoded source bytes are preserved.
- POSIX sendmail process-group hardening is opportunistic; the portable direct
  child termination path remains available when POSIX functions are absent.

The CI optional-capability coldness gate runs with unloadable ``ext-grpc``,
``ext-imap``, and ``ext-posix`` disabled and exercises unrelated protocol
graphs. Hosted PHP builds may compile PCNTL or Sodium in; the same gate therefore
also enforces that no runtime PCNTL calls exist and that Sodium calls remain
confined to the Ed25519 DKIM implementation.

Fallback behavior
-----------------

Parser, mailbox, and process helpers degrade gracefully when optional extensions
are unavailable. Optional capability failure must remain local to the feature
that was explicitly selected; importing or constructing an unrelated protocol
graph must not trigger extension or package probes.
