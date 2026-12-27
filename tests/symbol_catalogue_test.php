<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/symbol_catalogue_test.php
 * Module Type: Regression Test
 * Purpose: Verify source analysis and safe snapshots using tiny disposable PHP trees.
 * Responsibilities: Cover disconnected ZIP chains, cycles, query bounds and freshness.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

use const Gallery\Tools\SymbolCatalogue\CACHE;
use const Gallery\Tools\SymbolCatalogue\PARSER;
use function Gallery\Tools\SymbolCatalogue\classify;
use function Gallery\Tools\SymbolCatalogue\criticalExecutionEdges;
use function Gallery\Tools\SymbolCatalogue\git;
use function Gallery\Tools\SymbolCatalogue\query;
use function Gallery\Tools\SymbolCatalogue\reachable;

$repository = dirname(__DIR__);
require_once $repository . '/tools/symbol-catalogue/cli.php';

/**
 * Fail with the violated catalogue fixture contract.
 * @param bool $condition Whether the contract holds.
 * @param string $message Evidence label to report on failure.
 * @return void
 */
function catalogueAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

// Compare the reported cuts with an independent remove-and-reach simulation.
$vertices = ['r1', 'r2', 'a', 'b', 'c', 'd'];
$rootsForCuts = [
    ['id' => 'r1', 'context' => 'production', 'evidence' => 'entry one'],
    ['id' => 'r1', 'context' => 'production', 'evidence' => 'entry one alias'],
    ['id' => 'r2', 'context' => 'production', 'evidence' => 'entry two'],
];
$callsForCuts = [['r1', 'a'], ['r1', 'a'], ['a', 'b'], ['b', 'a'], ['a', 'c'], ['r2', 'c'], ['c', 'd']];
$referencesForCuts = array_map(static fn (array $pair): array => [
    'caller' => $pair[0], 'target' => $pair[1], 'kind' => 'executable_call', 'evidence' => null,
], $callsForCuts);
$referencesForCuts[0]['receiver_property'] = ['name' => 'worker'];
$referencesForCuts[] = ['caller' => 'r2', 'target' => 'a', 'kind' => 'type_reference'];
$cuts = criticalExecutionEdges([
    'symbols' => array_fill_keys($vertices, [
        'reachability' => 'production', 'kind' => 'function', 'source_contexts' => ['production'],
    ]),
    'roots' => $rootsForCuts,
    'references' => $referencesForCuts,
], 20, null);
$simulation = ['' => ['r1' => true, 'r2' => true]];
foreach ($callsForCuts as [$caller, $target]) {
    $simulation[$caller][$target] = true;
}
$expectedCuts = [];
foreach ($simulation as $caller => $targets) {
    foreach ($targets as $target => $_) {
        $withoutPair = $simulation;
        unset($withoutPair[$caller][$target]);
        $lost = count($vertices) + 1 - count(reachable([''], $withoutPair));
        if ($lost > 0) {
            $expectedCuts[$caller . '/' . $target] = $lost;
        }
    }
}
$actualCuts = $siteCounts = [];
foreach ($cuts['rows'] as $row) {
    $key = ($row['caller'] ?? '') . '/' . $row['target'];
    $actualCuts[$key] = $row['affected_records'];
    $siteCounts[$key] = $row['site_count'];
}
ksort($expectedCuts);
ksort($actualCuts);
catalogueAssert($actualCuts === $expectedCuts && $cuts['critical_pairs'] === count($expectedCuts)
    && $siteCounts['/r1'] === 2 && $siteCounts['r1/a'] === 2,
    'Critical cuts must agree with the simulation through cycles, alternate routes and duplicate sites.');

/**
 * Remove files created below the fixture directory.
 * @param string $path Directory or file belonging to this fixture.
 * @return void
 */
function catalogueRemoveFixture(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        unlink($path);
        return;
    }
    foreach (new FilesystemIterator($path) as $entry) {
        catalogueRemoveFixture($entry->getPathname());
    }
    rmdir($path);
}

$symbols = array_fill_keys(['route', 'stream', 'test', 'zip_front', 'zip_writer', 'loop_a', 'loop_b'],
    ['source_contexts' => ['production']]);
$edges = [];
foreach ([
    ['route', 'stream'], ['route', null], ['test', 'loop_a'], ['zip_front', 'zip_writer'],
    ['zip_writer', 'zip_front'], ['loop_a', 'loop_b'], ['loop_b', 'loop_a'],
] as [$caller, $target]) {
    $edges[] = ['caller' => $caller, 'target' => $target, 'kind' => 'executable_call', 'status' => $target ? 'resolved' : 'unresolved'];
}
$graph = classify($symbols, $edges, [
    ['id' => 'route', 'context' => 'production'],
    ['id' => 'test', 'context' => 'test'],
], false);
catalogueAssert($graph['classification']['stream']['reachability'] === 'production', 'Missing active download path.');
catalogueAssert($graph['classification']['loop_b']['reachability'] === 'non_production_only', 'Missing test-only cycle.');
catalogueAssert($graph['classification']['zip_writer']['uncertain'], 'Unknown production dispatch must preserve uncertainty.');
catalogueAssert(in_array(['zip_front', 'zip_writer'], $graph['components']['cycles'], true), 'Disconnected ZIP SCC missing.');
catalogueAssert(in_array(['zip_front', 'zip_writer'], $graph['components']['disconnected'], true), 'Disconnected ZIP chain missing.');
echo "Symbol catalogue graph fixtures passed.\n";

