# Module loading performance

Every request validates the complete composed runtime plan. Every later load
rechecks selected physical paths. The loader can reuse path checks within one
preflight, maintain canonical completion counters and a DFS prefix, and skip
canonical execution on an empty load. Never use a persistent validation cache
or relax path checks. The private tracing callback permits local loader
operation closures through the compiler dynamic-site registry without creating
a dependency edge. Other expressions fail drift checks.

## Method and scope

Use the [route measurement and runtime-plan checks](../TESTING.md#module-loader-phase-measurement)
in disposable PHP and migrated database environments. Measure actual robots,
Home, Gallery and authenticated Admin routes, including telemetry where
applicable. Match the baseline and candidate, distinguish OPcache-off,
opcode-cold and warm observations, and report route assertions and loader
phase identity. Use matched tracing. Includes are part of execution time.
Request totals include DB, scheduler and shutdown. Allocator peak excludes
process RSS and shared OPcache. Reset OPcache only in the isolated server,
verify its hit/miss counters and do not infer cold disk or DB caches.

<a id="warm-requests"></a>
<a id="opcache-off"></a>
<a id="opcache-on"></a>
<a id="opcode-cold-requests"></a>
<a id="repeated-calls-and-decision"></a>

Maintain OPcache freshness on deployment through timestamp validation or a
controlled reload/reset. Use paired measurements before claiming impact.
Repeated references are not repeated execution or a cache criterion.

## Evidence and qualification boundary

Keep exact source and fixture identities and route observations separate from
BASIC and hosted FULL. Runtime kernel regressions cover shared paths, escapes
via traversal or symlinks, cycles, unselected nodes, missing files, canonical
order, include-local scope, empty/repeated loads, later changes to the
filesystem and partial DFS-prefix completion. Use the existing registry.
