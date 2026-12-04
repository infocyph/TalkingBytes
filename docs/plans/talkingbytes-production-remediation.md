# TalkingBytes production remediation

Baseline: main be6ca68deb31f730054122a421fe0a400a99a227, latest release 2.3.1. Release target 2.4.0.
Sources: [feedback](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/talkingbytes.md), [engineering rules](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), [CI baseline](https://github.com/infocyph/TalkingBytes/actions/runs/46229615984).

Baseline 458 tracked files, 305 source; CI 12 pass/11 fail/1 skip; PHPStan 438 and Psalm 1489 on each PHP 8.4–8.6. Rector redundant statusGroup lower bound; grpc/grpc 1.82.0 security advisory PKSA-pwrg-9hf1-r8jr; MSG-001 post-auth IMAP capability refresh gap. Exact playground inventory and reproduction pending.

## Execution

One logical batch per commit; 50–100 analyzer findings per sub-batch, shared roots deduplicated. GitHub hosted Actions only. Update all Composer and other dependency/tool versions to latest secure compatible releases; record exceptions and evidence. Preserve PHP 8.4–8.6 compatibility, optional coldness, public contracts and peer identity. No vendor patches, new skips, weakened assertions, security overrides, revision pins or auto-merge. Keep tracker synchronized; distinguish implementation from verification.

| Batch | Scope | Status |
| --- | --- | --- |
| B01 | Latest dependencies, runtime/tool versions, secure gRPC | Verified audit and dependency matrix at 26df1fa; native extension 1.86.0 installed successfully |
| B02 | Rector and QA | Verified all six QA lanes at 26df1fa |
| B03 | MSG-001 IMAP authenticated capabilities, safe MOVE | Verified independent Dovecot MOVE/UID reconciliation, TLS/IDLE at 26df1fa |
| B04 | PHPStan | Verified zero PHPStan on PHP 8.4–8.6 at 26df1fa |
| B05 | Psalm throws and overrides | Verified zero Psalm on PHP 8.4–8.6 at 26df1fa |
| B06 | Psalm types and control flow | Verified zero Psalm on PHP 8.4–8.6 at 26df1fa |
| B07 | Psalm taint and security boundaries | Verified upstream zero taint and security regression suite at 26df1fa; published consumer evidence B18 |
| B08 | MSG-TB-002 mailbox and SMTP wire tests | Verified independent Dovecot and Mailpit at 26df1fa |
| B09 | MIME, DKIM, spool | Verified MIME/DKIM/spool regression and independent spool process suite at 26df1fa |
| B10 | MSG-TB-003 HTTP peer binding and redirects | Verified upstream strict peer binding, redirect and proxy regressions at 26df1fa; consumer evidence B18 |
| B11 | Retry, resilience, deadlines, cancellation | Verified retry/resilience/deadline/cancellation regressions at 26df1fa |
| B12 | Runwire 4 integration present/absent | Verified Runwire present/absent and optional coldness at 26df1fa |
| B13 | MSG-TB-004 native gRPC and inbound dispatch | Verified at 26df1fa: all native call shapes, TLS trust/hostname, UNIMPLEMENTED, deadlines/cancellation and clean shutdown; 3 tests / 55 assertions |
| B14 | Webhook signing and replay | Verified webhook signing/tamper/replay regressions at 26df1fa |
| B15 | Structural simplification and complexity | P1/P2 implementation and P3 compatible cleanup complete; final-head qualification pending |
| B16 | Hot-path and sustained performance | B15E/B16C verified against 2.3.1 at d5a1dd3; final-head gate pending |
| B17 | Docs and migration | Upgrade guide and historical release-note corrections added; final documentation verification pending |
| B18 | All hosted CI, consumer qualification, release | Upstream green 3609331; final docs/cleanup, warm cache and post-publication consumer evidence pending |

## Engineering evidence (EXEC-01/02/03)

CORE: preserve contracts and ownership; FLOW: resolve root causes and verify gates; PERF: baseline 2.3.1 and measure successful sustained RPM, latency, memory; COMPAT: supported PHP and protocol contracts; TYPE: strict types and validated boundaries; STRUCT: cohesive ownership, complexity 80/class and 12/function; REQUEST: correct URI and serialization; MEM: bounded resources; SEC: identity, TLS, taint and replay; DATA: safe retries and remote I/O; OBS: redacted events; CONFIG: secure current dependencies, autoloading and extension declarations; OPS: cancellation, worker lifecycle and bounded concurrency. All individual compliance checks pending until evidence is recorded.

### B01 evidence
Runwire ^4.0.1; ext-filter declared; grpc/grpc ^1.86.0, native extension 1.86.0, google/protobuf ^5.36.2, grpcio 1.86.0; Python peer 3.14; Sphinx 9.2.0, PHP domain 0.15.3, design 0.8.0; existing book theme 1.4.0 and copybutton 0.5.2 retained (latest identified). Actions checkout v7 and setup-php v2 track current major tags; upload-artifact and setup-python v7. PHP 8.5 integration/performance lanes retained for comparable results and native-extension compatibility; shared QA/analysis includes 8.6. No Composer security override. Compatibility, installation, and runtime tests pending.

### B02 initial QA
Removed redundant status-group lower bound after positive status validation (Rector ReduceAlwaysFalseIfOrRector). Full QA pending.

### B03A MSG-001
Authenticated capability snapshot replaces pre-authentication capabilities. Use a tagged successful capability response if provided; otherwise explicitly refresh and require OK. Scripted peers cover new UIDPLUS after authentication, stale MOVE/UIDPLUS removal, native MOVE with tagged capability, parser normalization and unrelated tags. UID-scoped EXPUNGE fallback unchanged. Independent Dovecot qualification and full hosted tests pending.

### B05A
Hosted run 47118390032: 437 PHPStan, 1467 Psalm; 510 tests / 2612 assertions in release detail; all six QA lanes, Runwire present/absent, docs and Mailpit passed. Native gRPC Composer/Python install succeeded; requested extension 1.86.0 build failed and fell back to 1.85.4, two native tests passed but process exited 139. Do not waive crash. Added 67 exact diagnostic-mapped mailbox Override attributes; hosted verification pending.

### B04A
Added 76 iterable parameter/return annotations in generated/native gRPC fixtures and benchmark, refined captured metadata shapes. Preserve all assertions and native signatures. Hosted verification pending; annotation count is not confirmed finding reduction.

### B13A
Run 47118390032 job 144295667840: GCC 15 rejects direct bmi2intrin.h inclusion while building ext-grpc 1.86.0; setup-php falls back to 1.85.4, then native tests pass assertions but exit 139. Try Clang for extension build; require actual ext-grpc >=1.86.0 rather than silently accepting fallback. No vendor changes, skipped checks or ignored exit codes. Verify on hosted runner; crash cause remains open until confirmed.

### B05B
Mapped 52 direct mailbox exception findings to 34 method-level throws annotations in IMAP, POP3 and socket runtime. Existing signatures and behavior preserved. Generic Throwable rethrow diagnostics remain pending precise trace; hosted verification pending.

### B13B
Run 47119525954 job 144299530090 reproduced GCC 15 build error; version guard correctly rejected fallback 1.85.4. setup-php 2.40.0 source.sh invokes configure and make via sudo and passes extension-specific CONFIGURE_PREFIX_OPTS. Use GRPC_CONFIGURE_PREFIX_OPTS to pass compiler variables across sudo. Retain exact extension version check and native test exit status. Hosted result pending.

### B05C
Run 47119946422: PHPStan 356 (down 81), Psalm 1391 (down 76), all six QA lanes green. Targeted 59 direct HTTP request, multipart, curl configuration and request security exceptions with 26 method-level throws contracts. No generic Throwable declarations or runtime behavior changes. Hosted verification pending.

### B05D
Targeted 66 direct attachment, DKIM and SMTP exception findings using 34 method-level throws contracts. Existing security and input guards remain intact; hosted verification pending.

### B05E
Targeted 69 direct gRPC metadata/invocation, configuration, upload/curl and sendmail exception findings with 43 exact method-level throws contracts. Reflection and generic rethrows remain for separate call-graph review. Hosted verification pending.

### B04B
Targeted 73 PHPStan findings in cookie, signed-upload and streaming tests using runtime-checked string headers and PHPUnit resource assertions (PHPForge includes phpstan-phpunit). 25 fixture assertion/cast sites changed. Existing behavioral assertions retained; fail explicitly for invalid resource or cookie shape. Hosted verification pending.

### B04C
Targeted 55 PHPStan diagnostics in DKIM, MIME parser, spool, message and SMTP fixtures: typed key-pair contract, real resource/array/object assertions, explicit OpenSSL output checks, ready-port validation and lower-complexity SMTP fixture readiness. No new skips or weakened protocol assertions; existing unavailable-socket skip retained. Hosted verification pending.

### B05F
Run 47121917746: PHPStan 229 (-127 since prior measurement), Psalm 1295 (-96), six QA lanes green. Targeted 75 direct and propagated exception diagnostics in configuration, attachment, signing, spool and webhook boundaries with 31 precise method annotations. Hosted verification pending.

### B05G
Targeted 71 current mailbox, header and attachment direct/propagated exception diagnostics with 38 exact method contracts. No broad Throwable annotation or runtime change. Hosted verification pending.

### B05H
Targeted 64 current native gRPC, Runwire, spool publication, configuration, DKIM and MIME exception diagnostics through 35 precise method-level contracts. Generic Throwable diagnostics remain separate. Hosted verification pending.

### B04D
Targeted 58 current PHPStan gRPC fixture diagnostics across generated stub, native, inbound and transport tests. Assert runtime response shapes and fixture state, preserve optional native dependencies and reduce readiness complexity with startup cleanup. Hosted verification pending; native extension compilation remains outstanding.

### B05I
Run 47123114513: PHPStan 179 (-50), Psalm 1201 (-94) since prior measurement; all six QA lanes green. Targeted 68 precise direct and propagated exception diagnostics across mailbox transport, folder, header and SMTP contracts with 59 method annotations. Hosted verification pending. No generic Throwable declarations.

### B05J
Targeted 54 direct and propagated exception findings with 34 precise method contracts across gRPC factory/invoker, HTTP request, spool, raw email, logging, attachment and address boundaries. No runtime changes or broad Throwable declarations. Hosted verification pending.

### B04E
Targeted 52 PHPStan diagnostics in mailbox and HTTP process fixtures. Reuse existing SMTP readiness logic across SMTP/IMAP/POP3, validate resources/decoded responses, split parity readiness loop, retain existing unavailable socket handling and behavioral tests. Hosted verification pending.

### B05K
Run 47124281802: PHPStan 128 (-51), Psalm 1187 (-14), all six QA and three benchmark lanes plus sustained HTTP, Runwire, Mailpit and docs green. Exception propagation produced new caller findings; prioritize independent override/type queues for net reduction. Added 56 analyzer-mapped Override attributes across 20 files with multiple override diagnostics. Each method declaration checked before insertion. Hosted verification pending.

### B05L
Targeted remaining 61 MissingOverrideAttribute findings from run 47124281802 across authentication, event, email, gRPC, HTTP, retry, webhook and test implementations. All 117 previously reported override findings now addressed in B05K/B05L; hosted verification pending. No behavioral changes.

### B04F
Targeted 52 PHPStan fixture findings in inbound authentication, mutable state isolation, streaming, MIME, spool and webhook/HTTP/mailbox redaction. Validate real types at test boundaries, assert rate limiter isolation with a second rejection rather than tautology, retain security expectations. Hosted verification pending.

### B06A
Run 47126162768: PHPStan 76 (-52), Psalm 1058 (-129), override queue zero, all six QA lanes and three benchmark lanes green. Targeted 35 uninitialized benchmark property findings and 22 precise exception diagnostics with 18 annotations. Move benchmark setup to constructor, verified upstream PhpBench local/remote/memory executors construct once before warmup and measurement, remove corresponding BeforeMethods hook to avoid duplicate setup. Benchmark inputs, revs, iterations and subjects unchanged. Hosted timing and memory checks pending.

### B04G
Targeted 50 remaining PHPStan diagnostics across protocol fixtures, readiness/cleanup, runtime cancellation state, typed callbacks, config composition, optional capability and charset checks. Retain runtime guards and strengthen actual behavioral assertions; no exclusions or suppression. Hosted verification pending.

### B04H
Run 47127601765 PHP 8.5: PHPStan 27, Psalm 1008. Targeted all 27 remaining PHPStan findings through benchmark result consumption, concrete transport and fake-safe behavior assertions, Mailpit response validation and recipient matching. Sustained trial retains its array return contract. Hosted verification pending.

### B06B
Run 47127601765 completed: native ext-grpc 1.86.0 built with Clang; job 144328397693 passed 2 tests / 25 assertions and exited cleanly. Six QA lanes, three benchmark lanes, sustained HTTP, Mailpit, Runwire and docs passed. B13 native build blocker resolved at 3441649; remaining protocol qualification pending. Targeted 51 RiskyTruthyFalsyComparison findings in test fixtures: shared explicit glob assertion prevents filesystem errors masquerading as empty results; environment and token fallbacks use strict checks. No production changes. Hosted verification pending.

### B04I
Run 47130344757 PHP 8.5 confirmed PHPStan zero and Psalm 1007. B06B run 47130894509 PHP 8.5 reported 1 new PHPStan return-shape finding, Psalm 953 (net -54). Align fixture glob's declaration with the analyzer's list<string> contract while retaining its runtime assertion. Fix B04H Pint findings in EmailBench and sustained-performance; use direct typed return and compact empty constructor. No benchmark workload changes. Hosted verification pending.

### B05M
Targeted 55 exact MissingThrowsDocblock findings from run 47130894509 (PHP 8.5) across 47 methods in request/header/message construction and webhook delivery. Preserve existing exception propagation and public behavior; no generic Throwable annotations or analyzer suppression. Hosted verification pending.

### B05N
Targeted 50 precise exception diagnostics from run 47130894509 across 45 methods in mailbox transport, folder, configuration and MIME/header parsing. No generic Throwable annotations or behavior changes. Hosted verification pending.

### B06C
Targeted 58 paired and redundant nullsafe diagnostics across 31 expression sites in bounce, attachment, spool, concurrent HTTP, authentication and Runwire tests. Explicit PHPUnit non-null/type assertions precede direct access; all behavior assertions retained. No production changes. Hosted verification pending.

### B06D
Targeted 54 diagnostics from run 47130894509: 38 InvalidOperand, 8 DuplicateArrayKey, 8 remaining source RiskyTruthyFalsyComparison. Make float arithmetic explicit in clocks, deadlines, timings, rate limiting and performance fixtures without changing integer units or rounding; mutate local cookie attribute copies directly rather than spreading and overwriting keys. Strict parse-result handling preserves IMAP, DKIM and spool fallbacks; same-origin comparison rejects malformed port parsing and does not equate an explicit zero port with a default port. No suppressions. Hosted verification pending, including existing cookie, redirect, timing, rate limit and performance regressions.

### B05O
Targeted 50 precise exception diagnostics from run 47132219782 across 25 methods in HTTP authenticators and email configuration; no runtime changes, suppressions or broad Throwable annotations. At 6d07abe, PHPStan zero, Psalm 904, six QA lanes and three benchmark lanes green. B06D hosted verification pending.

### B05P
Targeted 51 exact exception diagnostics from run 47132927562 across 35 methods in gRPC and webhook validation, signing, replay and test contracts. Default empty metadata instantiation diagnostics excluded from this batch pending accurate contract review. No generic Throwable annotations or runtime changes. At 296b032 PHPStan zero, Psalm 844, six QA and three benchmark lanes green. Hosted verification pending.

### B06E
Targeted 51 current non-throws diagnostics from run 47133406711: replace dynamically bound Mailpit state with typed per-test local fixtures and retain readiness/cleanup hooks; detach process pipe ownership before closing, normalize pipe arrays, narrow readiness/error pipes and OpenSSL signing key. Preserve all protocol assertions and existing skip policy; check upload ownership with an actual stream operation. No production changes. Hosted verification pending.

### B06F
Targeted 62 non-throws diagnostics from run 47134549764: explicit delimiter split shape, list normalization, DKIM validation and test narrowing, IMAP encoding fallback, cookie parsing, typed callback return and fixture directory/pipe ownership. Keep public DKIM helper and strict header/signature validation; no exclusions. Hosted verification pending.

### B05Q
Targeted 57 exception findings across 51 HTTP client/request methods from run 47134549764. Concrete validation exception propagation only; no broad Throwable contracts, no runtime changes. Default CurlOptions construction deferred for separate review. Hosted verification pending.

### B04J
Run 47135813900 at 795fcd0 reported PHPStan 12, Psalm 694; Rector requested direct gRPC metadata returns. Correct cross-analyzer list inference at construction (pop/append folded lines rather than mutate offsets or reindex entire arrays), restore native OpenSSL output checks required by PHPStan, share explicit false handling for IMAP encoding conversion, and simplify metadata access. Native OpenSSL output guards retained despite Psalm disagreement; do not remove defensive validation merely for an analyzer. Hosted verification pending.

### B06G
At 288c0ef run 47136776144: PHPStan zero, Psalm 695; six QA and three benchmark lanes and sustained HTTP passed. Targeted approximately 50 diagnostics in mailbox and HTTP resource ownership, lazy attachment resolver typing, delimiter parsing, timing conversion, integration fixture clocks and native callback contracts. Defensive public input checks retained; existing replay and isolation assertions strengthened. Hosted verification pending.

### B05R
Targeted 58 exception diagnostics across 35 methods from run 47136776144: validated email limits, immutable message construction, HTTP defaults and aliases, and webhook delivery. Existing runtime behavior and precise propagation preserved; default CurlOptions constructor case deferred. Hosted verification pending.

### B05S
Targeted 50 precise exception diagnostics across 21 email configuration, factory, MIME construction, SMTP runtime, Sendmail, DKIM and attachment resolver methods from run 47136776144. Default SendmailConfig construction excluded pending dedicated review. No runtime changes or broad Throwable contracts. Hosted verification pending.

### B04K
Run 47139858072 at c07f893: PHPStan 4, Psalm 595; all benchmarks passed; Pint reported one trailing class separation issue. Restore cURL native by-reference output narrowing, use explicit two-request assertion before destructuring, use exact replay expiration timestamp in the test and remove extra class whitespace. Hosted verification pending.

### B05T
Targeted 50 concrete exception diagnostics across 20 HTTP files from run 47139858072, including body and cookie validation, request pools, redirect handling, download setup, retry and timeout middleware, header validation and configuration. No runtime changes. Hosted verification pending.

### B05U
Run 47140937949 at 31c4ec1: PHPStan zero, Psalm 539, six QA lanes green. Targeted 50 precise exception diagnostics across 35 mailbox, MIME parser, header validation, spool, Sendmail and SMTP envelope methods. Default EmailLimits construction excluded pending separate review. No runtime changes. Hosted verification pending.

### B05V
Targeted 50 concrete exception diagnostics across 23 gRPC, webhook, auth, core timing, stream and resilience files from run 47140937949. Valid default metadata construction excluded pending separate review. Existing runtime behavior preserved. Hosted verification pending.

### B06H
Run 47142318059 at af19796: PHPStan zero, Psalm 528, six QA and three benchmark lanes green. Targeted remaining non-throws safety and fixture issues in 17 PHP files. Preserve mixed-input stream validation; fix CIDR shape/prefix handling, validate raw webhook JSON without decoding (preserving exact bytes and JsonException semantics), eliminate unused initialization, narrow owned resources in tests and make socket bind failures fail explicitly instead of using internal PHPUnit skip exceptions. Added raw JSON byte preservation and scalar regression coverage. This smaller coherent source/fixture batch avoids unrelated contract churn. Hosted verification pending.

### B02R / B04L
Run 47143306323 PHP 8.5: PHPStan 2, Psalm 510; six QA lanes failed; representative QA 508 passed, 2 failed. Restore the missing CommunicationResult import and supply the required destination in raw webhook delivery fixtures. Both PHPStan findings and reference integrity share the import root. Preserve production URL validation and byte/scalar assertions. FLOW-02/TYPE-01: source fixes without exemptions; hosted verification pending. Native gRPC previously passed at 3441649; fresh qualification remains pending.

### B05W
Run 47145345427 at 933dc8f: PHPStan zero on PHP 8.5, Psalm 509; all six QA lanes and three benchmark lanes, sustained HTTP, Mailpit, Runwire and docs green. Targeted 55 MissingThrowsDocblock findings across 28 methods in seven benchmark/performance files. Concrete exception contracts only; preserve benchmark subjects, revs and iterations; no runtime or gate changes. FLOW-02/TYPE-01; hosted verification pending.

### B05X
Targeted 52 concrete MissingThrowsDocblock diagnostics from run 47145345427 across 43 methods in core clocks/waits, DKIM/config, mailbox factories, IMAP and mailbox operations. Excluded generic Throwable rethrows and valid default-object diagnostics for separate review. No runtime behavior, public signatures or gates changed. FLOW-02/TYPE-01; hosted verification pending.

### B05Y
Run 47146295667 at bf18812: PHPStan zero, Psalm 462 (net -47); completed QA lanes and benchmarks green before cancellation. Targeted 52 concrete MissingThrowsDocblock diagnostics from that run across 37 methods in HTTP transport/config, security, headers, query, retry and webhook boundaries. Default-object diagnostics and generic rethrows excluded. No runtime or gate changes. FLOW-02/TYPE-01; hosted verification pending.

### B05Z
Run 47146883133 at ba8cda1: PHPStan zero on PHP 8.5, Psalm 471, all six QA and three benchmark lanes passed. Exception propagation produced new caller findings. Targeted 55 concrete MissingThrowsDocblock diagnostics across 40 methods in DKIM, mailbox, socket runtime, MIME and spool. Valid default-object diagnostics and generic rethrows excluded; runtime behavior unchanged. FLOW-02/TYPE-01; hosted verification pending.

### B05AA
Targeted 56 concrete MissingThrowsDocblock diagnostics (including two default expressions on methods independently requiring the same exception) from run 47146883133 across 42 methods in gRPC, cURL options and HTTP test assertions. Default-only diagnostics and generic rethrows excluded. No runtime behavior or gate changes. FLOW-02/TYPE-01; hosted verification pending.

### B05AB
Targeted 50 concrete MissingThrowsDocblock diagnostics from run 47146883133 across 40 methods in 24 PHP files: email transport, MIME building, SMTP, Sendmail, attachment and address validation, core clocks/deadline/retry. Default-only diagnostics and generic rethrows excluded. Source documentation only; no runtime changes, assertions or gates weakened. FLOW-02/TYPE-01; hosted verification pending.

### B05AC
Run 47148355622 at d67444f: PHPStan zero and Psalm 412 across PHP 8.4/8.5/8.6; six QA, three benchmark, sustained HTTP, Mailpit, Runwire and docs green. Targeted 64 concrete MissingThrowsDocblock findings across 57 methods in email message, mailbox, IMAP, POP3, MIME and spool. Valid default-only diagnostics and generic rethrows excluded. Existing behavior and gates preserved; FLOW-02/TYPE-01. Hosted verification pending.

### B05AD
Targeted 72 concrete MissingThrowsDocblock diagnostics from run 47148355622 across 40 named fixture/helper methods in 12 test files, including native gRPC, Mailpit, SMTP, Runwire, email parsing and HTTP test infrastructure. No test execution, assertions, scope or gates changed. Generic Throwable rethrows excluded. FLOW-02/TYPE-01; hosted verification pending.

### B05AE
Targeted 54 concrete MissingThrowsDocblock diagnostics from run 47148355622 across 42 methods in 29 PHP source files, covering HTTP pools, request options, resilience, webhook validation, gRPC streaming, clocks, deadlines, retry, email factory and logging. Default-only expressions and generic rethrows excluded. Existing runtime behavior and quality gates preserved; FLOW-02/TYPE-01. Hosted verification pending.

### B05AF
Run 47150150013 at 8695837: PHPStan zero and Psalm 298 on PHP 8.6 (net -114 from 412). Targeted 57 concrete MissingThrowsDocblock diagnostics across 51 methods in 15 email source files, including mailbox, MIME, SMTP, Sendmail, assertions and deadline/rate-limited transports. Default-only expressions and generic rethrows excluded. Runtime behavior and gates preserved; FLOW-02/TYPE-01. Hosted verification pending.

### B05AG
Targeted 53 concrete MissingThrowsDocblock diagnostics from run 47150150013 across 38 named methods in 19 PHP files, including benchmark subjects, sustained HTTP harness, native gRPC fixtures, transport and retry/clock boundaries. Generic Throwable rethrows and default-only expressions excluded. No runtime behavior or gates changed. FLOW-02/TYPE-01; hosted verification pending.

### B05AH
Run 47150983551 at 342cf1f: PHPStan zero and Psalm 259 on PHP 8.5 (net -39 from 298); 148 MissingThrowsDocblock findings. Targeted 58 concrete diagnostics across 34 methods in 19 PHP files: SMTP and mailbox protocol boundaries, MIME, deadlines, retries and resilience, gRPC and webhook verification. Destructor, default-only expressions and generic rethrows excluded. No runtime behavior or gate changes; FLOW-02/TYPE-01. Hosted verification pending.

### B10A
SEC-01/REQUEST/PERF: strict cURL admission previously resolved the host through assertAllowed and then again to generate the pin. Share host-policy admission and strict-address validation; resolve once per pinnedResolution call, validate every returned address and pin precisely that set. Public IP literals remain unpinned; unresolved names still fail closed at connection admission; non-strict requests avoid DNS. Preserve redirect prechecks and post-transfer checks for separate peer-identity qualification. Added no-network regression coverage for literals, localhost, blocklist, proxy and non-strict mode. DNS snapshot call count established by source structure; independent DNS-rebinding/connected-peer and hosted performance qualification remain pending.

### B05AI
Run 47151727190 at ac916d5: PHPStan zero and Psalm 218 on PHP 8.5; all six QA and three benchmark lanes passed. Targeted 65 concrete MissingThrowsDocblock findings across 42 methods in 23 PHP files: mailbox address construction, MIME/SMTP, gRPC benchmarks, performance harness and test fixtures. Default-only expressions, destructor and generic rethrows excluded. No runtime, scope or gate changes. FLOW-02/TYPE-01; hosted verification pending.

### B02S
Run 47152064107 at bd5eb42: all six QA lanes failed solely on Pint ordered_class_elements for RequestSecurityGuard; Pest, Rector, syntax, references and other QA checks passed. Restore alphabetical private-static ordering per PHPForge Pint config; keep B10A implementation and tests unchanged. PHPStan zero and Psalm 218 on PHP 8.5. Hosted verification pending.

### B05AJ
Run 47152803822 at fa55294: PHPStan zero; Psalm 164 (53 throws, 60 taint, 51 other diagnostics). All six QA and three benchmark lanes, Runwire, Mailpit and docs passed. Targeted 52 current exception diagnostics across 39 methods in 30 files. Existing cleanup/rethrow boundaries and external callback/Runwire invocation explicitly retain Throwable propagation; default-object construction records the declared constructor exception contract conservatively, without changing defaults or signatures. Sendmail destructor lifetime handling remains separate. No runtime or gate changes. FLOW-02/TYPE-01; hosted verification pending.

### B16A
PERF/OPS: confirmed immutable 2.3.1 release tag exists. Compare candidate against last release 2.3.1 rather than 2.2 and remove hardcoded candidate version labels. Preserve 2% throughput limit, independent reversed-order confirmation, worker shape, trial count and measurements. Fresh hosted benchmark evidence required; no threshold changes.

### B09A / B07A
SEC/DATA/MEM: validate configured and direct publication paths before any filesystem operation, reject stream wrappers and NUL, reject destination names with separators or dot traversal, require a regular source before opening and compare pre-open/opened/current inode/device. Use exclusive creation for outbound staging to prevent truncating a preexisting path. Added negative regressions for wrappers, NUL, traversal, symlink source and unchanged payload. No taint escapes added: filesystem directory authorization and race limitations still require qualification. Hosted verification pending.

### B09B
MEM/DATA: exclusive staging admission must not remove a preexisting path after fopen fails. Move failed-write cleanup into the owned stream lifecycle, after successful exclusive creation; retain cleanup for all failures including builder exceptions. Scope warning handling to exclusive admission and assert a preexisting writer payload stays intact. No changes to success-path publication semantics. Hosted verification pending.

### B04M
Run 47154015147 at 0e5b7d5: PHP 8.4 reported seven throws.unusedType errors for valid default-object initializers (Psalm 171). Remove B05AJ conservative default-only annotations, including dependent factory contracts, to preserve actual exception semantics and public defaults. Keep actual callback/rethrow contracts. Psalm may continue reporting default-only diagnostics; do not invent exceptions, widen public signatures solely for analysis or introduce suppression. FLOW-02/COMPAT/TYPE. Hosted verification pending.

### B07B
SEC/FLOW: trace 47152803822 taint paths from worker argv into production spool operations and HTTP fixture files. Authorize only canonical direct children of the runner temporary root with exact per-fixture directory-name pattern and filename allowlists; reject symlinks and unknown modes. Narrow file/SSRF taint escape to the validated reconstructed path, not production filesystem operations or arbitrary configuration. Existing worker protocol inputs, scenario data and assertions retained; added traversal, wrong-family and symlink regressions. Target the shared source of multiple spool and HTTP fixture diagnostics; hosted verification and remaining taint sinks pending.

### B02T / B04N
Run 47154948506 at a66f769: all QA lanes fail solely Pint blank_line_before_statement in SpoolEmailTransport; PHPStan 3 (SpoolConfig constructor complexity 14 and two now-redundant cURL collector nullsafe cleanup calls), Psalm 163. Move spool path validation into the existing path normalization boundary before filesystem lookup, initialize collectors with already-supplied header collectors before configuration try blocks, preserve abort behavior, and restore Pint formatting. No gates changed. Hosted verification pending.

### B07C / B02U
Run 47155541655 at 47f28fc: Psalm 133, PHPStan 3 (addressed in B04N), six QA failures including two legacy spool-worker cases and forbidden taint escapes. Remove both escapes entirely. Worker subprocesses now enter parent-created temporary working directories and use fixed validated filenames or finite mode/report tokens; preserve both legacy spool layouts, separate processing layout, concurrent HTTP and proxy assertions. No suppressions, scope changes or weakened checks. Hosted verification pending.

### B07D / B02V
Eliminate unrestricted Mailpit host/API environment values and native Python executable values from hosted integration fixtures; accept explicit local Mailpit endpoints and python/python3 only, fail on unexpected settings, preserve configured SMTP port and all integration assertions. Remove unused parent fixture path variables after B07C and correct reflection closure return type. Hosted verification pending.

### B17A
Update stale Runwire 3.0 references to Runwire 4, document the adapter's conservative scope-lifetime behavior and the local trusted-directory requirement, source identity checks, staging ownership and crash-recovery limitations of spool operations. No new compatibility or verification claims. Documentation build pending.

### B07E / B16B
Run 47157099280 at ff8c005: all six QA, three benchmarks, Runwire present/absent, Mailpit, documentation, optional coldness and corrected 2.3.1 sustained gate passed; PHPStan zero, Psalm 120. Replace arbitrary benchmark include/server/report arguments with explicit runner-selected PHP auto_prepend_file, fixed server entrypoint, finite report tokens, private per-trial readiness directory, fixed readiness filename and shell-owned summary output. Preserve workload, concurrency, trial duration, measured timing, report contents and reversed-order confirmation; explicit bash pipefail preserves failure propagation through tee. No escapes or exclusions. Hosted verification pending.

### B06I / B09C / B10B
Isolate CURLOPT_RESOLVE in a constant-option helper rather than feeding DNS pin data through the generic option dispatcher; keep failure handling and validated pin unchanged. Propagate spool publication path admission exceptions accurately and retain best-effort recovery. Ensure Sendmail always force-terminates a still-running child when injected sleep fails, always closes owned process, and never propagates a destructor exception. Remove redundant string casts on documented string lists, explicitly consume the no-op gRPC callback parameter, validate JSON encoding output and remove redundant fake transport annotation. Hosted verification pending; no analyzer escapes or changes to public signatures.

### B09D / B11A / B15A
Cover previously unexercised public API paths without deleting supported APIs: positive/negative DKIM cache expiry and capacity, folded headers, attachment re-read limits, spy transport identity, signature tampering, transfer stats and explicit no-retry policy. Use monotonic time for DKIM TTLs so wall-clock jumps cannot evict or prolong cached entries. Add explicit close/destructor regression for Sendmail cleanup after a failing injected wait. Hosted verification pending.

### B02W
Run 47158788753 QA at cad1bcd: Pest passed; Pint three files, PHPCS forbidden echo and Rector redundant temporary in FakeHttpTransport. Use existing permitted printf for summary, align indentation, union spacing and try blank lines, return queue shift directly. No changes to measured workload or assertions. Hosted verification pending.

### B03B / B08A
Port the playground's Ubuntu 24.04 Dovecot peer setup to a dedicated hosted lane with loopback-only ports and fixture credentials. Independent Python clients confirm authenticated MOVE/UIDPLUS and 12 seeded messages before PHP tests. Exercise real POP3 UIDL, dot transparency, delete/RSET, authenticated IMAP search/flags/copy/MOVE, unrelated deleted-message retention and negative credentials; Python verifies exact Message-ID sets afterward. No broad EXPUNGE or fixture weakening. TLS/STARTTLS/IDLE and hosted qualification still pending.

### B10C
SEC/REQUEST: add strict connected-peer verification via CURLOPT_PREREQFUNCTION (PHP 8.4+, cURL support required), compare actual packed IP and port to the single approved DNS pin or literal, reject private/reserved peer and conflicting Host authority. Preserve exact URI hostname for cURL pin, avoid repeat DNS admission at redirect/post-transfer host-policy checks, and defer multi buffered-download publication until destination checks finish. Unit cases include IPv4-mapped IPv6 and port mismatch; real loopback forced-peer fixture verifies no HTTP bytes reach an unapproved peer, or fail-closed capability behavior on runtimes lacking callback support. Strict mode now explicitly requires prerequisite callback support; non-strict hot path unchanged. Hosted verification pending. Reference: https://www.php.net/manual/en/curl.constants.php.

### B03C / B04O / B06J
Run 47159817062 at 1da651b: all six QA and three benchmarks, corrected sustained HTTP harness, Runwire, Mailpit, docs and optional coldness passed. PHPStan 1, Psalm 86. Dovecot 2.3.21 independently proved authenticated MOVE/UIDPLUS and 12 seed messages; Python POP3 control incorrectly used an unsupported context manager before PHP could run. Restore explicit try/finally quit. Normalize JSON_THROW_ON_ERROR native success return to string without redundant analyzer-disputed guard; preserve native exception chaining. Preserve native resource-usage failure check at typed consumer boundary, explicit float elapsed seconds and int native running count. Use cache test clock observations to prove simulated jumps. Consolidate multi download abort path. Hosted verification pending.

### B05AK
Target remaining concrete runtime/propagated callback exception diagnostics from 47159817062 (86 Psalm). Map 28 exception contracts to actual benchmark, runtime retry, mailbox reconnection, raw MIME, SMTP/Sendmail/spool and cURL/multipart call boundaries. Throwable is retained only where the called API explicitly propagates arbitrary collaborator exceptions or cleanup rethrows; default-object-only analyzer disagreement left separate. Existing runtime behavior, public signatures and gate policy unchanged. Hosted verification pending.

### B02X / B04P / B06K
Run 47160793538 at 4d91db6: Dovecot IMAP/POP3 and independent message-identity reconciliation passed (job 144447648030); Psalm 77, PHPStan 1. All six QA lanes passed Pest and other checks but Rector rejected the JSON output cast. Model the real native JSON success/failure union and cURL running-count boundary using typed consumers rather than casts or analyzer-specific directives. No changes to payload flags, connection scheduling, or quality gates. Hosted verification pending.

### B06L
Run 47161151551 at c6eafff: Psalm 68 (down 9), PHPStan 1 and Rector previously reported native casts (B04P corrects both). Normalize OpenSSL by-reference outputs and native pipe values at their actual mixed-value boundaries, retain test assertions and strengthen fiber handoff checks and request-array narrowing. No suppression or API changes. Hosted verification pending.

### B08B
Extend the independently verified Dovecot lane with a fresh TLS-only peer, locally generated ephemeral CA/certificate, explicit trust failure controls, successful IMAP implicit TLS/STARTTLS and POP3 implicit TLS/STLS, and a real IDLE arrival with DONE/session reuse. Independent Python TLS clients verify seed count before PHP tests. Preserve cleartext qualification and report cleanup diagnostics; no disabled verification or weakened assertions. Hosted verification pending.

### B05AL / B04Q
Run 47162230351 at 19b2022: six QA, three benchmarks, Dovecot including TLS and IDLE (job 144452920328), Mailpit, Runwire, docs and coldness passed; PHPStan 3 (test-only), Psalm 56. Map 21 actual arbitrary-collaborator exception propagation sites to existing method contracts. Keep the IDLE arrival assertion and use explicit mutable callback state; remove redundant type assertions on already typed request queue elements. Hosted verification pending.

### B15B / B08C / B13C
Exercise representative PHPBench subjects in QA and real POP3 watch polling with injected wait, event and stop assertions. Direct native gRPC unary call provides an independent positive control for the generated-stub adapter. Keep public legacy exception and body-type compatibility declarations explicitly documented as API rather than deleting or finalizing extension types solely for unused-code diagnostics. Hosted verification pending.

### B05AM / B15C
Run 47163785704 at 28c8287: PHPStan zero and six QA green; Psalm 90 (unused benchmark fields and internal access exposed by partial benchmark smoke, plus callback propagation). Exercise every PHPBench subject in the library test namespace; preserve meaningful return checks and benchmark parameters. Map 19 further concrete exception propagation methods. Narrow nullable request queue shifts through an assertion boundary that both analyzers can model. Hosted verification pending; no benchmark exclusions or quality gate changes.

### B07F / B10D
SEC/REQUEST: the residual SSRF trace follows DNS text through validation to CURLOPT_RESOLVE. Reconstruct pin addresses from packed IP bytes, canonicalize with inet_ntop, recheck public-range admission before serialization, and validate exact DNS authority syntax before lookup/pinning. Fail closed on empty answer sets for all strict admission calls. No taint annotations or trust-policy weakening. Add malformed DNS authority regressions. This addresses the actual serialization boundary; hosted taint and final performance results pending.

### B04R / B05AN
Run 47164580108 at 877ff44: one PHPStan redundant benchmark assertion and 32 Psalm MissingThrowsDocblock findings on each PHP version; release acceptance failed on analysis, 533 tests / 3053 assertions passed. Replace the redundant factory return-type assertion with default retry behavior verification using the fake transport. Record 14 actual propagated collaborator exception sites across 13 mailbox/pool methods, whose immediate callees declare Throwable. Separate 18 valid default-object initialization diagnostics; do not invent exceptions or change public defaults to appease either analyzer. FLOW-02/TYPE/COMPAT; hosted verification pending, including transitive caller diagnostics. Dovecot, six QA, three benchmarks, Runwire, Mailpit, docs and sustained HTTP passed; native gRPC pending at snapshot.

### B13D
Extend the native gRPC hosted lane with an ephemeral fixture CA and localhost-only server certificate. Keep all existing cleartext call-shape and deadline/cancellation controls. Exercise actual trusted native unary TLS, untrusted CA rejection, hostname mismatch rejection, and UNIMPLEMENTED status from the independent Python peer. No disabled certificate verification, authority override, committed private key or production code changes. Hosted QA, analysis and native qualification pending.

### B05AO
Hosted run 47167037744 at aeb38e4: PHPStan zero on PHP 8.5, all six QA lanes passed; Psalm 38, comprising 18 unchanged default-only diagnostics and 20 newly exposed transitive propagation sites. Record actual Throwable propagation through UID fetch/unselected-folder commands, POP3 multiline commands and status polling, and sustained HTTP request-pool execution. Twenty methods in three files; no runtime behavior or gate changes. Default-object cases remain separate. FLOW-02/TYPE/COMPAT; hosted verification pending.

### B05AP
Run 47167953233 at 6b79999: PHPStan zero on PHP 8.5; Psalm 21 (18 default-only, three transitive propagation sites), six QA and three benchmarks, native gRPC with TLS trust/hostname and UNIMPLEMENTED, Dovecot, Mailpit, Runwire present/absent, coldness, docs and sustained HTTP passed. Document actual propagation from POP3 list into search and the benchmark window into the pool trial; existing callers already declare Throwable in the benchmark. No changes to runtime behavior or quality gates. Hosted verification pending.

### B10E / B15D
SEC/REQUEST/PERF: strict admission previously omitted known IPv6 translation/transition and newer documentation prefixes from its explicit deny list. Reject IPv4-compatible, NAT64 well-known/local-use, Teredo, 6to4, benchmarking and 3fff::/20 documentation addresses in strict mode; mapped IPv4 continues to use the embedded IPv4 policy. Source: https://www.iana.org/assignments/iana-ipv6-special-registry and RFC 6052/8215. Document conservative behavior and deployment egress-control limitations. Reuse the packed input address across CIDR comparisons instead of repeating inet_pton for each range. Add no-network admission and connected-peer regressions; existing public IPv4/IPv6 positives retained. No claim of measured throughput improvement before hosted checks. This is a deliberate strict-mode security tightening; non-strict behavior unchanged. Hosted qualification pending.

### B17B / EXEC-03
Run 47255455819 at e7e9682: PHPStan zero and Psalm 18 on PHP 8.5; all remaining reports identify valid default-object expressions (EmailSenderFactory, Emailer, MimeParser, MimePartParser, RawEmailParser, SendmailTransport, NativeGrpcResult, GrpcInboundResponse, GrpcResponse, HttpClient, ResponseBodyCollector). All six QA and three benchmark jobs passed. The prior B04M run 47154015147 demonstrated PHPStan throws.unusedType for default-only @throws annotations. PHPStan documents that rule as checking exceptions in the function/method body (https://phpstan.org/error-identifiers/throws.unusedType). Psalm uses the declared constructor throws contract for the initializer. Do not weaken either gate, invent exceptions, or widen public parameter contracts merely to clear a detector. A correct analyzer-level reconciliation or explicitly approved API redesign remains required; this is a blocking FLOW-02/CORE-01/COMPAT ruling, not a verified zero. Refresh README extension requirements, native gRPC toolchain/qualification docs and current performance baseline/checklist. Keep historical 2.2-to-2.3 evidence explicitly historical. Final docs build and release acceptance pending.

### B05AQ
Run 47255843083 at 0bdaada: PHPStan zero, Psalm 18; previous default-initializer contract conflict persists; sustained HTTP and all six QA lanes passed. Put optional default dependency construction under its actual owning constructor/method: sendmail config created only by its transport, MIME parser default limits created only if the default parser is selected, and response metadata and HTTP collectors remain fresh, non-null typed owned objects. Public optional parameters accept null as an additive explicit-default request; existing positional/named calls and property types are preserved, but reflection-visible defaults and null acceptance change. No suppression, detector edits or weakened validation. Document actual constructor calls with ordinary @throws and test omitted, explicit and null dependency paths. Hosted analysis and transitive caller verification pending; do not claim zero before CI.

### B05AR / B02Y
Run 47256674426 at e026327: PHPStan zero; original 18 initializer findings cleared, 25 downstream Psalm exceptions exposed; Pint flagged three property-order issues; Rector passed. Extend parser ownership to mailbox/spool wrappers, centralize spool default in the receiver, and require resolved options at the private HttpClient constructor (immutable copies do not create defaults). Correct property ordering and propagate factory/fake exception contracts. Remaining benchmark/test diagnostics are a separate batch. Hosted verification pending. Explicit null default for parser wrappers is additive; existing valid calls retained.

### B05AS
Complete the reported downstream benchmark and fixture exception contracts (12 sites) from run 47256674426. No changes to test assertions, runtime behavior, detector configuration or skips. Hosted verification pending.

### B05AT / B07G / B13E
Run 47257252858 at ef90376: PHPStan zero, Psalm two (FakeMailbox::new), all six QA, three benchmark, Dovecot, Mailpit, Runwire present/absent, docs and clean install passed; native gRPC and sustained checks pending at snapshot. Delegate fake parser default to owning mailbox, document actual throws. Review threads 7363, 7168, 7279, 7471–7474, 6461–6462: narrow effective cURL URL at native boundary, reuse typed OpenSSL output validation, reflect optional native credentials methods with object assertion, normalize fixed process pipe keys, exercise direct native UNIMPLEMENTED positive control. Existing wire assertions retained. Hosted revalidation pending.

### B07H / B08D — review boundary cleanup
Review alerts 6408–6410, 6414–6415, 6449, 5513, 6465–6468, 6476 and 7176: centralize fixture JSON array/port/string admission at typed boundaries; validate full TCP port range, preserve malformed readiness rejection, normalize fixed process descriptors, and validate Mailpit response keys without copying mixed values. Preserve spool assertions and failure paths. No analysis exclusions or suppressions. Hosted verification pending; review resolution requires current evidence.

### B04S / B07I
Run 47257791431 at b5163b4: Psalm PASS on PHP 8.5; PHPStan three (two redundant cURL shape checks and Mailpit return type). Reuse a typed mixed-input normalization boundary for the native effective URL instead of checking an analyzer-guaranteed shape inline, and construct the Mailpit return map from validated string keys (reject any non-string key). No unchecked casts, suppressions or gate changes. Review alerts 7479, 7480, 7482 and Mailpit return finding targeted. All 22 prior review threads resolved with commit evidence in PR comment 7399875499. Hosted final verification pending.

### B13F / B01–B14 verification checkpoint
Run 47258169336 at bbd24e8 completed with 22 success, one failure (native gRPC), two skipped. Composer audit, PHPStan and Psalm passed PHP 8.4–8.6; six QA, three benchmarks, clean install, Dovecot, Mailpit, Runwire present/absent, optional coldness, docs and release acceptance (536 tests, 3094 assertions) passed. Native job 144790803099 built ext-grpc 1.86.0 and passed TLS trust/hostname/status assertions, but both cleartext tests failed because native createInsecure() returns null rather than an object. Assert null specifically for cleartext and object for TLS; retain the explicit native UNIMPLEMENTED control and hold the stub through wait(), release call before stub. Exit 139 also occurred after tests, so native shutdown must be verified independently; do not claim the crash resolved until the hosted lane exits zero. All 157 PR review threads resolved in GitHub snapshot. No skips/suppressions or production changes. B01–B12/B14 upstream evidence recorded against exact prior head; final-head native revalidation and published-package consumer qualification (B18) remain open.

### B01–B14 upstream closure
Run [47262959400](https://github.com/infocyph/TalkingBytes/actions/runs/47262959400) at 26df1fadd07f699238665712a67cb728d0110b34 completed successfully: 23 passed, zero failed, two non-applicable jobs skipped. All three PHP 8.4–8.6 analysis lanes passed, six QA lanes and three benchmark lanes passed. Release acceptance job 144806675965 passed 536 tests / 3094 assertions and analyzers. Native job 144806675867 passed 3 tests / 55 assertions and exited cleanly: ext-grpc 1.86.0, grpc/grpc 1.86.0, google/protobuf 5.36.2, Python grpcio 1.86.0. Dovecot, Mailpit, Runwire present/absent, clean install, optional coldness and documentation passed. Sustained job 144806675840 passed the 2% gate, candidate unbound +1.08%, +1.09%, +1.29% at c5/20/50; Runwire characterized separately. All 157 review threads resolved in GitHub snapshot. B01–B14 upstream implementation and qualification closed; published-package consumer qualification remains B18. B15–B18 are not closed by this checkpoint. This evidence-only tracker update does not alter executable sources or gates; a new head's CI must be distinguished from this verified run.

### B15E / STRUCT-01/02, OPS
At df164a8, inventory remains 305 production source files (same as 2.3.1); size review identified CurlMultiTransport as a cohesive resource-owning scheduler with three duplicated cancellation/deadline/scheduler-failure settlement loops. Consolidate into one private settlement method with typed result factory callable used only on failure/cancellation/deadline paths; preserve active/unstarted metadata, request event ordering, original keys, cleanup and already completed results. Remove stray duplicate docblock. No public API or production type/file additions; net two private methods removed. Existing active/pre-admission cancellation, deadline, refill, stop-on-failure and process regressions retained. Hosted complexity/analysis/QA and sustained qualification pending. Do not treat raw file count as a defect or claim unmeasured speedup.

### B16C / PERF, MEM-01
PoolResult count-only queries previously materialized filtered result arrays. Count successful results directly and derive failed count from total minus successful; preserve public keyed successful()/failed() arrays and first-error semantics. No retained indexes, cached state or new types. Added empty, singleton success/failure and mixed sparse-key count parity test. B15E/B16C sustained gate must remain green versus 2.3.1; do not attribute previous +1.08/+1.09/+1.29% throughput measurements to this change. Hosted verification pending.

### B17C / COMPAT, CONFIG, OPS
Add unversioned upgrade guide from 2.3.1 (release number undecided), list extension/runtime requirements, Runwire 4 optional binding, strict HTTP peer verification and conservative address policy, IMAP capability refresh/UID-scoped fallback, spool trust and native gRPC fixture qualification, and additive explicit-null defaults with reflection-visible differences. Preserve historical release evidence, distinguish checkpoint measurements from current optimization, and require exact published consumer evidence under B18. Link guide in toctree and release checklist. Hosted docs and release acceptance pending; no release tag/version selected.

### B17D / B15E–B16C verification
Run 47267987628 at d5a1dd3: three analysis and six QA lanes, three benchmarks, Dovecot, Mailpit, Runwire present/absent, clean install, optional coldness and sustained HTTP passed. Sustained job 144823459487: candidate unbound +0.43%, +0.11%, -0.73% against 2.3.1 at c5/20/50; Runwire -0.78%, -0.02%, -2.80% vs candidate unbound. All unbound comparisons within unchanged 2% limit. Docs job 144823459541 failed solely on short heading underline at upgrade guide line 43. Correct heading length; no warning suppression. Native gRPC and release acceptance still active at snapshot. Final-head revalidation pending.

### B15F / STRUCT-02/05, OBS, PERF
Reviewed small-source inventory (<1000 bytes) across protocol domains: public exception hierarchy, enums, independent adapter contracts, protocol guards and value/result types retain distinct contracts; do not remove them based on size. Reuse existing BestEffortEventDispatcher::wrap() in seven protocol owners instead of unconditional nesting. Immutable graph copies and cooperative pool rebinding now retain a previously wrapped dispatcher; raw/null dispatchers retain best-effort semantics. No new production type, public signature, lifecycle state or event changes. Added identity, observer-exception isolation, single dispatch and null-dispatch regression. Hosted verification and representative sustained comparison pending. Full per-type review not asserted by this sample.

### B15G — structural review (STRUCT-01–17)
Scope: tree f154ecfa at 07423e9; full source path/size inventory, targeted source and method/ownership review of the large protocol owners and small-type candidates, current PHPForge rules and hosted diagnostics. Not a full per-file line-by-line source audit or executable-line density measurement. Review triggers are non-blocking. 305 production files (baseline 305), 121 below 1000 bytes (39.7%), median 1296 bytes; byte sizes are triage proxies only, not the STRUCT-13 executable-line, single-method or pass-through ratios. Domain counts: Email 167, HTTP 53, gRPC 31, Webhook 21, Core 14, Retry 8, Auth 7, Resilience 3, Integration 1. The source volume reflects multiple protocols, provider/security boundaries, immutable values, public extension points and test adapters distributed as library capabilities.

| Rule group | Review ruling and evidence |
| --- | --- |
| STRUCT-01/02/07/08 | IMAP socket transport (1262 lines), SMTP transport (912), POP3 (714), CurlMultiTransport and GeneratedStubGrpcInvoker own distinct protocol state/resource lifecycles. Their existing IO/parser/configuration collaborators have independent responsibilities. Avoid splitting by line count or merging IMAP/POP3/SMTP. B15E consolidated three identical settlement loops inside their owner; two methods removed. Existing 80/class and 12/function cognitive-complexity detector remains active through PHPStan. |
| STRUCT-03/04/06/12/13 | Inventory reviewed; no new production types in B15E/F/G. Small protocol enums, exceptions, request/response/result values, middleware, injectable transports and guards have real contracts. Do not equate file bytes with executable lines; precise density triggers have not been computed. |
| STRUCT-05/11 | B15F reused existing idempotent best-effort event wrapper across seven owners; B15G removes duplicate name/value validation on immutable HTTP header replacement, retaining complete constructor validation, case normalization, ordering and CRLF/control checks. PoolResult count-only allocation removed in B16C. |
| STRUCT-09 | CommunicationResult is the common delivery outcome; EmailSendResult, native gRPC status/message/metadata, webhook verification/replay and pool aggregates have distinct successful values and consumers. Do not merge into untyped bags. |
| STRUCT-10/14 | Public Email facade/factories, Emailer convenience methods, protocol transport/middleware and signer interfaces are intentionally callable or substitutable. Preserve existing entry points and legacy public types until a separately approved compatibility window; no new aliases. |
| STRUCT-15 | Explicit composition roots and optional Runwire binding; no container lookup introduced. Do not turn Runwire into required runtime dependency. |
| STRUCT-16/17 | Protocol enums model closed wire/domain values; existing PSR-4 layout and clean-install/coldness checks remain intact. Do not co-locate unrelated declarations merely to reduce file count. |

Prioritized findings: P1 duplicate immutable HTTP header validation fixed here; P2 IMAP/POP3 share repeated command-deadline/admission/timeout-restoration code, but currently use shared SocketMailboxRuntime for actual IO and preserve protocol-specific error strings, stop precedence and connection state. A further consolidation needs targeted lifecycle proof (no extra delegation or changed deadline renewal); not an established correctness defect. P2 ConcurrencyLimit is a scalar invariant wrapper constructed per pool; retain its existing public contract, consider eliminating internal allocation only if targeted component measurements justify a compatible path. P3 AbstractRawEmailTransport is constructor-only inheritance and Email/Emailer contain overlapping convenience entry points; existing public subclasses/constructors and compatibility prevent safe deletion without downstream review and agreed deprecation/version policy. P3 shared mailbox guards/DKIM helpers and separate HTTP versus inbound email header maps have reusable or protocol-specific validation/representation contracts; no forced merge. No speculative broad restructuring authorized by this audit.

Run 47268750873 at 07423e9: all three analyzer and six QA lanes, three benchmarks, clean install, release acceptance, docs, Dovecot, Mailpit, Runwire modes and optional coldness passed. Sustained job 144825956153 initially c50 -20.25%, unchanged reversed-order confirmation c5 -0.08%, c20 -0.66%, c50 -0.25% versus 2.3.1; gate passed, variability disclosed, no speedup claim. Native gRPC still running at snapshot; final qualification of B15G pending. Header regression covers existing-map immutability, mixed-case replacement, preserved key order, multiple values, invalid name, CRLF and NUL rejection. No security exceptions, threshold changes or detector suppression. B15 completion requires final-head checks and explicit disposition of deferred opportunities; published consumer qualification stays B18.

### B15H / P2 shared mailbox timeout boundary
Run 47270128191 at 4094eb4 passed all three analysis, six QA, three benchmark, release acceptance, docs, Dovecot, Mailpit, Runwire present/absent, optional coldness and sustained HTTP; native active at snapshot. Consolidate IMAP/POP3 command deadline calculation in existing SocketMailboxRuntime and use its shared read/write timeout application; preserve original earliest bound, invocation timing and protocol-specific expired messages. Four private methods removed from transports, one shared helper added, existing write helper promoted to shared internal use; no new types. Read timeout configuration now fails closed on stream_set_timeout failure (previously ignored), matching write safety; direction-specific diagnostics. Retain local connection restoration and operation admission checks to preserve state ownership and stop precedence rather than add dispatch for trivial state checks. Test earliest-bound identity and expired read timeout for both protocols; existing literal/multiline, write deadline, Dovecot and Runwire tests retained. Hosted verification pending.

### B15I / P2 scalar pool admission
Preserve the public ConcurrencyLimit value type and constructor contract, but share its invariant via an internal static assertion so the scheduler no longer allocates a temporary object on every sendMany() call. Existing start event/admission order, exception message, max concurrency and empty-pool behavior unchanged. Tests cover invalid zero/negative limits and a valid empty pool. No claim of material throughput improvement; representative hosted sustained comparison remains required. No new production type or supported public extension contract.

### B15J / P3 compatibility disposition
Reuse the existing idempotent dispatcher wrapper in Emailer, EmailSenderFactory, EmailMailboxFactory, EmailReceiverFactory, WebhookReceiver and WebhookVerifier; extends B15F to six remaining known construction owners. Existing observer isolation, event payloads and dependency ownership preserved; no new types or event APIs. Retain AbstractRawEmailTransport: LogEmailTransport and SpoolEmailTransport are final public subclasses and consumers can rely on that existing parent type/protected constructor contract; removing inheritance now changes observable subtype relationships, and removing the base breaks external subclasses. Keep Email::sender()/mailbox()/receiver() as composition roots; Emailer static construction remains the direct transport selection boundary, while EmailSenderFactory adds resolved configuration, host cancellation/deadline/stream-wait binding and fallback policy. These are not equivalent pass-through APIs; no speculative deprecation or removal. Keep mailbox UID/message-number, folder, flag and MIME part guards distinct: different wire semantics and public exception messages, with reuse across real/fake transports and public wrappers. DKIM and HTTP/email header representations remain distinct protocol boundaries. P3 review findings disposed as compatible wrapper consolidation plus justified retention, not silent deletion. All P1/P2 changes now implemented, P3 structural decisions recorded. Exact STRUCT-13 executable-line/pass-through ratios remain unmeasured (inventory proxies only); no claim of exhaustive per-file compliance. Final hosted analysis, QA, integration, docs and sustained HTTP required; B18 consumer qualification not performed.

### B15K / QA fixture remediation
Run 47271306348 at fdd9c0a: all three analysis lanes, three benchmarks, independent Dovecot/Mailpit, Runwire present/absent, optional coldness, clean install and docs passed; all six QA lanes failed the same seven literal/multiline tests (534 passed). Their injected php://temp handles cannot apply socket timeouts. Replace the artificial input streams with small real socket pairs, close the writer to reproduce EOF, preserve literal/dot-stuffing/truncation and injected-clock assertions. Add explicit non-timeout-capable stream rejection control. Do not weaken B15H fail-closed socket read/write timeout behavior. Final hosted verification pending.

### B15L / fixture cleanup ownership
Run 47271769089 at 75f2595: previously failing literal and multiline assertions passed in completed QA lanes; PHP 8.4 analysis exposed one Psalm MissingThrowsDocblock at fixture catch/rethrow of Throwable. Use a success-state flag and finally to close the peer always and close the reader only if initialization failed. Preserve the actual RuntimeException contract without arbitrary broad exception annotation, maintain EOF behavior and all fail-closed controls. Hosted revalidation pending.

### B18A / native gRPC CI setup efficiency
Prior exact-head 62f0449 run 47272045406: all three analysis, six QA, three benchmarks, release acceptance (542 tests / 3140 assertions), documentation, independent Mailpit/Dovecot, Runwire present/absent, clean install, optional coldness and sustained HTTP passed; native extension build still running at snapshot. Replace repeated unconditional PECL compilation with existing compatible extension detection, exact-key binary cache restore, compatible distro package probe and Clang 1.86.0 fallback on miss. Cache identity includes OS release, runner architecture, PHP exact version/ZTS/debug, extension API directory, libc and required extension/build recipe; no prefix restores. Cache only grpc.so, save only after native tests pass; check exact cached/built version and retain minimum 1.86.0 prerequisite, Composer/Python dependencies, TLS and all native test gates. No production change. Cold and warm hosted paths require verification; invalid restored binary fails closed, bump cache recipe key if necessary. Published package qualification and release remain pending.

### B18B / independent hosting-style native compatibility
User requires native gRPC compatibility with a hosting-provider-installed extension, not just a locally compiled latest version. gRPC is an optional external PHP extension, not part of core PHP. Replace the single fallback lane with a fail-fast-disabled two-mode PHP 8.5 matrix: packaged installs the configured distribution's signed php8.5-grpc binary via apt, verifies package ownership of grpc.so, and never uses source or cached fallback; versioned requires exact 1.86.0 and retains Clang installation/cache on miss. The packaged lane intentionally records and exercises the distro-selected extension even if below 1.86.0, rather than asserting source-version equivalence or recommending obsolete versions. Both independently run the full unchanged native suite, including clean shutdown, TLS and cancellation, with the same audited current Composer dependencies and Python peer. Prior 1.85.4 crash remains relevant historical evidence, not assumed solved for all packaged versions. Cache saved only after versioned native tests pass. Update hosting guidance and release checklist. No library runtime installation or new required dependency. Both lanes must pass before native compatibility is certified; binary availability and warm cache are unverified. B18 consumer remains separate.

### B18C / real binary distribution qualification
Run 47274896275 at 9e369a8: all 22 non-native executed jobs passed, packaged job 144846181067 failed at apt install before any tests: Ubuntu's configured repositories have no php8.5-grpc. Versioned job still active. The Ubuntu PPA currently does not expose a current php-grpc source directory; do not add speculative binary sources or compile in the packaged lane. Remi EL9 PHP 8.5 RPM repository has published php-pecl-grpc 1.86.0 (https://rpms.remirepo.net/enterprise/9/php85/x86_64/repoview/ and current mirror https://ftp.riken.go.jp/Linux/remi/enterprise/9.4/php85/x86_64/repoview/). Use a standard AlmaLinux 9 container on ubuntu-latest and Remi signed module RPMs; assert rpm ownership of grpc.so, PHP 8.5 and extension load; install Composer via SHA384-verified official installer and Python 3.12 venv. Separate native jobs, identical reusable local composite action for audited dependencies, ephemeral TLS fixture and native tests. Ubuntu versioned cache/build retained. Both independent lanes mandatory; new setup not yet verified. No application changes, no source fallback in packaged lane, no weakened tests.

### B18D / shared audit policy and container checkout ownership
Run 47277306463 at e6f37a0 completed with 22 successful non-native jobs, two native failures and two non-applicable skips. Packaged job 144854110995 successfully installed signed Remi PHP CLI 8.5.13 and php-pecl-grpc 1.86.0 RPM (rpm ownership check and php --ri grpc passed); versioned job 144854111139 completed the requested 1.86.0 installation and staging on Ubuntu 26.04. Both installed grpc/grpc 1.86.0, google/protobuf 5.36.2, and grpcio 1.86.0 and reported no security advisories. Both failed before wire tests because raw composer audit defaults to failing on abandoned doctrine/annotations 2.0.2, already present in the shared PHPForge dev toolchain. Align the composite native action with the existing mandatory PHPForge composer ic:release:audit policy (ComposerAuditor reports abandonment, fails on advisories or unsuccessful audit); no advisory suppression, audit bypass or dependency override. Register only GITHUB_WORKSPACE as safe.directory in packaged container to eliminate Composer's root-version ownership warning; no wildcard trust. Packaged availability confirmed, native wire tests and successful cache save/restore still pending. All prior implementation, performance, documentation and standard analyzer/QA gates remain green for e6f37a0. Exact STRUCT-13 executable-line ratios remain unmeasured and published-package consumer certification awaits an authorized release. No production changes.

### B18E / 2.4.0 release preparation
Hosted run 47279351572 at 360933190500f9225a57096ab721dd61888db3a2: 24 successful, zero failed, two non-applicable skips; 542 tests / 3140 assertions, all supported analyzer/QA/benchmark lanes, zero advisories, both native lanes 3 tests / 55 assertions each and clean exit, packaged Remi PHP 8.5/ext-grpc 1.86.0 verified, versioned 1.86.0 compiled and cache saved. Sustained unbound +0.20%, -1.16%, +24.49% at c5/20/50; Runwire separately -0.87%, +0.35%, -21.47% versus unbound; substantial c50 variance, no generalized speedup claimed. 158/158 threads resolved. Select 2.4.0 minor with documented optional Runwire 4 binding compatibility change, stricter security policy and reflection-visible defaults. No blanket backwards-compatibility guarantee or exhaustive public API diff asserted. STRUCT-13 triggers are non-blocking; precise executable-line/trivial-method/pass-through metrics remain unmeasured; prior full inventory and targeted review with all P1/P2 implemented and P3 justified are retained. Final docs/cleanup head and warm cache require verification. Preserve tracker via immutable history before removal; B18 published-package consumer remains post-release. No merge or tag.