$parser = $repository . '/' . CACHE . '/' . PARSER;
if (!is_dir($parser)) {
    echo "Install the local PHP-Parser to exercise the catalogue end-to-end fixture.\n";
    exit(0);
}

$fixture = sys_get_temp_dir() . '/gallery-symbols-' . bin2hex(random_bytes(8));
mkdir($fixture);
try {
    mkdir($fixture . '/app/bootstrap', 0777, true);
    mkdir($fixture . '/tools/symbol-catalogue', 0777, true);
    mkdir($fixture . '/' . CACHE, 0777, true);
    // Keep the installed parser outside both fixture trees without cloning its bytes.
    symlink($parser, $fixture . '/' . CACHE . '/' . PARSER);
    copy($repository . '/tools/symbol-catalogue/explorer.html', $fixture . '/tools/symbol-catalogue/explorer.html');
    file_put_contents($fixture . '/.gitignore', "/cache/\n");
    file_put_contents($fixture . '/app/bootstrap/dispatch.php', <<<'SOURCE'
    <?php
    $routes = [
        'download_fixture' => '\\Fixture\\Download\\route',
    ];
    SOURCE);
    file_put_contents($fixture . '/app/fixture.php', <<<'SOURCE'
    <?php
    namespace Fixture\Shared {
        interface Contract { public function write(int $count = 1): string; }
        trait Writer { public function emit(): void { emitFile(); } }
        class Base {
            public function __construct() {}
            public static function stream(): void { emitFile(); }
        }
        enum Mode: string { case Normal = 'normal'; }
        function emitFile(): void {}
        function duplicate(): void {}
        if (false) { function conflict(): void {} } else { function conflict(): void {} }
    }
    namespace Fixture\Download {
        use Fixture\Shared\{Base as ParentWriter, Writer};
        use function Fixture\Shared\emitFile as emit;
        class Repository extends ParentWriter { use Writer; }
        /** Fixture PHPDoc with literal </script><script>window.__symbolTest = true</script>
         * @throws \RuntimeException Fixture claim.
         */
        function route(Repository $writer, callable $runtime, int $count = 1): void {
            emit();
            strlen('Fixture\Download\unboundArgument');
            \Fixture\Shared\conflict('Fixture\Download\unboundArgument');
            Repository::stream();
            new Repository();
            $writer->emit();
            register_shutdown_function('Fixture\Shared\emitFile');
            $runtime();
            invoke(static fn (): int => liveClosure());
            invoke('Fixture\Download\liveLiteral');
            discard(static fn (): int => unusedClosure());
            $local = 'Fixture\Download\localTarget';
            $local();
            if ($count > 5) { $possible = 'Fixture\Download\ambiguousOne'; }
            else { $possible = 'Fixture\Download\ambiguousTwo'; }
            $possible();
            \Gallery\Services\maintenance_center_execution_step_unlocked();
            \Gallery\Services\maintenance_center_analysis_step_unlocked();
            \Gallery\Services\unreviewed_analysis_projection();
        }
        function duplicate(): void {}
        function invoke(callable $same): void { $same(); }
        function discard(callable $same): void {}
        function liveClosure(): int { return 1; }
        function liveLiteral(): void {}
        function unboundArgument(): void {}
        function unusedClosure(): int { return 0; }
        function localTarget(): void {}
        function ambiguousOne(): void {}
        function ambiguousTwo(): void {}
        function testOnlyFunction(): void {}
        function isolatedProduction(): void {}
        function zipFront(): void { zipWriter(); }
        function zipWriter(): void { zipFront(); }
        /** @throws UnknownType */
        function ownedUnresolvedFixture(callable $callback): void {
            $callback();
            $callback();
            $callback();
            $callback();
        }
    }
    SOURCE);
    file_put_contents($fixture . '/app/factory-receivers.php', <<<'SOURCE'
    <?php
    namespace Fixture\Factories {
        interface Left {}
        interface Right {}
        class Base {
            public function inherited(): void {}
            public function overridden(): void {}
            private function scoped(): void {}
            public function privateScope(): void { finalReceiver()->scoped(); }
        }
        final class Receiver extends Base implements Left, Right {
            function direct(): void {}
            public function overridden(): void {}
            public function scoped(): void {}
            public function callableOnly(): void {}
            private function hidden(): void {}
            public function __call(string $name, array $args): void {}
        }
        final class Other {}
        function finalReceiver(): Receiver { return new Receiver(); }
        function openReceiver(): Base { return new Receiver(); }
        function nullableReceiver(): ?Receiver { return null; }
        function nullableUnion(): Receiver|null { return null; }
        function unionReceiver(): Receiver|Other { return new Other(); }
        function intersectionReceiver(): Left&Right { return new Receiver(); }
        /** @return Receiver */
        function documentedReceiver() { return new Receiver(); }
        if (false) { function duplicateFactory(): Receiver { return new Receiver(); } }
        else { function duplicateFactory(): Other { return new Other(); } }
    }
    namespace {
        function fallbackReceiver(): \Fixture\Factories\Receiver { return new \Fixture\Factories\Receiver(); }
        function shadowedReceiver(): \Fixture\Factories\Receiver { return new \Fixture\Factories\Receiver(); }
    }
    namespace Fixture\Consumers {
        use Fixture\Factories\Receiver as Product;
        use function Fixture\Factories\finalReceiver as make;
        function localReceiver(): Product { return make(); }
        function shadowedReceiver(): object { return new \stdClass(); }
        function factoryCalls(string $factory, string $method): void {
            make()->direct();
            localReceiver()->inherited();
            fallbackReceiver()->overridden();
            \Fixture\Factories\nullableReceiver()?->direct();
            \Fixture\Factories\nullableReceiver()->direct();
            \Fixture\Factories\nullableUnion()?->direct();
            make()->callableOnly(...);
            \Fixture\Factories\duplicateFactory()->direct();
            \Fixture\Factories\openReceiver()->overridden();
            \Fixture\Factories\unionReceiver()->direct();
            \Fixture\Factories\intersectionReceiver()->direct();
            \Fixture\Factories\documentedReceiver()->direct();
            shadowedReceiver()->direct();
            make()->absent();
            make()->hidden();
            make()->$method();
            $factory()->direct();
            make(...)->direct();
        }
    }
    SOURCE);
    file_put_contents($fixture . '/app/property-receivers.php', <<<'SOURCE'
    <?php
    namespace Fixture\Properties;
    use Fixture\Factories\Receiver as Target;

    final class TypeOnly { public function neverCalled(): void {} }
    final class PropertyTarget {
        public function fromDeclaration(): void {}
        public function fromPromotion(): void {}
        public function fromInheritance(): void {}
    }
    class OwnerBase {
        protected PropertyTarget $inherited;
        private PropertyTarget $hidden;
    }
    final class Owner extends OwnerBase {
        private PropertyTarget $declared;
        private TypeOnly $typeOnly;
        private \Fixture\Factories\Base $openTarget;
        private Target|TypeOnly $unionTarget;
        private Target&\Countable $intersectionTarget;
        /** @var Target */
        private $documented;
        public function __construct(private PropertyTarget $promoted, private ?Target $optional) {}
        public function __get(string $name): Target { return new Target(); }
        public function calls(string $name): void {
            $this->declared->fromDeclaration();
            $this->promoted->fromPromotion();
            $this->inherited->fromInheritance();
            $this->optional?->direct();
            $this->optional->direct();
            $this->optional->callableOnly(...);
            $this->openTarget->overridden();
            $this->unionTarget->direct();
            $this->intersectionTarget->direct();
            $this->$name->direct();
            $this->missing->direct();
            $this->optional->absent();
            $this->documented->direct();
            $this->hidden->fromInheritance();
        }
    }
    if (false) {
        final class Ambiguous { private Target $value; }
    } else {
        final class Ambiguous { private TypeOnly $value; }
    }
    final class AmbiguousOwner {
        public function __construct(private Ambiguous $value) {}
        public function calls(): void { $this->value->direct(); }
    }
    class ExtensibleOwner {
        protected Target $replaceable;
        public function calls(): void { $this->replaceable->direct(); }
    }
    SOURCE);
    mkdir($fixture . '/app/runtime');
    mkdir($fixture . '/public');
    foreach (['app/bootstrap.php', 'app/runtime/bridge.php', 'app/runtime/Kernel.php',
        'app/runtime/Router.php', 'app/runtime/RouteRegistry.php', 'app/runtime/ModuleLoader.php'] as $source) {
        copy($repository . '/' . $source, $fixture . '/' . $source);
    }
    file_put_contents($fixture . '/public/index.php',
        '<?php \Gallery\Core\cms_run(); \Fixture\Consumers\factoryCalls("dynamic", "dynamic");
        (new \Fixture\Properties\Owner(new \Fixture\Properties\PropertyTarget(), null))->calls("dynamic");');
    mkdir($fixture . '/app/services/maintenance_center', 0777, true);
    mkdir($fixture . '/scripts');
    mkdir($fixture . '/tests');
    file_put_contents($fixture . '/scripts/cooperative_renew.php', '<?php function renewFixture(): void {} renewFixture();');
    file_put_contents($fixture . '/tests/callback_test.php', <<<'SOURCE'
    <?php
    \Fixture\Download\invoke('Fixture\Download\testOnlyFunction');
    function aaTestFirst(): void {}
    SOURCE);
    file_put_contents($fixture . '/app/services/maintenance_center/registry.php', <<<'SOURCE'
    <?php
    namespace Gallery\Services;
    function maintenance_center_task_registry(): array {
        return [
            'fixture' => [
                'executor' => __NAMESPACE__ . '\\fixture_executor',
                'analyzer' => 'Gallery\\Services\\fixture_analyzer',
            ],
            'dynamic' => ['analyzer' => strtolower('Gallery\\Services\\dynamic_analyzer')],
        ];
    }
    function fixture_executor(): void {}
    function fixture_analyzer(): void {}
    function dynamic_analyzer(): void {}
    function unrelated_executor(): void {}
    SOURCE);
    file_put_contents($fixture . '/app/services/maintenance_center/execution.php', <<<'SOURCE'
    <?php
    namespace Gallery\Services;
    function maintenance_center_execution_step_unlocked(): void {
        $key = 'fixture';
        $registry = maintenance_center_task_registry();
        $task = $registry[$key] ?? null;
        $executor = (string) ($task['executor'] ?? '');
        if (is_callable($executor)) { $executor(); }
    }
    SOURCE);
    file_put_contents($fixture . '/app/services/maintenance_center/analysis.php', <<<'SOURCE'
    <?php
    namespace Gallery\Services;
    function maintenance_center_analysis_step_unlocked(): void {
        $key = 'fixture';
        $registry = maintenance_center_task_registry();
        $task = $registry[$key] ?? null;
        $analyzer = (string) ($task['analyzer'] ?? '');
        if (is_callable($analyzer)) { $analyzer(); }
    }
    function unreviewed_analysis_projection(): void {
        $key = 'fixture';
        $registry = maintenance_center_task_registry();
        $task = $registry[$key] ?? null;
        $analyzer = (string) ($task['analyzer'] ?? '');
        if (is_callable($analyzer)) { $analyzer(); }
    }
    SOURCE);
    file_put_contents($fixture . '/tests/source-assertions.md', "Check app/fixture.php retains its source contract.\n");
    file_put_contents($fixture . '/zz-symbol.md', "The fixture invokes zipWriter.\nOther text.\nZIPWRITER\nzipWriter\nzipWriter\n");
    git($fixture, ['init', '-q']);
    git($fixture, ['add', '.']);
    git($fixture, ['-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', 'commit', '-qm', 'Fixture']);
    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $severity, $file, $line);
    }, E_ALL);
    try {
        [$code, $generated] = query($fixture, 'generate', '', []);
    } finally {
        restore_error_handler();
    }
    catalogueAssert($code === 0 && $generated['coverage']['root_gaps'] === [], 'Fixture generation or route discovery failed.');
    $path = $fixture . '/' . CACHE . '/index.json';
    $index = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $rootCuts = query($fixture, 'critical-edges', '', ['provenance' => 'root', 'limit' => '1'])[1];
    catalogueAssert($rootCuts['production_reached'] === $generated['coverage']['reachability']['production']
        && count($rootCuts['rows']) === 1 && $rootCuts['rows'][0]['provenance'] === ['root']
        && $rootCuts['uncertainty'] === $generated['coverage']['uncertainty'],
        'Critical root projection must preserve production counts and unresolved evidence.');
    $receiverEdges = $pendingReceivers = [];
    $kernelEdge = false;
    $propertyEdges = $pendingProperties = $runtimeProperties = [];
    $typeOnlyReference = false;
    foreach ($index['references'] as $edge) {
        $caller = $index['symbols'][$edge['caller']]['name'];
        if ($caller === 'Fixture\Consumers\factoryCalls') {
            if (isset($edge['receiver_return'])) {
                $receiverEdges[] = [
                    $index['symbols'][$edge['target']]['name'], $edge['kind'],
                    $edge['receiver_return']['nullable'], $edge['receiver_return']['nullsafe'],
                ];
            } elseif ($edge['reason'] === 'unknown_or_dynamic_receiver') {
                $pendingReceivers[] = $edge['evidence'];
            }
        }
        if ($caller === 'Gallery\Core\cms_run' && isset($edge['receiver_return'])) {
            $target = $index['symbols'][$edge['target']];
            $factory = $index['symbols'][$edge['receiver_return']['factory']];
            $kernelEdge = $edge['path'] === 'app/bootstrap.php' && $edge['kind'] === 'executable_call'
                && $target['path'] === 'app/runtime/Kernel.php' && str_ends_with($target['name'], 'Kernel::run')
                && $target['reachability'] === 'production' && $factory['path'] === 'app/runtime/bridge.php'
                && $factory['name'] === 'Gallery\Core\cms_runtime_kernel';
        }
        if ($caller === 'Fixture\Properties\Owner::calls') {
            if (isset($edge['receiver_property'])) {
                $property = $edge['receiver_property'];
                $propertyEdges[] = [
                    $property['name'], $index['symbols'][$property['declaration']]['name'],
                    $index['symbols'][$edge['target']]['name'], $edge['kind'], $property['nullable'], $property['nullsafe'],
                ];
            } elseif ($edge['reason'] === 'unknown_or_dynamic_receiver') {
                $pendingProperties[] = $edge['evidence'];
            }
        }
        if ($caller === 'Fixture\Properties\Owner' && $edge['target'] !== null
            && $index['symbols'][$edge['target']]['name'] === 'Fixture\Properties\TypeOnly') {
            catalogueAssert($edge['kind'] === 'type_reference', 'A property type must only create a type reference.');
            $typeOnlyReference = true;
        }
        if (str_starts_with($edge['path'], 'app/runtime/') && isset($edge['receiver_property'])
            && $edge['kind'] === 'executable_call') {
            $runtimeProperties[] = $caller . ' -> ' . $index['symbols'][$edge['target']]['name'];
        }
        if (in_array($caller, ['Fixture\Properties\AmbiguousOwner::calls', 'Fixture\Properties\ExtensibleOwner::calls'], true)) {
            catalogueAssert($edge['status'] === 'unresolved', 'Ambiguous or extensible dispatch must stay unresolved.');
        }
        catalogueAssert($caller !== 'Fixture\Factories\Base::privateScope' || !isset($edge['receiver_return']),
            'A private lexical method must not be bypassed in favor of a public override.');
    }
    catalogueAssert($kernelEdge, 'The actual cms_run call must reach Kernel::run through the factory return.');
    catalogueAssert($receiverEdges === [
        ['Fixture\Factories\Receiver::direct', 'executable_call', false, false],
        ['Fixture\Factories\Base::inherited', 'executable_call', false, false],
        ['Fixture\Factories\Receiver::overridden', 'executable_call', false, false],
        ['Fixture\Factories\Receiver::direct', 'executable_call', true, true],
        ['Fixture\Factories\Receiver::direct', 'executable_call', true, false],
        ['Fixture\Factories\Receiver::direct', 'executable_call', true, true],
        ['Fixture\Factories\Receiver::callableOnly', 'callable_reference', false, false],
    ], 'Factory evidence, alias resolution, nullability or callable classification differs.');
    catalogueAssert($pendingReceivers === [
        '\Fixture\Factories\duplicateFactory()->direct()',
        '\Fixture\Factories\openReceiver()->overridden()',
        '\Fixture\Factories\unionReceiver()->direct()',
        '\Fixture\Factories\intersectionReceiver()->direct()',
        '\Fixture\Factories\documentedReceiver()->direct()',
        'shadowedReceiver()->direct()', 'make()->absent()', 'make()->hidden()', 'make()->$method()',
        '$factory()->direct()', 'make(...)->direct()',
    ], 'Unproved factory receivers must retain their unresolved evidence.');
    catalogueAssert($propertyEdges === [
        ['declared', 'Fixture\Properties\Owner', 'Fixture\Properties\PropertyTarget::fromDeclaration', 'executable_call', false, false],
        ['promoted', 'Fixture\Properties\Owner', 'Fixture\Properties\PropertyTarget::fromPromotion', 'executable_call', false, false],
        ['inherited', 'Fixture\Properties\OwnerBase', 'Fixture\Properties\PropertyTarget::fromInheritance', 'executable_call', false, false],
        ['optional', 'Fixture\Properties\Owner', 'Fixture\Factories\Receiver::direct', 'executable_call', true, true],
        ['optional', 'Fixture\Properties\Owner', 'Fixture\Factories\Receiver::direct', 'executable_call', true, false],
        ['optional', 'Fixture\Properties\Owner', 'Fixture\Factories\Receiver::callableOnly', 'callable_reference', true, false],
    ], 'Property declaration, dispatch, nullability or callable evidence differs.');
    catalogueAssert($pendingProperties === [
        '$this->openTarget->overridden()', '$this->unionTarget->direct()', '$this->intersectionTarget->direct()',
        '$this->$name->direct()', '$this->missing->direct()', '$this->optional->absent()', '$this->documented->direct()',
        '$this->hidden->fromInheritance()',
    ], 'Unproved property receivers must retain their unresolved evidence.');
    catalogueAssert($typeOnlyReference, 'Missing property type reference.');
    catalogueAssert($runtimeProperties === [
        'Gallery\Core\Kernel::resolve -> Gallery\Core\Router::resolve',
        'Gallery\Core\Kernel::prepare -> Gallery\Core\ModuleLoader::load',
        'Gallery\Core\Kernel::load -> Gallery\Core\ModuleLoader::load',
        'Gallery\Core\Kernel::loadedModules -> Gallery\Core\ModuleLoader::loadedModules',
        'Gallery\Core\Router::resolve -> Gallery\Core\RouteRegistry::resolve',
    ], 'Runtime property calls must supply executable edges at their original sites.');
    foreach ($index['symbols'] as $record) {
        if (str_starts_with($record['name'], 'Fixture\Properties\TypeOnly')) {
            catalogueAssert($record['reachability'] !== 'production', 'Type-only declarations must stay unreachable.');
        }
        if (str_starts_with($record['name'], 'Fixture\Properties\PropertyTarget::')) {
            catalogueAssert($record['reachability'] === 'production', 'Proved property calls must supply production reachability.');
        }
        if ($record['name'] === 'Fixture\Factories\Receiver::callableOnly') {
            catalogueAssert($record['reachability'] !== 'production', 'A callable reference is not executable.');
        }
    }
    $canonical = hash_file('sha256', $path);
    catalogueAssert(query($fixture, 'generate', '', [])[0] === 0 && hash_file('sha256', $path) === $canonical, 'Repeated generation differs.');
    $other = $fixture . '/other';
    git($fixture, ['clone', '-q', '--local', '.', $other]);
    mkdir($other . '/' . CACHE, 0777, true);
    symlink($parser, $other . '/' . CACHE . '/' . PARSER);
    catalogueAssert(query($other, 'generate', '', [])[0] === 0
        && hash_file('sha256', $other . '/' . CACHE . '/index.json') === $canonical, 'Checkout path affects deterministic bytes.');

    $symbol = 'Fixture\\Download\\route';
    [$code, $exact] = query($other, 'symbol', $symbol, []);
    catalogueAssert($code === 0 && $exact['rows'][0]['parameters'][2]['default'] === '1'
        && $exact['rows'][0]['documented_exceptions'] === ['\\RuntimeException'], 'Signature or PHPDoc missing.');
    catalogueAssert(query($other, 'symbol', 'duplicate', [])[0] === 3, 'Cross-namespace ambiguity was merged.');
    catalogueAssert(query($other, 'symbol', 'Fixture\\Shared\\conflict', [])[0] === 3, 'Conditional conflicts were merged.');
    [$code, $search] = query($other, 'search', '', ['kind' => 'enum', 'namespace' => 'Shared']);
    catalogueAssert($code === 0 && count($search['rows']) === 1, 'Filtered enum search failed.');
    [$code, $callees] = query($other, 'callees', $symbol, []);
    $reasons = array_column(array_column($callees['rows'], 'edge'), 'reason');
    catalogueAssert($code === 0 && in_array('variable_function', $reasons, true),
        'Dynamic function evidence was dropped.');
    catalogueAssert(in_array('outside_catalogue', $reasons, true) && in_array('ambiguous_declaration', $reasons, true),
        'Unbound argument sites must retain external and ambiguous call evidence.');
    $targets = array_filter(array_column($callees['rows'], 'id'));
    foreach (['Base::stream', 'Base::__construct', 'Writer::emit', 'Shared\\emitFile'] as $target) {
        catalogueAssert(str_contains(implode(' ', $targets), $target), 'Missing resolved target ' . $target);
    }
    catalogueAssert(query($other, 'callees', $symbol, ['limit' => '1'])[1]['truncated'], 'Expected limit truncation.');
    catalogueAssert(query($other, 'paths', 'Fixture\\Shared\\emitFile', ['context' => 'production'])[1]['rows'] !== [], 'No production root path.');
    catalogueAssert(query($other, 'impact-file', 'app/fixture.php', [])[0] === 0, 'File impact failed.');
    foreach (['liveClosure', 'liveLiteral', 'localTarget', 'fixture_executor', 'fixture_analyzer', 'renewFixture'] as $name) {
        $result = query($other, 'symbol', $name, [])[1];
        catalogueAssert($result['rows'][0]['reachability'] === 'production', 'Missing production callback/root ' . $name);
    }
    foreach (['unboundArgument', 'unusedClosure', 'ambiguousOne', 'ambiguousTwo', 'unrelated_executor', 'dynamic_analyzer'] as $name) {
        $result = query($other, 'symbol', $name, [])[1];
        catalogueAssert($result['rows'][0]['reachability'] === 'no_production_path' && $result['rows'][0]['uncertain'],
            'Unexpected production reachability for ' . $name);
    }
    foreach ([
        'maintenance_center_analysis_step_unlocked' => ['fixture_analyzer'],
        'maintenance_center_execution_step_unlocked' => ['fixture_executor'],
        'unreviewed_analysis_projection' => [],
    ] as $dispatcher => $expected) {
        [$code, $registryCallees] = query($other, 'callees', $dispatcher, []);
        $edges = array_column($registryCallees['rows'], 'edge');
        $registrations = array_filter($edges, static fn (array $edge): bool => $edge['kind'] === 'callable_registration');
        $targets = array_map(static fn (array $edge): string => substr(strrchr($edge['names'][0], '\\'), 1), $registrations);
        catalogueAssert($code === 0 && array_values($targets) === $expected
            && in_array('variable_function', array_column($edges, 'reason'), true),
            'Unexpected registry alternatives or missing dynamic evidence for ' . $dispatcher);
    }
    $unknown = query($other, 'symbol', 'route', [])[1]['uncertainty'];
    catalogueAssert($unknown['local_unresolved_count'] > 0 && $unknown['production_unresolved_executable'] > 0,
        'Expected both local and global dynamic uncertainty evidence.');
    $alternatives = array_filter($unknown['local_unresolved'], static fn (array $edge): bool =>
        count($edge['visible_callable_assignments'] ?? []) === 2);
    catalogueAssert(count($alternatives) === 1, 'Conditional assignment alternatives lost their unresolved evidence.');
    $scope = ['source-context' => 'production', 'kind' => 'function'];
    $testOnly = query($other, 'review', '', $scope + ['runtime-context' => 'test-only', 'limit' => '1'])[1];
    catalogueAssert($testOnly['total'] === 1 && str_ends_with($testOnly['rows'][0]['name'], 'testOnlyFunction'),
        'Callback arguments from tests leaked into the production invocation, or filters applied after truncation.');
    $isolated = query($other, 'review', 'isolatedProduction', $scope + ['incoming' => 'none'])[1];
    catalogueAssert($isolated['total'] === 1 && $isolated['rows'][0]['incoming_executable'] === 0, 'Isolation filter failed.');
    $grouped = query($other, 'review', '', $scope + ['group-by' => 'file', 'limit' => '1'])[1];
    catalogueAssert($grouped['total'] > $grouped['rows'][0]['count'] && $grouped['truncated'], 'File aggregation was limited early.');
    $review = query($other, 'review', '', $scope + ['limit' => '1'])[1];
    $componentPage = query($other, 'review', '', $scope + ['group-by' => 'component', 'limit' => '1'])[1];
    catalogueAssert($componentPage['total'] === $review['total'] && $componentPage['group_count'] > 1
        && count($componentPage['rows']) === 1 && $componentPage['truncated'], 'Component grouping changed review membership or page bounds.');
    $ownedScope = $scope + ['group-by' => 'component'];
    $ownedPlain = query($other, 'review', 'ownedUnresolvedFixture', $ownedScope)[1]['rows'][0];
    $ownedDetailed = query($other, 'review', 'ownedUnresolvedFixture', $ownedScope + ['unresolved-details' => 'yes'])[1]['rows'][0];
    $ownedDetails = $ownedDetailed['owned_unresolved_details'];
    unset($ownedDetailed['owned_unresolved_details']);
    catalogueAssert($ownedPlain === $ownedDetailed
        && $ownedPlain['owned_unresolved'] === array_sum(array_column($ownedDetails['reasons'], 'count'))
        && $ownedDetails['executable'] === 4
        && $ownedDetails['reasons'] === [
            ['reason' => 'unqualified_phpdoc_name', 'count' => 1],
            ['reason' => 'variable_function', 'count' => 4],
        ]
        && array_column($ownedDetails['examples'], 'kind') === array_fill(0, 3, 'executable_call'),
        'Owned unresolved details must preserve membership, count every reason, and prioritize bounded executable examples.');
    $zip = query($other, 'review', 'zip', $scope + ['group-by' => 'component', 'contracts' => 'yes', 'member-limit' => '2'])[1];
    catalogueAssert($zip['total'] === 2 && $zip['group_count'] === 1 && $zip['rows'][0]['size'] === 2
        && $zip['rows'][0]['cycles'] === 1 && $zip['rows'][0]['incoming_executable'] === 0
        && $zip['rows'][0]['contract_files'] === ['tests/source-assertions.md', 'zz-symbol.md']
        && $zip['rows'][0]['contract_matches'] === [
            ['path' => 'zz-symbol.md', 'kind' => 'symbol'],
            ['path' => 'tests/source-assertions.md', 'kind' => 'source_path'],
        ] && $zip['rows'][0]['contract_symbol_file_count'] === 1,
        'Projected cycle or prioritized tracked symbol/source-file contract hints are missing.');
    $located = query($other, 'review', 'zip', $scope + [
        'group-by' => 'component', 'contracts' => 'yes', 'contract-lines' => 'yes', 'member-limit' => '2',
    ])[1];
    catalogueAssert($located['rows'][0]['contract_matches'] === [
        ['path' => 'zz-symbol.md', 'kind' => 'symbol', 'lines' => [1, 3, 4]],
        ['path' => 'tests/source-assertions.md', 'kind' => 'source_path', 'lines' => [1]],
    ], 'Contract line locations must follow hint kind, literal matching and the per-file limit.');
    $single = query($other, 'review', 'zipFront', $scope + ['group-by' => 'component', 'contracts' => 'yes'])[1]['rows'][0];
    catalogueAssert($single['size'] === 1 && $single['cycles'] === 0 && $single['incoming_executable'] === 1
        && $single['contract_files'] === ['tests/source-assertions.md'], 'Filtered-out call edge or exact contract boundary was lost.');
    $limitedHints = query($other, 'review', 'zipWriter', $scope + ['group-by' => 'component', 'contracts' => 'yes', 'member-limit' => '1'])[1]['rows'][0];
    catalogueAssert($limitedHints['contract_files'] === ['tests/source-assertions.md']
        && $limitedHints['contract_matches'] === [['path' => 'zz-symbol.md', 'kind' => 'symbol']]
        && $limitedHints['contract_file_count'] === 2, 'The display bound must prioritize direct symbol hints.');
    $emptyHints = query($other, 'review', 'duplicateFactory', $scope + ['group-by' => 'component', 'contracts' => 'yes'])[1];
    catalogueAssert($emptyHints['rows'] !== [] && $emptyHints['rows'][0]['contract_files'] === [],
        'A Git grep no-match result must be a successful empty contract hint.');
    catalogueAssert(array_sum(array_column($emptyHints['rows'], 'ambiguous_incoming')) === 2,
        'Each ambiguous factory candidate must retain the incoming unresolved site.');
    $componentScope = $scope + ['group-by' => 'component', 'contracts' => 'yes', 'member-limit' => '2'];
    $allGroups = query($other, 'review', '', $componentScope)[1];
    $requested = [$emptyHints['rows'][0]['id'], $zip['rows'][0]['id']];
    $expectedGroups = array_values(array_filter($allGroups['rows'], static fn (array $row): bool =>
        in_array($row['id'], $requested, true)));
    $selectedGroups = query($other, 'review', '', $componentScope + ['component-id' => $requested])[1];
    catalogueAssert($selectedGroups['rows'] === $expectedGroups && count($expectedGroups) === 2
        && $selectedGroups['total'] === $allGroups['total'] && $selectedGroups['group_count'] === 2,
        'Exact batch selection must retain complete groups, ordering and contract evidence.');
    $selectedPage = query($other, 'review', '', $componentScope + [
        'component-id' => $requested, 'limit' => '1',
    ])[1];
    catalogueAssert($selectedPage['rows'] === array_slice($expectedGroups, 0, 1)
        && $selectedPage['group_count'] === 2 && $selectedPage['truncated'],
        'Exact component selection must precede row truncation.');
    $unknownRejected = false;
    try {
        query($other, 'review', '', $componentScope + ['component-id' => [$single['id'] . '-missing']]);
    } catch (\InvalidArgumentException $exception) {
        $unknownRejected = str_starts_with($exception->getMessage(), 'Unknown component ID.');
    }
    catalogueAssert($unknownRejected, 'An unknown shortlist ID must fail the query.');
    $cycle = query($other, 'components', 'cycles', $scope + ['limit' => '2', 'member-limit' => '1', 'orphans-only' => 'yes'])[1];
    catalogueAssert($cycle['total'] === 1 && $cycle['rows'][0]['size'] === 2 && count($cycle['rows'][0]['members']) === 1
        && $cycle['rows'][0]['truncated'] && !$cycle['truncated'], 'Cycle and member bounds were conflated.');
    catalogueAssert(query($other, 'html', '', [])[0] === 0, 'Explorer generation failed.');
    $html = (string) file_get_contents($other . '/' . CACHE . '/explorer.html');
    catalogueAssert(!str_contains($html, '</script><script>window.__symbolTest')
        && str_contains($html, '\u003C/script\u003E'), 'Source-derived script terminator escaped incorrectly.');

    file_put_contents($other . '/.gitignore', "/cache/\n/local/\n");
    catalogueAssert(query($other, 'status', '', [])[0] === 4, 'Policy edit did not stale the snapshot.');
    $edited = query($other, 'generate', '', []);
    catalogueAssert($edited[0] === 0 && $edited[1]['revision']['dirty'], 'Dirty generation missing.');
    $otherIndex = $other . '/' . CACHE . '/index.json';
    $prior = hash_file('sha256', $otherIndex);
    file_put_contents($other . '/' . CACHE . '/.catalogue-interrupted', '{"schema_version":');
    catalogueAssert(query($other, 'status', '', [])[0] === 0 && hash_file('sha256', $otherIndex) === $prior,
        'A partial staging file affected the published snapshot.');
    file_put_contents($other . '/app/fixture.php', '<?php function {');
    [$code, $failure] = query($other, 'generate', '', []);
    catalogueAssert($code === 5 && isset($failure['coverage']['errors']['app/fixture.php'])
        && hash_file('sha256', $otherIndex) === $prior, 'Parse failure replaced a valid snapshot.');
    catalogueAssert(query($other, 'status', '', [])[0] === 4, 'Stale content was queryable.');
    echo "Symbol catalogue end-to-end fixtures passed.\n";
} finally {
    catalogueRemoveFixture($fixture);
}
