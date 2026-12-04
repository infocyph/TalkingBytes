Performance
===========

HTTP
----

- use streaming download/upload for large payloads
- set max body/download/upload limits
- use the rolling concurrent pool for high-latency fan-out
- scope mutable cookie/resilience collaborators deliberately in persistent workers

Email
-----

- use streaming message build/send paths for large attachments
- use parser limits to bound inbound complexity
- use lazy IMAP part fetch where attachment payload is deferred
- keep mailbox/socket connection state execution- or worker-owned

gRPC
----

- set deadlines per call
- enable retry only for idempotent/transient failures
- scope generated/native stubs and channels according to the host lifecycle

Persistent runtimes
-------------------

TalkingBytes does not use a process-global runtime registry for protocol state.
Long-lived hosts should reuse immutable graphs and explicitly scope mutable
collaborators such as cookie jars, resilience objects, mailbox sessions, native
gRPC clients, fakes, and spies.

Use ``CancellationSignal`` to adapt host stop/heartbeat/release state into
retry, wait, stream, pool, mailbox, sendmail, and inbound gRPC boundaries.
Elapsed durations and internal deadlines use monotonic time; wall-clock time is
reserved for protocol semantics that require a real timestamp.

Optional capabilities remain cold until selected. Do not preload native gRPC,
IMAP, POSIX, PCNTL, or Sodium merely because another protocol is active.

General
-------

- keep retries bounded with backoff and jitter
- emit events/metrics for timing and failure analysis
- use fake transports for local and CI determinism
- keep CPU microbenchmarks separate from network, disk, and child-process I/O

Benchmarks
----------

Run the repeatable component benchmark suite with ``composer ic:benchmark``.
Record the PHP version, extensions, OPcache state, operating system, hardware,
and peak memory where meaningful before comparing runs.

The native suite includes:

- HTTP request/auth preparation, immutable and resolved factory construction,
  fake/cookie-enabled sends, and middleware/resilience composition
- webhook signing, parsing, verification, replay claim, and duplicate rejection
- gRPC request construction, unary callback dispatch, and inbound dispatch
- email preparation, raw build/stream build, parser, null send, fake send, and
  the existing 1/10/25 MB streaming payload cases
- inbound multipart parsing with an 800 KiB Base64 attachment through
  ``LargeEmailBench::benchParseBase64Attachment``; measure this separately from
  outbound streaming builds and the HTTP fan-out workload
- resilience primitive overhead

The rolling cURL-multi scheduler is also covered by deterministic local-server
tests that prove a freed concurrency slot is refilled before a slow peer
completes. Treat end-to-end network/process benchmarks separately from CPU
microbenchmarks.

Inbound Base64 parsing
----------------------

The Base64 decoder validates complete quartets and decoded-byte limits directly
in its hot loop. Keep incomplete-tail helpers outside that loop: per-quartet
helper calls caused an approximately 11% local HTTP parsing regression.
``LargeEmailBench::benchParseBase64Attachment`` covers the 800 KiB inbound
attachment workload separately from outbound message construction.

Matched local correction checks used PHP 8.5.4, CLI OPcache enabled, JIT disabled,
one HTTP worker, and 20-second measured windows after warm-up. Every response
validated the decoded attachment size and SHA-256. Only the decoder changed
between the original 2.3 baseline and the corrected candidate.

- One client, baseline/candidate/candidate/baseline order: median successful RPM
  was 1,362.79 versus 1,368.11 (candidate +0.39%).
- Four clients, both orders combined: median successful RPM was 1,325.39 versus
  1,322.75 (candidate -0.20%). The initial four-client batch measured -3.00%;
  repeating the unchanged code in reversed order measured +1.44%. Preserve both
  batches as variability evidence rather than claiming a throughput gain.
- All measured responses were valid, with zero errors or timeouts. Four-client
  windows used approximately 99% of one CPU and at most 55 MiB RSS.

These measurements show recovery for this local parsing workload. They do not
replace the sustained fan-out gate or establish production deployment capacity.

Runwire 2.3 evidence
--------------------

The HTTP benchmark suite records three additional composition costs:
``benchUnboundFactoryConstruction``, ``benchRunwireBoundFactoryConstruction``
and ``benchRunwireBoundResolvedFactoryConstruction``. Keep these results beside
the existing resolved-factory and transport benchmarks when reviewing a 2.3
candidate.

The Runwire integration tests use real coroutine scheduling around local
HTTP/SMTP/IMAP/POP3/process fixtures to verify that a host peer continues to
progress during every wait documented as cooperative. Those tests are fairness
and ownership evidence, not a substitute for sustained throughput evidence.

Sustained HTTP release gate
---------------------------

