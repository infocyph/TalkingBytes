TalkingBytes Documentation
==========================

TalkingBytes is a transport-agnostic communication toolkit for PHP.

It provides:

- outbound and inbound email (SMTP, sendmail, spool, IMAP, POP3, parser)
- cURL-native HTTP client with retry, streaming, fakes, and concurrency
- webhook sender/receiver with HMAC verification and replay protection
- gRPC callback/generated/native adapters with streaming, retry, inbound dispatch, and fakes
- shared middleware pipeline, event bus, testing transports, and resilience primitives

.. toctree::
   :maxdepth: 2
   :caption: Start Here

   getting-started
   architecture

.. toctree::
   :maxdepth: 2
   :caption: Modules

   email/index
   http/index
   webhook/index
   grpc/index

.. toctree::
   :maxdepth: 2
   :caption: Cross-Cutting

   events
   middleware-and-resilience
   resolved-composition
   runwire-integration
   testing
   security
   performance
   extensions
   naming
   release-checklist
   upgrade-from-2.3.1
   release-notes-2.2
   release-notes-2.3
   release-notes-2.3.1
   release-notes-2.4
