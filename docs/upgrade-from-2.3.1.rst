Upgrading from TalkingBytes 2.3.1
=================================

This guide describes the changes from 2.3.1 to 2.4.0. Review
:doc:`release-notes-2.4` before deploying.

Runtime and optional integrations
---------------------------------

PHP 8.4 remains the minimum; the hosted matrix covers 8.4, 8.5 and 8.6.
The required extensions are ctype, curl, fileinfo, filter and openssl. Runwire is
optional; applications using its binding must upgrade to the supported 4.0.1+
4.x line. Unbound applications need not install Runwire. Keep borrowed scopes
open throughout operations; see :doc:`runwire-integration`.
Native gRPC remains optional. Both packaged and versioned native CI lanes
passed with ext-grpc and grpc/grpc 1.86.0 and google/protobuf 5.36.2. These
are tested versions, not new mandatory dependencies for ordinary installs.
Use a provider-enabled compatible extension rather than compiling at runtime;
see :doc:`grpc/native`.

Security and protocol behavior
------------------------------

Strict HTTP private-network blocking now requires cURL prerequisite callback
support and validates the connected IP and port against the admitted DNS
snapshot before sending HTTP payloads. Explicit proxies, conflicting Host
headers, unresolved hosts and known IPv6 translation/transition prefixes are
rejected in strict mode. Applications using private destinations or custom
network translation must review their egress policy; do not disable strict
validation merely to work around an admission failure. See :doc:`http/security`.
Concurrent requests continue not to follow redirects. Use the single-request
transport for validated redirect chains.

IMAP capabilities are refreshed after authentication when needed. MOVE uses
the native command or UID-scoped expunge fallback; absence of both capabilities
fails closed rather than performing a broad expunge. Requalify provider-specific
mailbox behavior and TLS trust settings. See :doc:`email/imap-mailbox`.

MIME identity transfer encodings retain their original body bytes, including
bare CR and LF. Header and multipart delimiter parsing no longer rewrites
attachment contents while accepting supported line-ending formats.

Spool paths must be local and trusted. Keep directories inaccessible to
untrusted writers, configure distinct source/processing/success/failure
locations, and plan explicit recovery of crashed claims. No exactly-once
delivery guarantee is introduced. See :doc:`email/spool-receiver`.

Default dependencies and public contracts
-----------------------------------------

Optional parser, sendmail configuration and gRPC response metadata parameters
now resolve omitted defaults at their owning construction boundary. Existing
valid positional and named calls remain accepted; explicit null requests the
default for the affected parameters. Stored metadata and parser dependencies
remain non-null. Reflection-based factories that inspect parameter types or
default objects should update their assumptions. No new mandatory arguments
are introduced for these public entry points.

Qualification
-------------

Run the supported upstream matrix, native protocol and security fixtures,
and the integrating application's representative workloads before deployment.
The upstream local sustained HTTP benchmark is not a production capacity
claim. Published-package consumer qualification is separate from upstream
CI; record the exact package versions, workload and outcomes. See
:doc:`release-checklist` and :doc:`performance`.
