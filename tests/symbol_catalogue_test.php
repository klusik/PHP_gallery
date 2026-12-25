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
use function Gallery\Tools\SymbolCatalogue\git;
use function Gallery\Tools\SymbolCatalogue\query;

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
            Repository::stream();
            new Repository();
            $writer->emit();
            register_shutdown_function('Fixture\Shared\emitFile');
            $runtime();
            strlen('emitFile');
        }
        function duplicate(): void {}
        function zipFront(): void { zipWriter(); }
        function zipWriter(): void { zipFront(); }
    }
    SOURCE);
    git($fixture, ['init', '-q']);
    git($fixture, ['add', '.']);
    git($fixture, ['-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', 'commit', '-qm', 'Fixture']);
    [$code, $generated] = query($fixture, 'generate', '', []);
    catalogueAssert($code === 0 && $generated['coverage']['root_gaps'] === [], 'Fixture generation or route discovery failed.');
    $path = $fixture . '/' . CACHE . '/index.json';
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
    catalogueAssert($code === 0 && in_array('variable_function', array_column(array_column($callees['rows'], 'edge'), 'reason'), true),
        'Dynamic function evidence was dropped.');
    $targets = array_filter(array_column($callees['rows'], 'id'));
    foreach (['Base::stream', 'Base::__construct', 'Writer::emit', 'Shared\\emitFile'] as $target) {
        catalogueAssert(str_contains(implode(' ', $targets), $target), 'Missing resolved target ' . $target);
    }
    catalogueAssert(query($other, 'callees', $symbol, ['limit' => '1'])[1]['truncated'], 'Expected limit truncation.');
    catalogueAssert(query($other, 'paths', 'Fixture\\Shared\\emitFile', ['context' => 'production'])[1]['rows'] !== [], 'No production root path.');
    catalogueAssert(query($other, 'impact-file', 'app/fixture.php', [])[0] === 0, 'File impact failed.');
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