The release workflow runs a same-runner sustained local HTTP fan-out
comparison. The current remediation baseline is tag ``2.3.1``; the workflow
checks out that release and the candidate head separately and
drives the same delayed local HTTP fixture at concurrency ``5``, ``20``, and
``50``. Each level uses a one-second warm-up followed by three measured
five-second steady-state trials. The gate records successful RPM, p50/p95/p99
**batch** latency, errors, timeouts, CPU, peak memory, resource count, and
resource delta. The JSON reports are retained as the
``sustained-http-performance`` workflow artifact.

Implementation-acceptance run ``37043405571`` compared 2.2 revision
``ed7873c033498132a169b792e63f601aef98d1ca`` with 2.3 revision
``cfb59a1995fb7e84e5cc5726f689b1f5021b9765``:

- concurrency 5: 2.2 ``27,059.92 RPM``; 2.3 unbound ``27,099.24 RPM``
  (``+0.15%``); Runwire-bound ``26,772.98 RPM`` (``-1.20%`` versus 2.3
  unbound)
- concurrency 20: 2.2 ``91,990.37 RPM``; 2.3 unbound ``92,489.02 RPM``
  (``+0.54%``); Runwire-bound ``91,636.85 RPM`` (``-0.92%`` versus 2.3
  unbound)
- concurrency 50: 2.2 ``179,151.79 RPM``; 2.3 unbound ``176,790.43 RPM``
  (``-1.32%``); Runwire-bound ``177,472.56 RPM`` (``+0.39%`` versus 2.3
  unbound)
- all warm-up and measured windows recorded zero errors and zero timeouts
- all three candidate levels recorded resource delta ``0`` and max resource
  count ``8``
- candidate unbound max CPU across the three levels was ``40.72%`` and peak
  memory was ``8 MiB``; Runwire-bound max CPU was ``40.93%`` and peak memory
  was ``10 MiB``

All three levels passed in that historical 2.2-to-2.3 comparison. The current
2% release regression threshold is enforced independently at every concurrency
level for the directly comparable 2.3.1 unbound-to-candidate unbound path.
Runwire-bound throughput is characterized separately; do not treat those
measurements as a before/after Runwire threshold.

Verified remediation checkpoint
-------------------------------

Hosted run `47262959400 <https://github.com/infocyph/TalkingBytes/actions/runs/47262959400>`_
verified revision ``26df1fa`` before the subsequent structural optimization.
Compared with 2.3.1, candidate unbound successful RPM was +1.08%, +1.09%
and +1.29% at concurrency 5, 20 and 50 respectively. Runwire-bound RPM was
-0.47%, -0.60% and -1.93% relative to the candidate unbound mode. All three
unbound comparisons passed the existing 2% gate. These are checkpoint results,
not measurements of later changes or a universal deployment capacity claim.

2.4.0 qualification checkpoint
------------------------------

Hosted run `47279351572 <https://github.com/infocyph/TalkingBytes/actions/runs/47279351572>`_
at revision ``3609331`` passed the 2% unbound regression gate against 2.3.1.
Successful RPM (baseline / candidate unbound / candidate Runwire):

- c5: 28,232.71 / 28,289.95 / 28,044.77; unbound +0.20%.
- c20: 104,310.76 / 103,104.81 / 103,464.19; unbound -1.16%.
- c50: 179,772.72 / 223,792.33 / 175,745.61; unbound +24.49%.

The c50 dispersion is substantial: Runwire was -21.47% relative to the
candidate unbound measurement in that run. A previous candidate run
47272045406 measured -2.72% unbound at c50 initially and -0.21% in the
unchanged reversed-order confirmation. Treat these as variable hosted
measurements; no general throughput improvement or Runwire parity is claimed.
The final release head must pass its own gate.

Production RPM is host-owned
----------------------------

The repository sustained test is a representative library-owned local fan-out
measurement, not a universal application capacity claim. TalkingBytes cannot
publish one meaningful production RPM or latency percentile for every framework,
downstream service, network, TLS/DNS environment, worker count, and host
scheduler. Integrating applications that require deployment capacity numbers
should additionally record successful RPM, p50/p95/p99, failures, timeouts, CPU,
memory, queue growth, active handles, downstream concurrency, and the exact
runtime/extension/OPcache/hardware revisions on their production-equivalent host.
Do not count failed or timed-out work as throughput.

Soak evidence
-------------

``tests/RuntimeSoakTest.php`` repeatedly creates and releases protocol graphs
and uses ``WeakReference`` plus garbage collection to detect accidental
process-global retention. It also verifies that new mutable fake/replay graphs
start with clean state. This is intentionally machine-independent; do not replace
it with fragile absolute memory or timing thresholds.

These benchmarks and soak tests do not establish production application RPM.
Measure sustained successful RPM separately on the production-equivalent host
application and include concurrency, failures, timeouts, latency percentiles,
and memory in that result. The integrating host application owns attribution
between its bridge/framework overhead and TalkingBytes protocol work.
