<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/gallery_workflow_integration_test.php
 * Module Type: Regression Test
 * Purpose: Exercise authenticated workflows against disposable application data.
 * Responsibilities:
 *   - Verify HTTP outcomes against database and original-file postconditions.
 *   - Exercise direct-photo Smart Gallery tag isolation and Smart music.
 *   - Exercise independent media masters and storage accounting.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 * Real authenticated HTTP journeys with database and original-file postconditions.
 */
declare(strict_types=1);

require_once __DIR__ . '/support/gallery_workflow_http.php';
require_once __DIR__ . '/support/store_zip.php';

use GalleryWorkflow\Http;
use function GalleryWorkflow\check;
use function GalleryWorkflow\countRows;
use function GalleryWorkflow\envelope;
use function GalleryWorkflow\fixtureDatabase;
use function GalleryWorkflow\row;
use function GalleryWorkflow\validateFixture;

/**
 * Bound continuations of the small disposable storage-accounting journey.
 * Type: int. Units: HTTP steps. Scope: this owned workflow fixture only.
 * Consumers: the manual file-statistics job below.
 * Rationale: 32 steps cover the seeded galleries at the production batch size;
 *     failure to complete must fail instead of spinning indefinitely.
 */
const GALLERY_WORKFLOW_STORAGE_MAX_STEPS = 32;

/**
 * Fixture thumbnail width. Type: integer. Units: pixels. Scope: one isolated workflow.
 * Consumers: inspector byte identity checks. Rationale: select a supported width distinct from the ordinary fixture previews.
 */
const GALLERY_WORKFLOW_INSPECTOR_THUMBNAIL_SIZE = 1600;

/**
 * Expected minimum hover width. Type: integer. Units: pixels. Scope: one isolated workflow.
 * Consumers: inspector variant selection assertion. Rationale: match the approved first suitable existing derivative.
 */
const GALLERY_WORKFLOW_INSPECTOR_HOVER_FIXTURE_SIZE = 600;

/** Bound the small disposable consistency journey without hiding stuck cursors.
 * Type: int. Units: HTTP receipts. Scope: this fixture's report/repair phases.
 * Consumers: galleryWorkflowConsistencyRun. Rationale: 128 permits the seeded
 * catalog plus filesystem pages, while a non-advancing worker must fail.
 */
const GALLERY_WORKFLOW_CONSISTENCY_MAX_STEPS = 128;

/**
 * Differentiate the API upload bytes from seeded images in this fixture.
 * Type: int. Units: random bytes. Scope: one disposable upload probe.
 * Consumers: the legacy multipart and inventory journey below.
 * Rationale: 16 bytes make repeated fixture content collisions negligible.
 */
const GALLERY_WORKFLOW_UPLOAD_PROBE_RANDOM_BYTES = 16;

/**
 * Exercise the requested bulk recovery acceptance against real HTTP and storage.
 * Type: int. Units: original photos. Scope: one isolated receipt fixture.
 * Consumers: galleryWorkflowPhotoOperations. Rationale: 30 covers one sustained upload cohort.
 */
const GALLERY_WORKFLOW_PHOTO_OPERATION_COUNT = 30;

/**
 * Lose committed HTTP replies and reconcile the same exact operation.
 *
 * @param PDO $pdo Validated owned workflow database.
 * @param Http $http Cookie-isolated client for the loopback API.
 * @param string $directory Disposable installation fixture root.
 * @param string $sampleBytes Existing JPEG fixture bytes.
 * @return void Verifies physical originals, FIFO receipts, conflict and authorization.
 */
function galleryWorkflowPhotoOperations(PDO $pdo, Http $http, string $directory, string $sampleBytes): void
{
    $folder = 'fixture-photo-receipts-' . bin2hex(random_bytes(GALLERY_WORKFLOW_UPLOAD_PROBE_RANDOM_BYTES));
    $root = $directory . '/galleries/' . $folder;
    $input = $directory . '/' . $folder . '.jpg';
    check(mkdir($root), 'Create the owned photo receipt fixture gallery directory.');
    $galleryId = 0;
    try {
        $pdo->prepare(
            'INSERT INTO galleries (folder_path, folder_path_hash, slug, title, created_at, updated_at)'
            . ' VALUES (?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())',
        )->execute([$folder, hash('sha256', $folder), $folder, 'Photo receipt fixture']);
        $gallery = row($pdo, 'SELECT id FROM galleries WHERE folder_path_hash = ?', [hash('sha256', $folder)]);
        $galleryId = (int) ($gallery['id'] ?? 0);
        check($galleryId > 0, 'Read back the owned photo receipt fixture gallery.');
        $insertKey = $pdo->prepare(
            'INSERT INTO gallery_upload_tokens (gallery_id, token_hash, label, active, created_at)'
            . ' VALUES (?, ?, ?, 1, UTC_TIMESTAMP())',
        );
        $firstKey = 'pgu_' . bin2hex(random_bytes(32));
        $secondKey = 'pgu_' . bin2hex(random_bytes(32));
        $insertKey->execute([$galleryId, hash('sha256', $firstKey), 'Photo operation fixture']);
        $insertKey->execute([$galleryId, hash('sha256', $secondKey), 'Separate scope fixture']);
        $expected = [];
        for ($sequence = 1; $sequence <= GALLERY_WORKFLOW_PHOTO_OPERATION_COUNT; $sequence++) {
            $operation = bin2hex(random_bytes(GALLERY_WORKFLOW_UPLOAD_PROBE_RANDOM_BYTES));
            $filename = 'operation-photo-' . $sequence . '.jpg';
            $original = $sampleBytes . $operation;
            $sha256 = hash('sha256', $original);
            check(file_put_contents($input, $original) === strlen($original), 'Write one exact local original.');
            $scope = ['gallery_id' => $galleryId, 'operation_id' => $operation];
            $intent = $scope + [
                'action' => 'photo_operation_reserve', 'filename' => $filename, 'size' => strlen($original),
                'sha256' => $sha256, 'create_thumbnails' => false,
            ];
            $admission = $http->request('/api/upload', $intent, apiKey: $firstKey, jsonBody: true);
            check($admission['status'] === 200 && ($admission['json']['state'] ?? null) === 'pending',
                'A new upload intent must have a durable pending reservation.');
            $form = [
                'api_key' => $firstKey, 'action' => 'photo_operation_upload', 'gallery_id' => (string) $galleryId,
                'operation_id' => $operation, 'operation_image' => new CURLFile($input, 'image/jpeg', $filename),
                'create_thumbnails' => '0',
            ];
            $upload = $http->request('/api/upload', $form, discardResponseBody: true);
            check($upload['status'] === 200 && ($upload['response_discarded'] ?? false)
                && ($upload['transport_error'] ?? null) === CURLE_WRITE_ERROR,
                'The client must lose the response after the photo operation commits.');

            $query = $scope + ['action' => 'photo_operation_status'];
            $recovered = $http->request('/api/upload', $query, apiKey: $firstKey, jsonBody: true);
            $receipt = $recovered['json']['receipt'] ?? null;
            check($recovered['status'] === 200 && ($recovered['json']['state'] ?? null) === 'confirmed'
                && ($recovered['json']['operation_id'] ?? null) === $operation
                && is_array($receipt) && ($receipt['sha256'] ?? null) === $sha256
                && ($receipt['size'] ?? null) === strlen($original)
                && is_int($receipt['image_id'] ?? null) && !isset($expected[$receipt['image_id']]),
                'Scoped reconciliation must recover the first durable receipt.');
            $expected[$receipt['image_id']] = $sha256;
            if ($sequence === 1) {
                $replay = $http->request('/api/upload', $form);
                check($replay['status'] === 200 && $replay['json'] === $recovered['json'],
                    'Replay must return the original image ID and receipt.');
                $unknown = $http->request('/api/upload', $query, apiKey: $secondKey, jsonBody: true);
                check($unknown['status'] === 200 && ($unknown['json']['state'] ?? null) === 'unknown'
                    && !isset($unknown['json']['receipt']), 'A separate credential must see no receipt.');
                $conflict = $http->request('/api/upload', array_replace($intent, ['sha256' => hash('sha256', $folder)]),
                    apiKey: $firstKey, jsonBody: true);
                check($conflict['status'] === 409, 'Conflicting same-ID admission must be refused.');
                $pdo->prepare('DELETE FROM photo_upload_operations WHERE operation_id = ? AND gallery_id = ?')
                    ->execute([$operation, $galleryId]);
                $removedKey = $http->request('/api/upload', $form);
                check($removedKey['status'] === 409 && !isset($removedKey['json']['receipt']),
                    'Direct replay of a removed historical reservation must refuse before storage.');
            }
        }
        $images = $pdo->prepare('SELECT id, relative_path, checksum_sha256 FROM images WHERE gallery_id = ? ORDER BY sort_order');
        $images->execute([$galleryId]);
        $actualIds = [];
        foreach ($images->fetchAll(PDO::FETCH_ASSOC) as $image) {
            $id = (int) $image['id'];
            $actualIds[] = $id;
            $path = realpath($root . '/' . $image['relative_path']);
            check(is_string($path) && str_starts_with($path, $root . DIRECTORY_SEPARATOR)
                && ($expected[$id] ?? null) === $image['checksum_sha256']
                && hash_file('sha256', $path) === $image['checksum_sha256'],
                'Each receipt must match one exact gallery file and row.');
        }
        check($actualIds === array_keys($expected), 'Photo uploads must retain FIFO without losses or duplicates.');
    } finally {
        if ($galleryId > 0) {
            $pdo->prepare('DELETE FROM photo_upload_operations WHERE gallery_id = ?')->execute([$galleryId]);
            $pdo->prepare('DELETE FROM galleries WHERE id = ? AND folder_path = ?')->execute([$galleryId, $folder]);
        }
        if (is_file($input)) {
            unlink($input);
        }
        foreach (new FilesystemIterator($root) as $child) {
            if ($child->isFile()) {
                unlink($child->getPathname());
            }
        }
        rmdir($root);
    }
}

/**
 * Keep each authenticated fragment fixture smaller than the PDF original.
 * Type: int. Units: bytes. Scope: one fragment in the disposable HTTP journey.
 * Consumers: galleryWorkflowFragmentedPdf.
 * Rationale: A small test payload exercises multiple real multipart requests.
 */
const GALLERY_WORKFLOW_PDF_FRAGMENT_BYTES = 128;

/**
 * Exercise the real browser upload route with an exact original and recover its final response.
 * @param Http $admin Signed-in fixture administrator.
 * @param Http $anonymous Separate cookie-isolated public client.
 * @param string $csrf Administrator form's current CSRF value.
 * @param int $galleryId Writable physical fixture gallery.
 * @param string $directory Disposable directory for each multipart file.
 * @param string $pdf Complete small PDF used only to exercise transport controls.
 * @return string Committed PDF document ID for verification and fixture cleanup.
 */
function galleryWorkflowFragmentedPdf(
    Http $admin,
    Http $anonymous,
    string $csrf,
    int $galleryId,
    string $directory,
    string $pdf,
): string {
    $route = '/index.php?page=admin_upload_browser_batch';
    $id = sprintf('%08x', time()) . bin2hex(random_bytes(28));
    $common = [
        'gallery_id' => (string) $galleryId,
        'kind' => 'pdf',
        'upload_id' => $id,
    ];
    $begin = $common + [
        'large_file_action' => 'begin',
        'name' => 'fragmented.pdf',
        'size' => (string) strlen($pdf),
        'sha256' => hash('sha256', $pdf),
    ];
    check($anonymous->request($route, $begin, true)['status'] === 401, 'Anonymous original initiation is refused.');
    $noCsrf = $admin->request($route, $begin, true);
    check($noCsrf['status'] === 403, 'Original initiation requires current CSRF. Status ' . $noCsrf['status'] . '.');
    $common['csrf_token'] = $csrf;
    $opened = $admin->request($route, $begin + ['csrf_token' => $csrf], true);
    check($opened['status'] === 200 && $opened['json']['next_offset'] === 0, 'Open isolated original transfer.');
    $finalize = $common + ['large_file_action' => 'finalize'];
    check($admin->request($route, $finalize, true)['status'] === 409, 'Incomplete original cannot publish.');
    $path = $directory . '/browser-original-fragment.tmp';
    foreach (str_split($pdf, GALLERY_WORKFLOW_PDF_FRAGMENT_BYTES) as $index => $fragment) {
        $offset = $index * GALLERY_WORKFLOW_PDF_FRAGMENT_BYTES;
        file_put_contents($path, $fragment);
        $form = $common + [
            'large_file_action' => 'fragment',
            'offset' => (string) $offset,
            'fragment_sha256' => hash('sha256', $fragment),
            'fragment' => new CURLFile($path, 'application/octet-stream', 'original.bin'),
        ];
        $accepted = $admin->request($route, $form, true);
        check($accepted['status'] === 200 && $accepted['json']['next_offset'] === $offset + strlen($fragment), 'Acknowledge exact original fragment bytes.');
        if ($index === 0) {
            $replayed = $admin->request($route, $form, true);
            check($replayed['json'] === $accepted['json'], 'An exact fragment replay preserves progress.');
        }
    }
    $finished = $admin->request($route, $finalize, true);
    $documentId = $finished['json']['result']['document_id'] ?? '';
    check($finished['status'] === 200 && $finished['json']['state'] === 'completed'
        && ($finished['json']['result']['mutation']['type'] ?? '') === 'gallery.pdf.upload'
        && is_string($documentId) && $documentId !== '',
        'Finalization acknowledges canonical PDF registration.');
    $recovered = $admin->request($route, $common + ['large_file_action' => 'status'], true);
    check(($recovered['json']['result']['document_id'] ?? null) === $documentId, 'Status recovers the committed original.');
    return $documentId;
}

/**
 * Exercise actual source ZIP, scoped publication and confirmation HTTP endpoints.
 * @param Http $client Fixture administrator with its retained session.
 * @param array{token:string,sequence:int,processed:int,status:string,
 *     browser:array{image_id:int,variants:int},...} $state Prepared browser task.
 * @param string $csrf Fixture administrator CSRF token.
 * @return array{token:string,sequence:int,processed:int,status:string,...}
 *     Verified next receipt. Supplied fixture variants model browser output;
 *     no PHP generator is used to complete the selected repair.
 */
function galleryWorkflowConsistencyBrowser(Http $client, array $state, string $csrf): array
{
    $ticket = ['csrf_token' => $csrf, 'consistency_token' => $state['token'],
        'consistency_sequence' => (string) $state['sequence']];
    $verify = ['csrf_token' => $csrf, 'action' => 'browser_verify',
        'token' => $state['token'], 'sequence' => (string) $state['sequence']];
    $beforeUpload = $client->request('/index.php?page=admin_gallery_consistency',
        $verify, true);
    check($beforeUpload['status'] === 200
        && $beforeUpload['json']['status'] === 'browser'
        && $beforeUpload['json']['processed'] === $state['processed'],
        'An absent browser upload must not advance the repair.');
    $source = $client->request('/index.php?page=admin_thumbnail_browser_source_chunk',
        $ticket + ['scope' => 'all', 'image_ids' => ['999999999']], true);
    check($source['status'] === 200 && str_starts_with($source['body'], "PK\x03\x04"),
        'Scoped source request must return an actual ZIP.');
    // The established store-only source ZIP begins with manifest.json. These
    // offsets and widths are fixed ZIP local-header structure, not test policy.
    $nameLength = unpack('v', substr($source['body'], 26, 2))[1];
    $extraLength = unpack('v', substr($source['body'], 28, 2))[1];
    $dataLength = unpack('V', substr($source['body'], 18, 4))[1];
    check(substr($source['body'], 30, $nameLength) === 'manifest.json',
        'Source ZIP must carry its authoritative manifest first.');
    $manifest = json_decode(substr($source['body'], 30 + $nameLength + $extraLength,
        $dataLength), true, 512, JSON_THROW_ON_ERROR);
    check(count($manifest['items']) === 1
        && (int) $manifest['items'][0]['image_id'] === $state['browser']['image_id'],
        'A browser ticket must override forged broad or unrelated image selection.');
    $required = $manifest['items'][0]['target_variants'];
    check(count($required) === $state['browser']['variants'] && $required !== [],
        'Source manifest must expose the exact prepared variant scope.');
    $imageId = $state['browser']['image_id'];
    $entries = [];
    $variants = [];
    foreach ($GLOBALS['consistency_browser_variants'][$imageId] ?? [] as $key => $bytes) {
        [$size, $format] = explode(':', $key);
        $path = 'thumbs/image-' . $imageId . '/' . $size . '.' . $format;
        $variants[] = ['size' => (int) $size, 'format' => $format, 'path' => $path];
        // Even invalid extra bytes must never replace unrelated valid files.
        $entries[] = ['name' => $path, 'data' => in_array($key, $required, true)
            ? $bytes : 'UNREQUESTED VARIANT MUST NOT BE PUBLISHED'];
    }
    check($variants !== [], 'Browser fixture needs saved generated variant bytes.');
    array_unshift($entries, ['name' => 'manifest.json', 'data' => json_encode([
        'items' => [['image_id' => $imageId, 'variants' => $variants]],
    ], JSON_THROW_ON_ERROR)]);
    $zipPath = tempnam(sys_get_temp_dir(), 'gallery-consistency-browser-');
    check(is_string($zipPath), 'Cannot allocate a disposable browser upload ZIP.');
    try {
        file_put_contents($zipPath, gallery_workflow_store_zip($entries));
        $upload = $ticket + ['upload_session_id' => 'consistency-' . $state['sequence'],
            'batch_index' => '0', 'total_batches' => '1',
            'zip_batch' => new CURLFile($zipPath, 'application/zip', 'prepared.zip')];
        $published = $client->request('/index.php?page=admin_thumbnail_browser_upload_batch',
            $upload, true);
        check($published['status'] === 200 && $published['json']['ok'] === true
            && $published['json']['created'] === count($required),
            'Only requested browser-prepared variants may be published.');
        $duplicate = $client->request('/index.php?page=admin_thumbnail_browser_upload_batch',
            $upload, true);
        check($duplicate['status'] === 200 && !empty($duplicate['json']['cached']),
            'A repeated upload must return its durable idempotent receipt.');
    } finally {
        unlink($zipPath);
    }
    $after = $client->request('/index.php?page=admin_gallery_consistency', $verify, true);
    check($after['status'] === 200
        && $after['json']['processed'] === $state['processed'] + 1
        && $after['json']['sequence'] === $state['sequence'] + 1,
        'The server must confirm actual browser output exactly once.');
    return $after['json'];
}

/**
 * Complete a consistency job through actual authenticated HTTP receipts.
 * @param Http $client Fixture administrator with a retained session.
 * @param array{token:string,status:string,processed:int,total:int,
 *     sequence:int,...} $state Last confirmed job receipt.
 * @param string $csrf Fixture administrator CSRF token.
 * @return array{token:string,status:string,processed:int,total:int,
 *     sequence:int,...} Completed receipt; failure/stale progress fails the test.
 */
function galleryWorkflowConsistencyRun(Http $client, array $state, string $csrf): array
{
    for ($step = 0; $step < GALLERY_WORKFLOW_CONSISTENCY_MAX_STEPS; $step++) {
        if ($state['status'] === 'browser') {
            $state = galleryWorkflowConsistencyBrowser($client, $state, $csrf);
            continue;
        }
        if ($state['status'] !== 'running') {
            if ($state['status'] !== 'complete') {
                $export = $client->request(
                    '/index.php?page=admin_gallery_consistency&format=json',
                )['json'];
                $diagnostics = array_values(array_filter(array_map(
                    static fn(array $result): array => $result['failure'] ?? [],
                    $export['results'] ?? [],
                )));
                throw new RuntimeException('Consistency ' . $state['status']
                    . ': ' . json_encode($diagnostics, JSON_THROW_ON_ERROR));
            }
            return $state;
        }
        $response = $client->request('/index.php?page=admin_gallery_consistency', [
            'csrf_token' => $csrf, 'action' => 'step',
            'token' => $state['token'], 'sequence' => (string) $state['sequence'],
        ], true);
        check($response['status'] === 200 && is_array($response['json'])
            && ($response['json']['ok'] ?? false) === true,
            'Consistency step must return confirmed JSON.');
        $next = $response['json'];
        check($next['sequence'] === $state['sequence'] + 1
            && $next['processed'] >= $state['processed'],
            'Consistency receipts must advance monotonically.');
        $state = $next;
    }
    throw new RuntimeException('Consistency job exceeded its fixture step bound.');
}

/**
 * Produce a small valid one-page PDF with deterministic cross-reference offsets.
 *
 * @return string Original PDF bytes used to verify unmodified HTTP streaming.
 */
function galleryWorkflowOfpFixturePdf(): string
{
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $objects = [
        "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
        "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
        "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] /Contents 4 0 R >>\nendobj\n",
        "4 0 obj\n<< /Length 0 >>\nstream\n\nendstream\nendobj\n",
    ];
    $offsets = [];
    foreach ($objects as $object) {
        $offsets[] = strlen($pdf);
        $pdf .= $object;
    }
    $xrefOffset = strlen($pdf);
    $pdf .= "xref\n0 5\n0000000000 65535 f \n";
    foreach ($offsets as $offset) {
        $pdf .= sprintf("%010d 00000 n \n", $offset);
    }
    return (
        $pdf
            . "trailer\n<< /Root 1 0 R /Size 5 >>\nstartxref\n"
            . $xrefOffset
            . "\n%%EOF\n"
    );
}

/**
 * Read the real rendered OFP URLs from a gallery page in the same HTTP session.
 *
 * @param Http $visitor The cookie-isolated anonymous HTTP client.
 * @param string $folderPath Physical gallery path in the migrated database.
 * @param int $galleryId Expected PDF-owning gallery ID.
 * @return array{inline:string,download:string} Root-relative public document links.
 */
function galleryWorkflowOfpLinks(
    Http $visitor,
    string $folderPath,
    int $galleryId,
): array {
    $page = $visitor->request(
        '/index.php?page=gallery&gallery_path=' . rawurlencode($folderPath),
    );
    check(
        $page['status'] === 200,
        'A visitor cannot open the source gallery by its direct URL.',
    );
    $document = new DOMDocument();
    check(
        @$document->loadHTML($page['body']),
        'Real gallery HTML cannot be parsed.',
    );
    $xpath = new DOMXPath($document);
    $inline = $xpath->query('//a[@data-simbrief-ofp-open]')->item(0);
    $download = $xpath->query('//a[@download="simbrief-ofp.pdf"]')->item(0);
    check(
        $inline instanceof DOMElement && $download instanceof DOMElement,
        'Source gallery rendered without both OFP actions.',
    );
    $expected = '/index.php?page=gallery_ofp_pdf&id=' . $galleryId;
    check(
        $inline->getAttribute('href') === $expected
            && $download->getAttribute('href') === $expected . '&download=1',
        'The rendered OFP anchors do not identify the owner gallery or correct same-origin routes.',
    );
    return [
        'inline' => $inline->getAttribute('href'),
        'download' => $download->getAttribute('href'),
    ];
}

/**
 * Verify that a real runtime response streams the exact original PDF bytes.
 *
 * @param Http $visitor Cookie-isolated visitor context shared with the gallery view.
 * @param string $route Route rendered in the source gallery or its legacy alias.
 * @param string $expectedPdf Original persisted PDF file bytes.
 * @param bool $download Whether the response must use attachment disposition.
 * @return void Throws if the visitor cannot retrieve the original PDF.
 */
function galleryWorkflowOfpAssertPdf(
    Http $visitor,
    string $route,
    string $expectedPdf,
    bool $download = false,
): void {
    $response = $visitor->request($route);
    check(
        $response['status'] === 200
            && str_starts_with(
                (string) ($response['headers']['content-type'] ?? ''),
                'application/pdf',
            )
            && str_starts_with(
                (string) ($response['headers']['content-disposition'] ?? ''),
                $download ? 'attachment;' : 'inline;',
            )
            && hash_equals($expectedPdf, $response['body']),
        'Real runtime OFP HTTP response is missing, not a PDF, or differs from the original file.',
    );
}

if (!getenv('GALLERY_WORKFLOW_FIXTURE')) {
    $required = getenv('GALLERY_WORKFLOW_REQUIRED') === '1';
    echo
        ($required ? 'BLOCKED' : 'SKIP')
            . " gallery workflow real database and HTTP require disposable runner\n";
    exit($required ? 1 : 0);
}
$stage = 'fixture validation';
try {
    $token = (string) getenv('GALLERY_WORKFLOW_TOKEN');
    $directory = validateFixture(
        (string) getenv('GALLERY_WORKFLOW_FIXTURE'),
        $token,
    );
    $pdo = fixtureDatabase($directory, $token);
    $seed = json_decode(
        (string) file_get_contents($directory . '/seed.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    $origin = json_decode(
        (string) file_get_contents($directory . '/endpoint.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    )['url'];
    $admin = new Http($origin);
    $anonymous = new Http($origin);
    $stage = 'app linking discovery and legacy upload';
    $discoveryPath = '/index.php?page=app_linking_discovery';
    $expectedDiscovery = [
        'contract_version' => 1,
        'app_linking' => ['available' => false],
    ];
    $discovery = $anonymous->request($discoveryPath);
    check($discovery['status'] === 200
        && $discovery['json'] === $expectedDiscovery,
        'Anonymous discovery must expose only the unavailable v1 contract.');
    foreach ([
        'content-type' => 'application/json; charset=utf-8',
        'cache-control' => 'no-store',
        'x-content-type-options' => 'nosniff',
    ] as $name => $value) {
        check(strtolower($discovery['headers'][$name] ?? '') === $value,
            'Discovery response header mismatch: ' . $name);
    }
    $head = $anonymous->request($discoveryPath, null, false, 'HEAD');
    check($head['status'] === 200 && $head['body'] === '',
        'Discovery HEAD must have the GET status and an empty body.');
    foreach (['content-type', 'cache-control', 'x-content-type-options'] as $name) {
        check(($head['headers'][$name] ?? null) === $discovery['headers'][$name],
            'Discovery HEAD must retain GET response headers: ' . $name);
    }
    $post = $anonymous->request($discoveryPath, ['unused' => 'value']);
    check($post['status'] === 405
        && ($post['headers']['allow'] ?? '') === 'GET, HEAD',
        'Discovery must refuse POST with its allowed methods.');
    $mounted = $anonymous->request(
        '/discovery-mount/index.php?page=app_linking_discovery',
    );
    check($mounted['status'] === 200 && $mounted['json'] === $expectedDiscovery,
        'Discovery query route must work under an installation mount.');

    $legacyKey = 'pgu_' . bin2hex(random_bytes(32));
    galleryWorkflowPhotoOperations(
        $pdo, $anonymous, $directory, (string) file_get_contents($directory . '/galleries/seed/sample-1.jpg'),
    );
    $insert = $pdo->prepare('INSERT INTO gallery_upload_tokens '
        . '(gallery_id, token_hash, label, active, created_at) '
        . 'VALUES (?, ?, ?, 1, NOW())');
    $insert->execute([(int) $seed['root_id'], hash('sha256', $legacyKey),
        'discovery regression']);
    // A fixture-owned unresolved create must not affect the independent pgu API.
    $reservationKeyHash = hash('sha256', random_bytes(GALLERY_WORKFLOW_UPLOAD_PROBE_RANDOM_BYTES));
    $reservationFolder = 'fixture-pgu-reservation-' . $reservationKeyHash;
    $reservationPathHash = hash('sha256', $reservationFolder);
    $reservationInserted = false;
    try {
        $reservationInsert = $pdo->prepare(
            'INSERT INTO linked_gallery_create_reservations '
            . '(actor_id, key_hash, path_hash, active_path_hash, folder_path, payload_hash, state) '
            . "VALUES (1, ?, ?, ?, ?, ?, 'pending')",
        );
        $reservationInsert->execute([
            $reservationKeyHash, $reservationPathHash, $reservationPathHash,
            $reservationFolder, hash('sha256', 'fixture-pgu-payload'),
        ]);
        $reservationInserted = true;
        $invalidUpload = $anonymous->request(
            '/api/upload',
            ['api_key' => 'pgu_invalid', 'action' => 'inventory'],
        );
        check($invalidUpload['status'] === 401,
            'Legacy upload must reject an invalid gallery API key.');
        $validUpload = $anonymous->request(
            '/api/upload',
            ['api_key' => $legacyKey, 'action' => 'inventory'],
        );
        check($validUpload['status'] === 200
            && ($validUpload['json']['ok'] ?? false) === true
            && (int) ($validUpload['json']['gallery_id'] ?? 0)
                === (int) $seed['root_id'],
            'Legacy POST upload API must retain gallery-scoped key authorization.');

        // Keep this image distinct from the seeded image even when both use the
        // same small, decodable fixture. JPEG permits bytes after its end marker.
        $samplePath = $directory . '/galleries/seed/sample-1.jpg';
        $sampleBytes = file_get_contents($samplePath);
        check(is_string($sampleBytes), 'Cannot read the legacy upload fixture.');
        $probeBytes = $sampleBytes . 'legacy-api-'
            . bin2hex(random_bytes(GALLERY_WORKFLOW_UPLOAD_PROBE_RANDOM_BYTES));
        $probePath = $directory . '/legacy-api-upload-probe.jpg';
        check(file_put_contents($probePath, $probeBytes) === strlen($probeBytes),
            'Cannot prepare the owned multipart upload source.');
        $probeHash = hash('sha256', $probeBytes);
        $probeImageId = 0;
        $storedProbePath = null;
        $lostReplyHash = null;
        $lostReplySourcePath = $directory . '/legacy-api-lost-reply.jpg';
        try {
            $beforeProbe = countRows($pdo, 'images');
            // Adding one makes this positive target differ from the key's scope.
            $wrongGallery = $anonymous->request('/api/upload', [
                'api_key' => $legacyKey,
                'gallery_id' => (string) ((int) $seed['root_id'] + 1),
                'image' => new CURLFile($probePath, 'image/jpeg', 'legacy-api-probe.jpg'),
                'create_thumbnails' => '0',
            ]);
            check($wrongGallery['status'] === 403
                && ($wrongGallery['json']['ok'] ?? null) === false,
                'A legacy key must refuse a different submitted gallery.');
            check(countRows($pdo, 'images') === $beforeProbe,
                'A rejected cross-gallery upload changed persisted images.');

            $uploaded = $anonymous->request('/api/upload', [
                'api_key' => $legacyKey,
                'gallery_id' => (string) $seed['root_id'],
                'image' => new CURLFile($probePath, 'image/jpeg', 'legacy-api-probe.jpg'),
                'create_thumbnails' => '0',
            ]);
            $payload = $uploaded['json'];
            check($uploaded['status'] === 200 && is_array($payload)
                && ($payload['ok'] ?? null) === true
                && (int) ($payload['gallery_id'] ?? 0) === (int) $seed['root_id']
                && ($payload['uploaded'] ?? null) === 1
                && is_array($payload['image_ids'] ?? null)
                && count($payload['image_ids']) === 1,
                'Legacy multipart upload must return its gallery and stored image.');
            check(isset($payload['gallery_title'], $payload['gallery_url'],
                $payload['edit_url'], $payload['filenames'], $payload['renamed'],
                $payload['rename_warnings'], $payload['rename_failures'],
                $payload['thumbnail_errors'], $payload['post_upload_errors'])
                && is_int($payload['scanned'] ?? null)
                && is_array($payload['filenames'])
                && count($payload['filenames']) === 1
                && ($payload['post_upload_errors'] ?? null) === []
                && ($payload['thumbnails'] ?? null) === 0
                && ($payload['thumbnail_failed'] ?? null) === 0
                && ($payload['client_thumbnails'] ?? null) === [
                    'installed' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => [],
                ]
                && ($payload['sim_camera_metadata'] ?? null) === [
                    'attached' => 0, 'skipped' => 0, 'error' => '',
                ],
                'Legacy multipart response must retain its result envelope.');
            $uploadedId = (int) $payload['image_ids'][0];
            $stored = row($pdo, 'SELECT * FROM images WHERE id = ? AND gallery_id = ?',
                [$uploadedId, (int) $seed['root_id']]);
            $rootGallery = row($pdo, 'SELECT * FROM galleries WHERE id = ?',
                [(int) $seed['root_id']]);
            $rootPath = realpath($directory . '/galleries/' . $rootGallery['folder_path']);
            $actualPath = is_string($rootPath)
                ? realpath($rootPath . '/' . $stored['relative_path']) : false;
            check(is_string($rootPath) && is_string($actualPath)
                && str_starts_with($actualPath, $rootPath . DIRECTORY_SEPARATOR)
                && hash_equals($probeHash, (string) hash_file('sha256', $actualPath))
                && hash_equals($probeHash, (string) ($stored['checksum_sha256'] ?? '')),
                'Stored upload bytes and indexed checksum must match the source.');
            check(countRows($pdo, 'images') === $beforeProbe + 1,
                'One legacy multipart upload must create exactly one image row.');
            $probeImageId = $uploadedId;
            $storedProbePath = $actualPath;

            $inventory = $anonymous->request(
                '/api/upload',
                [
                    'action' => 'inventory',
                    'files' => [[
                        'client_id' => 'legacy-probe',
                        'filename' => 'legacy-api-probe.jpg',
                        'size' => strlen($probeBytes),
                        'sha256' => $probeHash,
                    ]],
                ],
                apiKey: $legacyKey,
                jsonBody: true,
            );
            $inventoryPayload = $inventory['json'];
            check($inventory['status'] === 200 && is_array($inventoryPayload)
                && ($inventoryPayload['ok'] ?? null) === true
                && ($inventoryPayload['action'] ?? null) === 'inventory'
                && (int) ($inventoryPayload['gallery_id'] ?? 0) === (int) $seed['root_id']
                && ($inventoryPayload['checked'] ?? null) === 1
                && ($inventoryPayload['matched'] ?? null) === 1
                && ($inventoryPayload['deep_check_applied'] ?? null) === false
                && ($inventoryPayload['gallery_title'] ?? null) === $rootGallery['title']
                && ($inventoryPayload['gallery_folder'] ?? null) === $rootGallery['folder_path']
                && is_string($inventoryPayload['fingerprint'] ?? null)
                && is_string($inventoryPayload['server_time'] ?? null)
                && ($inventoryPayload['capabilities']['flight_reports_v1'] ?? null) === true,
                'Legacy JSON inventory must retain its scoped response contract.');
            $matched = $inventoryPayload['existing'][0] ?? null;
            check(is_array($matched)
                && ($matched['client_id'] ?? null) === 'legacy-probe'
                && ($matched['sha256'] ?? null) === $probeHash
                && (int) ($matched['remote_image_id'] ?? 0) === $probeImageId
                && ($matched['remote_relative_path'] ?? null) === $stored['relative_path']
                && ($matched['matched_by'] ?? null) === 'checksum_sha256',
                'Legacy inventory must find the actual indexed uploaded image.');

            // This distinct real upload deliberately aborts the client read
            // after a successful status line. Do not retry the mutating request.
            $lostReplyBytes = $sampleBytes . 'lost-reply-'
                . bin2hex(random_bytes(GALLERY_WORKFLOW_UPLOAD_PROBE_RANDOM_BYTES));
            check(file_put_contents($lostReplySourcePath, $lostReplyBytes)
                === strlen($lostReplyBytes),
                'Cannot prepare the owned lost-reply upload source.');
            $lostReplyHash = hash('sha256', $lostReplyBytes);
            $beforeLostReply = countRows($pdo, 'images');
            $lostReplyClient = new Http($origin);
            $lostReply = $lostReplyClient->request(
                '/api/upload',
                [
                    'api_key' => $legacyKey,
                    'gallery_id' => (string) $seed['root_id'],
                    'image' => new CURLFile(
                        $lostReplySourcePath,
                        'image/jpeg',
                        'legacy-api-lost-reply.jpg',
                    ),
                    'create_thumbnails' => '0',
                ],
                discardResponseBody: true,
            );
            unset($lostReplyClient);
            check($lostReply['response_discarded'] === true
                && $lostReply['transport_error'] === CURLE_WRITE_ERROR
                && $lostReply['status'] === 200
                && $lostReply['body'] === '' && $lostReply['json'] === null,
                'The committed upload response must be lost at the client read boundary.');

            $lostRows = $pdo->prepare(
                'SELECT * FROM images WHERE gallery_id = ? AND checksum_sha256 = ?',
            );
            $lostRows->execute([(int) $seed['root_id'], $lostReplyHash]);
            $lostMatches = $lostRows->fetchAll(PDO::FETCH_ASSOC);
            check(count($lostMatches) === 1,
                'Lost reply must leave exactly one checksum-matched database row.');
            $lostStored = $lostMatches[0];
            $lostRootPath = realpath($directory . '/galleries/'
                . $rootGallery['folder_path']);
            $lostStoredPath = is_string($lostRootPath)
                ? realpath($lostRootPath . '/' . $lostStored['relative_path']) : false;
            check(is_string($lostRootPath) && is_string($lostStoredPath)
                && str_starts_with(
                    $lostStoredPath,
                    $lostRootPath . DIRECTORY_SEPARATOR,
                )
                && hash_equals($lostReplyHash,
                    (string) hash_file('sha256', $lostStoredPath))
                && hash_equals($lostReplyHash,
                    (string) ($lostStored['checksum_sha256'] ?? '')),
                'Lost-reply database and physical original must retain exact bytes.');
            check(countRows($pdo, 'images') === $beforeLostReply + 1,
                'Lost reply must commit one image without replay.');

            $lostInventory = $anonymous->request(
                '/api/upload',
                [
                    'action' => 'inventory',
                    'files' => [[
                        'client_id' => 'legacy-lost-reply',
                        'filename' => 'legacy-api-lost-reply.jpg',
                        'size' => strlen($lostReplyBytes),
                        'sha256' => $lostReplyHash,
                    ]],
                ],
                apiKey: $legacyKey,
                jsonBody: true,
            );
            $lostInventoryPayload = $lostInventory['json'];
            $lostExisting = is_array($lostInventoryPayload)
                && is_array($lostInventoryPayload['existing'] ?? null)
                ? $lostInventoryPayload['existing'] : [];
            $lostInventoryMatch = $lostExisting[0] ?? null;
            check($lostInventory['status'] === 200
                && is_array($lostInventoryPayload)
                && ($lostInventoryPayload['checked'] ?? null) === 1
                && ($lostInventoryPayload['matched'] ?? null) === 1
                && count($lostExisting) === 1
                && is_array($lostInventoryMatch)
                && ($lostInventoryMatch['client_id'] ?? null)
                    === 'legacy-lost-reply'
                && ($lostInventoryMatch['sha256'] ?? null) === $lostReplyHash
                && ($lostInventoryMatch['matched_by'] ?? null)
                    === 'checksum_sha256'
                && ($lostInventoryMatch['remote_relative_path'] ?? null)
                    === $lostStored['relative_path']
                && (int) ($lostInventoryMatch['remote_image_id'] ?? 0)
                    === (int) $lostStored['id']
                && countRows($pdo, 'images') === $beforeLostReply + 1,
                'Passive inventory must find one committed original without replay.');
            echo "PASS legacy upload lost reply recovered by passive inventory\n";
        } finally {
            if (is_string($storedProbePath)) {
                @unlink($storedProbePath);
            }
            if ($probeImageId > 0) {
                $removeProbe = $pdo->prepare(
                    'DELETE FROM images WHERE id = ? AND gallery_id = ?',
                );
                $removeProbe->execute([$probeImageId, (int) $seed['root_id']]);
            }
            @unlink($probePath);
            if (is_string($lostReplyHash)) {
                $lostRows = $pdo->prepare(
                    'SELECT id, relative_path FROM images '
                    . 'WHERE gallery_id = ? AND checksum_sha256 = ?',
                );
                $lostRows->execute([(int) $seed['root_id'], $lostReplyHash]);
                foreach ($lostRows->fetchAll(PDO::FETCH_ASSOC) as $lostRow) {
                    $galleryRow = row($pdo, 'SELECT * FROM galleries WHERE id = ?',
                        [(int) $seed['root_id']]);
                    $ownedRoot = realpath($directory . '/galleries/'
                        . $galleryRow['folder_path']);
                    $ownedPath = is_string($ownedRoot)
                        ? realpath($ownedRoot . '/' . $lostRow['relative_path']) : false;
                    if (is_string($ownedRoot) && is_string($ownedPath)
                        && str_starts_with(
                            $ownedPath,
                            $ownedRoot . DIRECTORY_SEPARATOR,
                        )) {
                        @unlink($ownedPath);
                    }
                    $removeLost = $pdo->prepare(
                        'DELETE FROM images WHERE id = ? AND gallery_id = ?',
                    );
                    $removeLost->execute([
                        (int) $lostRow['id'], (int) $seed['root_id'],
                    ]);
                }
            }
            @unlink($lostReplySourcePath);
        }
        clearstatcache(true, (string) $storedProbePath);
        check(countRows($pdo, 'images') === $beforeProbe
            && (!is_string($storedProbePath) || !is_file($storedProbePath)),
            'Legacy upload fixture must remove only its owned image and row.');
        echo "PASS legacy upload multipart envelope and checksum inventory\n";
    } finally {
        if ($reservationInserted) {
            $removeReservation = $pdo->prepare(
                'DELETE FROM linked_gallery_create_reservations '
                . "WHERE actor_id = 1 AND key_hash = ? AND path_hash = ? AND state = 'pending'",
            );
            $removeReservation->execute([$reservationKeyHash, $reservationPathHash]);
        }
        $delete = $pdo->prepare('DELETE FROM gallery_upload_tokens WHERE token_hash = ?');
        $delete->execute([hash('sha256', $legacyKey)]);
    }
    $stage = 'login and negative mutation controls';
    $csrf = $admin->login($seed);
    $stage = 'physical gallery compact public viewer payload';
    $payloadGalleryId = (int) $seed['root_id'];
    $payloadGallery = row(
        $pdo,
        'SELECT presentation_json, gps_map_enabled FROM galleries WHERE id = ?',
        [$payloadGalleryId],
    );
    $payloadPhoto = row(
        $pdo,
        'SELECT id, description_overlay_json, gps_lat, gps_lng FROM images WHERE gallery_id = ? ORDER BY id LIMIT 1',
        [$payloadGalleryId],
    );
    $payloadPhotoId = (int) $payloadPhoto['id'];
    // Schema version 1 and these values exercise exact enabled, explicit false,
    // and null inheritance semantics without depending on the total HTML size.
    $captionDefaults = ['lightbox' => true, 'position' => 'top-left'];
    $captionOverride = ['lightbox' => false, 'shadow_strength' => 0];
    try {
        $pdo->prepare(
            'UPDATE galleries SET presentation_json = ?, gps_map_enabled = 1 WHERE id = ?',
        )->execute([
            json_encode([
                'version' => 1,
                'description_overlay' => ['version' => 1] + $captionDefaults,
            ], JSON_THROW_ON_ERROR),
            $payloadGalleryId,
        ]);
        $pdo->prepare(
            'UPDATE images SET description_overlay_json = ?, gps_lat = 50, gps_lng = 14 WHERE id = ?',
        )->execute([
            json_encode([
                'version' => 1,
                'fields' => $captionOverride + ['position' => null],
            ], JSON_THROW_ON_ERROR),
            $payloadPhotoId,
        ]);
        $payloadRoute = '/index.php?page=gallery&gallery_path=seed';
        foreach (['cs', 'de', 'sv', 'en'] as $locale) {
            $payloadVisitor = new Http($origin);
            $response = $payloadVisitor->request($payloadRoute . '&lang=' . $locale);
            $payloadDom = new DOMDocument();
            check($response['status'] === 200 && @$payloadDom->loadHTML($response['body']),
                'Localized compact gallery must render an HTML document.');
            $payloadXPath = new DOMXPath($payloadDom);
            $source = $response['body'];
            check(
                preg_match('/\A<!doctype html>\n<html[^\n]*>\n\n {4}<!-- DOCUMENT HEAD -->\n {4}<head>\n/', $source) === 1
                    && str_contains($source, "\n    </head>\n    <body ")
                    && str_contains($source, "\n\n        <!-- PAGE HEADER -->\n        <header")
                    && str_contains($source, "\n\n        <!-- MAIN CONTENT -->\n        <main")
                    && str_contains($source, "\n\n        <!-- PAGE FOOTER -->\n        <footer")
                    && str_contains($source, "\n\n        <!-- INITIALIZATION -->")
                    && preg_match('/^ +<article class="image-card/m', $source) === 1
                    && preg_match('/^ +data-full-src="/m', $source) === 1
                    && str_ends_with($source, "\n    </body>\n</html>\n"),
                'Shared document structure and photo card attributes need their own source lines.',
            );
            $gridComments = $payloadXPath->query(
                '//comment()[starts-with(normalize-space(.), "PHOTO GRID")]',
            );
            $visibleCards = $payloadXPath->query(
                '//*[@data-gallery-image-list]/article',
            )->length;
            check(
                $gridComments->length === 1
                    && trim($gridComments->item(0)->nodeValue)
                        === 'PHOTO GRID: ' . $visibleCards
                            . ($visibleCards === 1 ? ' photo card' : ' photo cards')
                    && $payloadXPath->query('//*[@data-gallery-image-list]//comment()')->length === 0
                    && preg_match('/\n\n {20}<!-- PHOTO GRID:[^\n]+ -->\n {20}<section/', $source) === 1,
                'One source comment must report exactly the photo cards rendered in the grid.',
            );
            $structuredData = $payloadXPath
                ->query('//head/script[@type="application/ld+json"]')->item(0);
            check(
                $structuredData instanceof DOMElement
                    && str_contains($structuredData->textContent, "\n    \"@context\": "),
                'Gallery structured metadata must be readable in View Source.',
            );
            $jsonLd = json_decode($structuredData->textContent, true, flags: JSON_THROW_ON_ERROR);
            check(
                ($jsonLd['@type'] ?? null) === 'ImageGallery'
                    && !empty($jsonLd['image'])
                    && $payloadXPath->query(
                        '//head/comment()[normalize-space(.)="Structured data: ImageGallery, '
                            . count($jsonLd['image'])
                            . (count($jsonLd['image']) === 1 ? ' image' : ' images')
                            . '"]',
                    )->length === 1,
                'Readable structured metadata must retain the gallery and its images.',
            );
            $config = $payloadXPath->query('//*[@data-description-overlay-defaults]');
            $override = $payloadXPath->query('//*[@data-description-overlay-override]');
            check(
                $payloadDom->documentElement?->getAttribute('lang') === $locale
                    && $config->length === 1 && $override->length === 1
                    && json_decode($config->item(0)->getAttribute('data-description-overlay-defaults'), true)
                        === $captionDefaults
                    && json_decode($override->item(0)->getAttribute('data-description-overlay-override'), true)
                        === $captionOverride,
                'Localized gallery must carry one shared caption configuration and one exact explicit override.',
            );
            $photo = $override->item(0);
            $nativeImage = $payloadXPath->query('.//a[@href]//img', $photo)->item(0);
            check(
                $nativeImage instanceof DOMElement
                    && $nativeImage->getAttribute('src') !== ''
                    && $nativeImage->hasAttribute('alt'),
                'The localized fixture photo must retain native linked image markup.',
            );
            check(
                $photo->getAttribute('data-full-src') !== '',
                'The localized fixture photo must retain its authorized full source.',
            );
            check(
                $payloadXPath->query('//*[@data-lightbox-image and ('
                    . '@data-description-overlay or @data-map-point or @data-page-url '
                    . 'or @data-gallery-url or @data-lightbox-quality-sources)]')->length === 0
                    && $payloadXPath->query('//*[@data-lightbox-image]/*[@class="public-photo-action-row"]')->length === 0,
                'Visitor cards must omit repeated payloads and empty Admin rows.',
            );
            $coordinates = json_decode($override->item(0)->getAttribute('data-photo-map-location'), true);
            check(($coordinates['lat'] ?? null) === 50 && ($coordinates['lng'] ?? null) === 14
                && array_diff_key($coordinates, array_flip(['lat', 'lng', 'title', 'thumb'])) === [],
                'The photo card map location must reuse the card identity and route.');
        }
        $languageSelectorQuery = '//*[@data-public-language-switcher]';
        $themeLinkQuery = '//link[@rel="stylesheet" and contains(@href, "page=theme_css")]';
        $selectorKey = 'public_language_selector_design';
        $readSelector = $pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = ?');
        $readSelector->execute([$selectorKey]);
        $priorSelector = $readSelector->fetchColumn();
        $writeSelector = $pdo->prepare(
            'INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, NOW()) '
            . 'ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
        );
        $assetDirectory = $directory . '/public/assets';
        $fixtureCss = $assetDirectory . '/custom.css';
        $savedStyles = [];
        $wroteFixtureCss = false;
        try {
            // The browser owner can save visual CSS before this HTTP test runs
            // in the same fixture. Preserve it while testing the plain cascade.
            foreach (['custom.css', 'custom-overrides.css'] as $name) {
                $path = $assetDirectory . '/' . $name;
                check(!is_link($path), 'Fixture stylesheets must be regular files.');
                if (!file_exists($path)) {
                    continue;
                }
                $backup = $directory . '/p2d-saved-' . $name;
                check(
                    is_file($path) && !file_exists($backup) && !is_link($backup)
                        && rename($path, $backup),
                    'Could not temporarily set aside a fixture stylesheet.',
                );
                $savedStyles[$path] = $backup;
            }
            $plainThemeResponse = $payloadVisitor->request($payloadRoute . '&lang=en');
            $plainThemeDom = new DOMDocument();
            check(@$plainThemeDom->loadHTML($plainThemeResponse['body']), 'The gallery must render without Custom CSS.');
            $plainThemeXPath = new DOMXPath($plainThemeDom);
            $themeUrl = $plainThemeXPath->query($themeLinkQuery)
                ->item(0)?->getAttribute('href');
            check(
                is_string($themeUrl)
                    && $plainThemeXPath->query($languageSelectorQuery)->length === 1
                    && $plainThemeXPath->query($languageSelectorQuery . '[@style]')->length === 0
                    && str_contains($payloadVisitor->request($themeUrl)['body'], '--language-selector-gap:'),
                'The public selector must use its generated Theme stylesheet.',
            );
            $writeSelector->execute([$selectorKey, json_encode([
                'preset' => 'classic',
                'presets' => ['classic' => ['gap' => 13]],
            ], JSON_THROW_ON_ERROR)]);
            $changedThemeDom = new DOMDocument();
            $changedThemeResponse = $payloadVisitor->request($payloadRoute . '&lang=en');
            check(@$changedThemeDom->loadHTML($changedThemeResponse['body']), 'The styled gallery must render.');
            $changedThemeXPath = new DOMXPath($changedThemeDom);
            $changedThemeUrl = $changedThemeXPath->query($themeLinkQuery)
                ->item(0)?->getAttribute('href');
            check(
                is_string($changedThemeUrl) && $changedThemeUrl !== $themeUrl
                    && str_contains(
                        $payloadVisitor->request($changedThemeUrl)['body'],
                        '--language-selector-gap:13px',
                    ),
                'Changing the selector design must revise the immutable Theme CSS URL.',
            );
            $wroteFixtureCss = true;
            check(file_put_contents(
                $fixtureCss,
                '.site-header .nav .public-language-switcher { --language-selector-gap: 1px }',
            ) !== false, 'Could not create the fixture Custom CSS.');
            $customSelectorDom = new DOMDocument();
            $customResponse = $payloadVisitor->request($payloadRoute . '&lang=en');
            check(@$customSelectorDom->loadHTML($customResponse['body']), 'The Custom CSS gallery must render.');
            $customSelector = (new DOMXPath($customSelectorDom))->query($languageSelectorQuery)->item(0);
            check(
                str_contains((string) $customSelector?->getAttribute('style'), '--language-selector-gap:13px'),
                'Installed Custom CSS must retain the earlier inline Theme precedence.',
            );
        } finally {
            $stylesRestored = !$wroteFixtureCss || !is_file($fixtureCss) || unlink($fixtureCss);
            foreach ($savedStyles as $path => $backup) {
                $stylesRestored = rename($backup, $path) && $stylesRestored;
            }
            if ($priorSelector === false) {
                $pdo->prepare('DELETE FROM app_settings WHERE setting_key = ?')->execute([$selectorKey]);
            } else {
                $writeSelector->execute([$selectorKey, $priorSelector]);
            }
            check($stylesRestored, 'Could not restore a saved fixture stylesheet.');
        }
        $windowRoute = '/index.php?page=gallery_lightbox_data&id=' . $payloadGalleryId;
        $window = $payloadVisitor->request($windowRoute);
        $items = array_column($window['json']['items'] ?? [], null, 'id');
        $windowPhoto = $items[$payloadPhotoId] ?? [];
        check(
            $window['status'] === 200
                && str_contains(strtolower($window['headers']['cache-control'] ?? ''), 'no-store')
                && ($window['json']['description_overlay_defaults'] ?? null) === $captionDefaults
                && ($windowPhoto['description_overlay_override'] ?? null) === $captionOverride
                && !empty($window['json']['gallery_url'])
                && !empty($windowPhoto['full_src']) && !empty($windowPhoto['quality_dimensions'])
                && ($windowPhoto['map_location']['lat'] ?? null) === 50
                && array_intersect_key($windowPhoto, array_flip([
                    'description_overlay', 'quality_sources', 'map_point', 'gallery_url',
                ])) === [],
            'Private lightbox windows must assemble the same caption and map metadata from their compact fields.',
        );
        $nativeHref = $override->item(0)->getElementsByTagName('a')->item(0)->getAttribute('href');
        check(!empty($windowPhoto['page_url']) && $nativeHref === $windowPhoto['page_url']
            && $payloadVisitor->request($nativeHref)['status'] === 200,
            'The native link must reach the same photo as the authorized window with scripting absent.');
    } finally {
        $pdo->prepare(
            'UPDATE galleries SET presentation_json = ?, gps_map_enabled = ? WHERE id = ?',
        )->execute([$payloadGallery['presentation_json'], $payloadGallery['gps_map_enabled'], $payloadGalleryId]);
        $pdo->prepare(
            'UPDATE images SET description_overlay_json = ?, gps_lat = ?, gps_lng = ? WHERE id = ?',
        )->execute([$payloadPhoto['description_overlay_json'], $payloadPhoto['gps_lat'], $payloadPhoto['gps_lng'], $payloadPhotoId]);
    }
    echo "PASS gallery workflow compact localized gallery and lightbox payload\n";
    $stage = 'login and negative mutation controls';
    $adminDiscovery = $admin->request($discoveryPath);
    check($adminDiscovery['status'] === 200
        && $adminDiscovery['json'] === $expectedDiscovery,
        'Admin authentication must not enable or expand discovery.');
    $baseline = countRows($pdo, 'galleries');
    $fields = [
        'csrf_token' => $csrf,
        'title' => 'HTTP workflow',
        'folder_name' => 'http-workflow',
        'parent_id' => $seed['root_id'],
        'visibility' => 'public',
        'panel' => '1',
        'operation_key' => $admin->operationKey(
            '/index.php?page=admin_new_gallery&panel=1',
        ),
    ];
    check(
        $anonymous->request(
            '/index.php?page=admin_new_gallery',
            $fields,
            true,
        )['status'] === 401,
        'Anonymous creation must fail.',
    );
    check(
        $admin->request(
            '/index.php?page=admin_new_gallery',
            array_replace($fields, ['csrf_token' => 'invalid']),
            true,
        )['status'] === 400,
        'Invalid CSRF creation must fail.',
    );
    check(
        countRows($pdo, 'galleries') === $baseline
            && !is_dir($directory . '/galleries/seed/http-workflow'),
        'Rejected create changed persistence.',
    );
    echo "PASS gallery workflow login auth and CSRF controls\n";

    $stage = 'central Settings scoped upload save';
    $settingsRoute = '/index.php?page=admin_settings&section=uploads';
    $settingsLegacyKey = 'admin_legacy_upload_navigation_enabled';
    $querySetting = 'SELECT setting_value, updated_at FROM app_settings WHERE setting_key = ?';
    $legacyBefore = row($pdo, $querySetting, [$settingsLegacyKey]);
    $untouchedKey = 'browser_upload_max_items_per_batch';
    $untouchedBefore = row($pdo, $querySetting, [$untouchedKey]);
    $legacyValue = ($legacyBefore['setting_value'] ?? '0') === '1' ? '1' : '0';
    $changedLegacyValue = $legacyValue === '1' ? '0' : '1';
    $legacyField = 'settings[' . $settingsLegacyKey . ']';
    $settingsForm = ['csrf_token' => $csrf, $legacyField => $changedLegacyValue];
    try {
        check(
            $anonymous->request($settingsRoute, $settingsForm, true)['status'] === 401,
            'An anonymous request must not save a Settings section.',
        );
        $badToken = array_replace($settingsForm, ['csrf_token' => 'invalid']);
        check(
            $admin->request($settingsRoute, $badToken, true)['status'] === 400,
            'A Settings mutation must verify CSRF.',
        );
        $crossSection = $admin->request(
            $settingsRoute,
            $settingsForm + ['settings[site_name]' => 'Prohibited cross-section write'],
            true,
        );
        check(
            $crossSection['status'] === 422
                && isset($crossSection['json']['errors']['site_name'])
                && row($pdo, $querySetting, [$settingsLegacyKey]) === $legacyBefore,
            'A wrong-section field must prevent every write in the submitted form.',
        );
        $savedSettings = envelope($admin->request($settingsRoute, $settingsForm, true), 'Upload Settings');
        $settingsHtml = new DOMDocument();
        @$settingsHtml->loadHTML((string) $savedSettings['html']);
        $legacyInput = (new DOMXPath($settingsHtml))->query(
            '//form[@data-admin-settings-form="uploads"]//input[@type="checkbox" and @name="' . $legacyField . '"]',
        )->item(0);
        check(
            $legacyInput instanceof DOMElement
                && $legacyInput->hasAttribute('checked') === ($changedLegacyValue === '1')
                && ($savedSettings['legacy_nav_changed'] ?? false) === true
                && trim((string) ($savedSettings['sidebar_html'] ?? '')) !== ''
                && row($pdo, $querySetting, [$settingsLegacyKey])['setting_value'] === $changedLegacyValue,
            'Settings must return the freshly persisted checkbox and refreshed Admin navigation.',
        );
        $restoredSettings = $admin->request(
            $settingsRoute,
            array_replace($settingsForm, [$legacyField => $legacyValue]),
        );
        check(
            $restoredSettings['status'] === 302
                && str_ends_with($restoredSettings['headers']['location'] ?? '', $settingsRoute)
                && row($pdo, $querySetting, [$settingsLegacyKey])['setting_value'] === $legacyValue
                && row($pdo, $querySetting, [$untouchedKey]) === $untouchedBefore,
            'Direct POST must return to Uploads and preserve omitted browser preferences.',
        );
    } finally {
        if ($legacyBefore === []) {
            $pdo->prepare('DELETE FROM app_settings WHERE setting_key = ?')->execute([$settingsLegacyKey]);
        } else {
            $pdo->prepare('UPDATE app_settings SET setting_value = ?, updated_at = ? WHERE setting_key = ?')
                ->execute([$legacyBefore['setting_value'], $legacyBefore['updated_at'], $settingsLegacyKey]);
        }
    }
    echo "PASS gallery workflow scoped Settings authorization persistence redirect and fragment\n";

    $stage = 'HTTP create persistence';
    $created = envelope(
        $admin->request('/index.php?page=admin_new_gallery', $fields, true),
        'Create',
    );
    $id = (int) $created['gallery_id'];
    $gallery = row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$id]);
    check(
        $gallery['title'] === $fields['title']
            && (int) $gallery['parent_id'] === $seed['root_id']
            && $gallery['visibility'] === 'public'
            && countRows($pdo, 'galleries') === ($baseline + 1),
        'Created row mismatch.',
    );
    $folder = $directory . '/galleries/' . $gallery['folder_path'];
    check(is_file($folder . '/gallery.json'), 'Create sidecar missing.');
    echo "PASS gallery workflow HTTP create database and sidecar\n";

    $stage = 'WinApp browser gallery handoff';
    $onlineRoute = '/index.php?page=admin_edit_gallery&id=' . $id . '&open_online=1';
    check($anonymous->request($onlineRoute, null, true)['status'] === 401,
        'The online gallery handoff must require browser Admin access.');
    $handoff = $admin->request($onlineRoute);
    $onlineLocation = $handoff['headers']['location'] ?? '';
    $expectedPublicPath = trim((string) ($gallery['url_path'] ?: $gallery['slug']), '/');
    check($handoff['status'] === 302
        && $expectedPublicPath !== ''
        && str_contains(rawurldecode($onlineLocation), $expectedPublicPath),
        'The exact child gallery must redirect to its canonical browser path.');
    $onlineGallery = $admin->request($onlineLocation);
    check($onlineGallery['status'] === 200
        && str_contains($onlineGallery['body'], $fields['title']),
        'The canonical browser route must render the child gallery.');

    $stage = 'classic multipart upload';
    $sample = $directory . '/galleries/seed/sample-1.jpg';
    $upload = [
        'csrf_token' => $csrf,
        'gallery_id' => (string) $id,
        'upload_mode' => 'existing',
        'images[]' => new CURLFile($sample, 'image/jpeg', 'uploaded.jpg'),
        'operation_key' => $admin->operationKey('/index.php?page=admin_upload&gallery_id='
            . $id),
    ];
    $beforeImages = countRows($pdo, 'images');
    check(
        $anonymous->request(
            '/index.php?page=admin_upload',
            $upload,
            true,
        )['status'] === 401,
        'Anonymous upload must fail.',
    );
    check(
        $admin->request(
            '/index.php?page=admin_upload',
            array_replace($upload, ['csrf_token' => 'invalid']),
            true,
        )['status'] === 400,
        'Invalid CSRF upload must fail.',
    );
    check(
        countRows($pdo, 'images') === $beforeImages,
        'Rejected upload changed image rows.',
    );
    envelope(
        $admin->request('/index.php?page=admin_upload', $upload, true),
        'Upload',
    );
    $image = row($pdo, 'SELECT * FROM images WHERE gallery_id = ?', [$id]);
    check(
        countRows($pdo, 'images') === ($beforeImages + 1)
            && (int) $image['width'] === 48
            && (int) $image['height'] === 32,
        'Upload persistence mismatch.',
    );
    $original = $folder . '/' . $image['relative_path'];
    check(
        is_file($original)
            && hash_file('sha256', $original) === hash_file('sha256', $sample),
        'Uploaded original hash mismatch.',
    );
    echo "PASS gallery workflow multipart upload metadata and original hash\n";

    $stage = 'consistency report and selected repair';
    $consistencyRoute = '/index.php?page=admin_gallery_consistency';
    $center = $admin->request('/index.php?page=admin_maintenance_center');
    $centerDocument = new DOMDocument();
    check($center['status'] === 200 && @$centerDocument->loadHTML($center['body']),
        'Maintenance Center must return an HTML page.');
    $centerXPath = new DOMXPath($centerDocument);
    $centerTabs = $centerXPath->query('//nav[contains(concat(" ", normalize-space(@class), " "), " maintenance-center-tabs ")]')->item(0);
    check($centerTabs instanceof DOMElement
        && $centerXPath->query('.//a[@aria-current="page"][contains(@href, "page=admin_maintenance_center")]', $centerTabs)->length === 1
        && $centerXPath->query('.//a[contains(@href, "tab=consistency")]', $centerTabs)->length === 1,
        'Maintenance Center must expose native installation/consistency tabs.');
    $toolsTab = $admin->request(
        '/index.php?page=admin_maintenance_center&tab=tools&maintenance_tab=media',
    );
    check($toolsTab['status'] === 200
        && str_contains($toolsTab['body'], 'data-maintenance-center-tools')
        && str_contains($toolsTab['body'], 'data-browser-thumbnail-rebuild-toggle')
        && !str_contains($toolsTab['body'], 'data-maintenance-center '),
        'System tools must embed the existing media owner and explicit engine choice.');
    $legacyTools = $admin->request(
        '/index.php?page=admin&dashboard_tab=maintenance&maintenance_tab=media',
    );
    check($legacyTools['status'] === 302,
        'Legacy Overview maintenance URLs must redirect to Maintenance Center.');
    $consistencyTab = $admin->request(
        '/index.php?page=admin_maintenance_center&tab=consistency',
    );
    check($consistencyTab['status'] === 200
        && str_contains($consistencyTab['body'], 'data-gallery-consistency')
        && !str_contains($consistencyTab['body'], 'data-maintenance-center '),
        'Consistency tab must render its own explicit job without starting installation work.');
    check($anonymous->request($consistencyRoute, [
        'action' => 'start', 'csrf_token' => $csrf,
    ], true)['status'] >= 400, 'Anonymous consistency access must fail.');
    check($admin->request($consistencyRoute, [
        'action' => 'start', 'csrf_token' => 'invalid',
    ], true)['status'] === 409, 'Consistency must reject invalid CSRF.');
    $noticePreference = 'thumbnail_maintenance_notice_enabled';
    $readNoticePreference = $pdo->prepare(
        'SELECT setting_value, updated_at FROM app_settings WHERE setting_key = ?',
    );
    $readNoticePreference->execute([$noticePreference]);
    $savedNoticePreference = $readNoticePreference->fetch(PDO::FETCH_ASSOC);
    $writeNoticePreference = $pdo->prepare(
        'INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?) '
        . 'ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = VALUES(updated_at)',
    );
    try {
        $writeNoticePreference->execute([$noticePreference, '0', gmdate('Y-m-d H:i:s')]);
        envelope($admin->request('/index.php?page=admin_create_thumbnails', [
            'csrf_token' => $csrf, 'scope' => 'all',
            'thumbnail_gallery_id' => (string) $id,
        ], true), 'Generate thumbnails manually while missing-thumbnail notifications are disabled');
    } finally {
        if (is_array($savedNoticePreference)) {
            $writeNoticePreference->execute([
                $noticePreference,
                $savedNoticePreference['setting_value'],
                $savedNoticePreference['updated_at'],
            ]);
        } else {
            $pdo->prepare('DELETE FROM app_settings WHERE setting_key = ?')->execute([$noticePreference]);
        }
    }
    $thumbSnapshot = [];
    foreach (glob($folder . '/thumbs/*') ?: [] as $thumbPath) {
        if (is_file($thumbPath)) {
            $thumbSnapshot[$thumbPath] = [
                hash_file('sha256', $thumbPath), filemtime($thumbPath),
            ];
        }
    }
    $GLOBALS['consistency_browser_variants'] = [];
    foreach (array_keys($thumbSnapshot) as $thumbPath) {
        // Canonical and legacy stems share this established variant suffix.
        check(preg_match('/_thumb([0-9]+)\.(jpg|webp)$/D', $thumbPath, $match) === 1,
            'Generated fixture thumbnail has no size/format identity.');
        $GLOBALS['consistency_browser_variants'][(int) $image['id']][
            $match[1] . ':' . $match[2]
        ] = (string) file_get_contents($thumbPath);
    }
    $webpPaths = array_values(array_filter(
        array_keys($thumbSnapshot),
        static fn(string $path): bool => str_ends_with($path, '.webp'),
    ));
    check(count($webpPaths) > 1, 'Consistency fixture needs generated WebP variants.');
    $missingThumb = $webpPaths[0];
    unlink($missingThumb);
    check($admin->request('/index.php?page=admin_check_thumbnail_maintenance', [
        'csrf_token' => $csrf,
    ])['status'] === 302, 'A dry thumbnail check must publish the missing variant report.');
    $noticeFullRoute = '/index.php?page=admin&dashboard_tab=overview';
    $noticeFragmentRoute = '/index.php?page=admin_dashboard_fragment&surface=overview';
    $noticeFull = $admin->request($noticeFullRoute);
    $noticeFragment = $admin->request($noticeFragmentRoute);
    check($noticeFull['status'] === 200 && $noticeFragment['status'] === 200
        && !empty($noticeFragment['json']['ok']),
        'The direct Overview and its authenticated fragment must load with a saved thumbnail report.');
    $noticeDocument = new DOMDocument();
    @$noticeDocument->loadHTML($noticeFragment['json']['html']);
    $noticeXPath = new DOMXPath($noticeDocument);
    $dismissForm = $noticeXPath->query('//form[@data-thumbnail-maintenance-form]')->item(0);
    $noticeFullDocument = new DOMDocument();
    @$noticeFullDocument->loadHTML($noticeFull['body']);
    $fullDismissForm = (new DOMXPath($noticeFullDocument))
        ->query('//form[@data-thumbnail-maintenance-form]')->item(0);
    check($dismissForm instanceof DOMElement && $fullDismissForm instanceof DOMElement
        && $noticeDocument->saveHTML($dismissForm) === $noticeFullDocument->saveHTML($fullDismissForm)
        && !str_contains($admin->request('/index.php?page=admin')['body'], 'data-thumbnail-maintenance-form'),
        'The fragment and full Overview must render the same active notice form while the shell defers it.');
    $noticeToken = $noticeXPath->evaluate('string(.//input[@name="csrf_token"]/@value)', $dismissForm);
    $noticeFingerprint = $noticeXPath->evaluate(
        'string(.//input[@name="thumbnail_inventory_fingerprint"]/@value)',
        $dismissForm,
    );
    check($noticeToken === $csrf && $noticeFingerprint !== '',
        'The fragment must reuse the persisted form token and include the report fingerprint.');
    check($admin->request($dismissForm->getAttribute('action'), [
        'csrf_token' => $noticeToken,
        'thumbnail_inventory_fingerprint' => $noticeFingerprint,
    ])['status'] === 302, 'The existing form must accept dismissal from the Overview fragment.');
    $dismissedFull = $admin->request($noticeFullRoute);
    $dismissedFragment = $admin->request($noticeFragmentRoute);
    check($dismissedFull['status'] === 200 && $dismissedFragment['status'] === 200
        && !empty($dismissedFragment['json']['ok'])
        && !str_contains($dismissedFull['body'], 'data-thumbnail-maintenance-form')
        && !str_contains($dismissedFragment['json']['html'], 'data-thumbnail-maintenance-form'),
        'A valid dismissal must suppress the notice in both Overview responses.');
    $pdo->prepare('DELETE FROM app_settings WHERE setting_key IN (?, ?, ?)')->execute([
        'thumbnail_notice_dismissed_until',
        'thumbnail_notice_dismissed_inventory',
        'thumbnail_maintenance_last_check_report',
    ]);
    $pdo->prepare('UPDATE galleries SET title = ? WHERE id = ?')->execute([
        'Conflicting catalog title', $id,
    ]);
    $namesStart = $admin->request($consistencyRoute, [
        'csrf_token' => $csrf, 'action' => 'start', 'scope' => 'names',
    ], true);
    $namesReport = galleryWorkflowConsistencyRun($admin, $namesStart['json'], $csrf);
    check($namesReport['scope'] === 'names'
        && $namesReport['total'] === countRows($pdo, 'galleries')
        && $namesReport['disk_checked'] === 0
        && str_contains($namesReport['html'], 'consistency-change')
        && str_contains($namesReport['html'], 'Conflicting catalog title'),
        'Names-only HTTP analysis must exclude photographs and expose its exact proposal.');
    $start = $admin->request($consistencyRoute, [
        'csrf_token' => $csrf, 'action' => 'start',
    ], true);
    check($start['status'] === 200 && is_array($start['json']),
        'Consistency report must start with JSON.');
    $report = galleryWorkflowConsistencyRun($admin, $start['json'], $csrf);
    clearstatcache();
    check(!is_file($missingThumb)
        && row($pdo, 'SELECT title FROM galleries WHERE id = ?', [$id])['title']
            === 'Conflicting catalog title',
        'Read-only consistency analysis changed media or catalog data.');
    $export = $admin->request($consistencyRoute . '&format=json');
    $exported = json_decode($export['body'], true, 512, JSON_THROW_ON_ERROR);
    $findings = $exported['groups']['g' . $id]['issues'] ?? [];
    check(in_array('thumbnail_missing', array_column($findings, 'code'), true)
        && in_array('name_mismatch', array_column($findings, 'code'), true),
        'Full report must expose the seeded thumbnail and disk-title conflicts.');
    check(!isset($exported['galleries']) && !isset($exported['fingerprint']),
        'Report export must not expose raw access-bearing catalog snapshots.');
    $repair = $admin->request($consistencyRoute, [
        'csrf_token' => $csrf, 'action' => 'repair',
        'token' => $report['token'], 'groups' => ['g' . $id],
        'sequence' => (string) $report['sequence'],
    ], true);
    check($repair['status'] === 200 && is_array($repair['json'])
        && $repair['json']['processed'] === 0 && !is_file($missingThumb),
        'Repair planning must not mutate targets before progress begins.');
    $repaired = galleryWorkflowConsistencyRun($admin, $repair['json'], $csrf);
    clearstatcache();
    check($repaired['failed'] === 0 && is_file($missingThumb)
        && hash_file('sha256', $original) === hash_file('sha256', $sample),
        'Selected repair must restore the missing derivative and preserve originals.');
    $remainingExport = $admin->request($consistencyRoute . '&format=json');
    $remainingReport = json_decode($remainingExport['body'], true, 512, JSON_THROW_ON_ERROR);
    check(!isset($remainingReport['groups']['g' . $id])
        && $remainingReport['results'] !== [],
        'Confirmed gallery repairs must disappear while export retains receipts.');
    $gallery = row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$id]);
    check($gallery['title'] === basename($gallery['folder_path']),
        'Repair must take the conflicting title from physical disk identity.');
    // Subsequent rejected-edit vectors compare against the now-repaired title.
    $fields['title'] = $gallery['title'];
    foreach ($thumbSnapshot as $thumbPath => $evidence) {
        if ($thumbPath !== $missingThumb) {
            clearstatcache(true, $thumbPath);
            check($evidence === [hash_file('sha256', $thumbPath), filemtime($thumbPath)],
                'Selected repair rewrote an already valid thumbnail.');
        }
    }
    // A duplicate final step is a passive receipt, never a second repair.
    $duplicate = $admin->request($consistencyRoute, [
        'csrf_token' => $csrf, 'action' => 'step', 'token' => $repaired['token'],
        'sequence' => (string) ($repaired['sequence'] - 1),
    ], true);
    check($duplicate['json']['processed'] === $repaired['processed'],
        'A repeated receipt must not replay a completed mutation.');
    echo "PASS gallery workflow consistency dry report selected repair and receipts\n";

    $stage = 'real Smart Gallery direct photo-tag scope';
    // Three owned photos form exact same-photo vectors: both image tags, one
    // image tag, and only deliberately mismatched music/PDF assignments.
    $tagPhotoNames = [
        'scope-second-' . $token . '.jpg',
        'scope-third-' . $token . '.jpg',
    ];
    foreach ($tagPhotoNames as $tagPhotoName) {
        $tagUpload = [
            'csrf_token' => $csrf,
            'gallery_id' => (string) $id,
            'upload_mode' => 'existing',
            'images[]' => new CURLFile(
                $sample,
                'image/jpeg',
                $tagPhotoName,
            ),
            'operation_key' => $admin->operationKey(
                '/index.php?page=admin_upload&gallery_id=' . $id,
            ),
        ];
        envelope(
            $admin->request(
                '/index.php?page=admin_upload',
                $tagUpload,
                true,
            ),
            'Upload a photo-tag scope fixture',
        );
    }
    $tagPhotoTwo = row(
        $pdo,
        'SELECT id FROM images WHERE gallery_id = ? AND filename = ?',
        [$id, $tagPhotoNames[0]],
    );
    $tagPhotoThree = row(
        $pdo,
        'SELECT id FROM images WHERE gallery_id = ? AND filename = ?',
        [$id, $tagPhotoNames[1]],
    );
    $tagPhotoIds = [
        (int) $image['id'],
        (int) ($tagPhotoTwo['id'] ?? 0),
        (int) ($tagPhotoThree['id'] ?? 0),
    ];
    check(
        min($tagPhotoIds) > 0
            && count(array_unique($tagPhotoIds)) === count($tagPhotoIds),
        'The real scope fixture must resolve three distinct physical photos.',
    );

    $tagRows = [];
    foreach ([
        ['Scope alpha', 'image'],
        ['Scope beta', 'image'],
        ['Scope inherited', 'image'],
        ['Scope direct gallery', 'image'],
        ['Scope music mismatch', 'music'],
        ['Scope PDF mismatch', 'pdf'],
    ] as $tagIndex => [$tagName, $mediaType]) {
        $tagSlug = 'scope-' . $token . '-' . ($tagIndex + 1);
        $pdo->prepare(
            'INSERT INTO tags (name, slug, media_type, created_at, updated_at) '
                . 'VALUES (?, ?, ?, NOW(), NOW())',
        )->execute([$tagName, $tagSlug, $mediaType]);
        $tagRows[$tagName] = (int) $pdo->lastInsertId();
    }
    $assignImageTag = $pdo->prepare(
        'INSERT INTO image_tags (image_id, tag_id) VALUES (?, ?)',
    );
    foreach ([
        [$tagPhotoIds[0], $tagRows['Scope alpha']],
        [$tagPhotoIds[0], $tagRows['Scope beta']],
        [$tagPhotoIds[1], $tagRows['Scope alpha']],
        [$tagPhotoIds[2], $tagRows['Scope music mismatch']],
        [$tagPhotoIds[2], $tagRows['Scope PDF mismatch']],
    ] as [$tagImageId, $tagId]) {
        $assignImageTag->execute([$tagImageId, $tagId]);
    }
    $pdo->prepare(
        'INSERT INTO gallery_tags (gallery_id, tag_id) VALUES (?, ?)',
    )->execute([
        (int) $seed['root_id'],
        $tagRows['Scope inherited'],
    ]);
    $pdo->prepare(
        'INSERT INTO gallery_tags (gallery_id, tag_id) VALUES (?, ?)',
    )->execute([
        $id,
        $tagRows['Scope direct gallery'],
    ]);

    $photoTagCases = [
        'photo tag has one' => [
            'field' => 'photo_tag',
            'operator' => 'has_tag',
            'value' => $tagRows['Scope alpha'],
            'expected' => [$tagPhotoIds[0], $tagPhotoIds[1]],
        ],
        'photo tag not one' => [
            'field' => 'photo_tag',
            'operator' => 'not_has_tag',
            'value' => $tagRows['Scope alpha'],
            'expected' => [$tagPhotoIds[2]],
        ],
        'photo tag any' => [
            'field' => 'photo_tag',
            'operator' => 'has_any_tags',
            'value' => [
                $tagRows['Scope alpha'],
                $tagRows['Scope beta'],
            ],
            'expected' => [$tagPhotoIds[0], $tagPhotoIds[1]],
        ],
        'photo tag all on same photo' => [
            'field' => 'photo_tag',
            'operator' => 'has_all_tags',
            'value' => [
                $tagRows['Scope alpha'],
                $tagRows['Scope beta'],
            ],
            'expected' => [$tagPhotoIds[0]],
        ],
        'photo tag untagged ignores wrong categories' => [
            'field' => 'photo_tag',
            'operator' => 'untagged',
            'expected' => [$tagPhotoIds[2]],
        ],
        'photo tag ignores inherited gallery assignment' => [
            'field' => 'photo_tag',
            'operator' => 'has_tag',
            'value' => $tagRows['Scope inherited'],
            'expected' => [],
        ],
        'photo tag negative ignores inherited gallery assignment' => [
            'field' => 'photo_tag',
            'operator' => 'not_has_tag',
            'value' => $tagRows['Scope inherited'],
            'expected' => $tagPhotoIds,
        ],
        'photo tag ignores direct gallery assignment' => [
            'field' => 'photo_tag',
            'operator' => 'has_tag',
            'value' => $tagRows['Scope direct gallery'],
            'expected' => [],
        ],
        'photo tag negative ignores direct gallery assignment' => [
            'field' => 'photo_tag',
            'operator' => 'not_has_tag',
            'value' => $tagRows['Scope direct gallery'],
            'expected' => $tagPhotoIds,
        ],
        'nested photo tag logic' => [
            'node' => [
                'type' => 'group',
                'operator' => 'AND',
                'children' => [
                    [
                        'type' => 'condition',
                        'field' => 'photo_tag',
                        'operator' => 'has_tag',
                        'value' => $tagRows['Scope alpha'],
                    ],
                    [
                        'type' => 'group',
                        'operator' => 'NOT',
                        'children' => [[
                            'type' => 'condition',
                            'field' => 'photo_tag',
                            'operator' => 'has_tag',
                            'value' => $tagRows['Scope beta'],
                        ]],
                    ],
                ],
            ],
            'expected' => [$tagPhotoIds[1]],
        ],
        'legacy tag keeps inherited gallery semantics' => [
            'field' => 'tag',
            'operator' => 'has_tag',
            'value' => $tagRows['Scope inherited'],
            'expected' => $tagPhotoIds,
        ],
        'legacy tag keeps direct gallery semantics' => [
            'field' => 'tag',
            'operator' => 'has_tag',
            'value' => $tagRows['Scope direct gallery'],
            'expected' => $tagPhotoIds,
        ],
    ];
    $scopeSmartId = 0;
    $scopeSmartRoute =
        '/index.php?page=smart_gallery&slug=photo-tag-scope-workflow';
    foreach ($photoTagCases as $caseName => $case) {
        $photoCondition = $case['node'] ?? [
            'type' => 'condition',
            'field' => $case['field'],
            'operator' => $case['operator'],
        ];
        if (array_key_exists('value', $case)) {
            $photoCondition['value'] = $case['value'];
        }
        $scopeRule = [
            'version' => 1,
            'root' => [
                'type' => 'group',
                'operator' => 'AND',
                'children' => [
                    [
                        'type' => 'condition',
                        'field' => 'gallery',
                        'operator' => 'equals',
                        'value' => $id,
                    ],
                    [
                        'type' => 'group',
                        'operator' => 'OR',
                        'children' => array_map(
                            static fn(string $filename): array => [
                                'type' => 'condition',
                                'field' => 'filename',
                                'operator' => 'equals',
                                'value' => $filename,
                            ],
                            [
                                (string) $image['filename'],
                                ...$tagPhotoNames,
                            ],
                        ),
                    ],
                    $photoCondition,
                ],
            ],
        ];
        $scopeSave = [
            'csrf_token' => $csrf,
            'action' => 'save',
            'title' => 'Photo tag scope workflow',
            'slug' => 'photo-tag-scope-workflow',
            'enabled' => '1',
            'visibility' => 'public',
            'placement_mode' => 'unlisted',
            'sort_mode' => 'capture_date',
            'sort_direction' => 'desc',
            'presentation_override_enabled' => '1',
            'presentation_lightbox_enabled' => '1',
            'rules_json' => json_encode(
                $scopeRule,
                JSON_THROW_ON_ERROR,
            ),
        ];
        if ($scopeSmartId > 0) {
            $scopeSave['id'] = $scopeSmartId;
        }
        $scopeSaveResult = envelope(
            $admin->request(
                '/index.php?page=admin_smart_galleries'
                    . ($scopeSmartId > 0
                        ? '&id=' . $scopeSmartId
                        : ''),
                $scopeSave,
                true,
            ),
            'Save ' . $caseName,
        );
        $scopeSmartId = (int) ($scopeSaveResult['smart_gallery_id']
            ?? $scopeSmartId);
        check($scopeSmartId > 0, 'Photo-tag Smart Gallery did not persist.');
        $scopeSmartRow = row(
            $pdo,
            'SELECT rule_version FROM smart_galleries WHERE id = ?',
            [$scopeSmartId],
        );
        check(
            (int) ($scopeSmartRow['rule_version'] ?? 0) === 1,
            'Photo-tag rules must remain in saved rule version 1.',
        );

        $scopePage = $anonymous->request($scopeSmartRoute);
        $scopeDocument = new DOMDocument();
        check(
            $scopePage['status'] === 200
                && @$scopeDocument->loadHTML($scopePage['body']),
            'Photo-tag Smart Gallery failed to render through the public query.',
        );
        $scopeXpath = new DOMXPath($scopeDocument);
        $scopePhotoNodes = $scopeXpath->query(
            '//*[@data-lightbox-image and @data-image-id]',
        );
        $actualPhotoIds = [];
        foreach ($scopePhotoNodes as $scopePhotoNode) {
            if (!$scopePhotoNode instanceof DOMElement) {
                continue;
            }
            $actualPhotoIds[] = (int) $scopePhotoNode->getAttribute(
                'data-image-id',
            );
        }
        $actualPhotoIds = array_values(array_unique($actualPhotoIds));
        sort($actualPhotoIds, SORT_NUMERIC);
        $expectedPhotoIds = $case['expected'];
        sort($expectedPhotoIds, SORT_NUMERIC);
        $scopedPhotoNames = array_combine(
            $tagPhotoIds,
            [
                (string) $image['filename'],
                ...$tagPhotoNames,
            ],
        );
        // Keep fixture names useful while withholding the ownership token.
        $safeScopedPhotoNames = array_map(
            static fn(string $filename): string => str_replace(
                $token,
                '[fixture-token]',
                $filename,
            ),
            $scopedPhotoNames,
        );
        $actualPhotoLabels = array_map(
            static fn(int $photoId): string => (string) $photoId
                . ':'
                . ($safeScopedPhotoNames[$photoId] ?? 'outside-scope'),
            $actualPhotoIds,
        );
        $expectedPhotoLabels = array_map(
            static fn(int $photoId): string => (string) $photoId
                . ':'
                . ($safeScopedPhotoNames[$photoId] ?? 'outside-scope'),
            $expectedPhotoIds,
        );
        check(
            $actualPhotoIds === $expectedPhotoIds,
            'Photo-tag case returned incorrect real photo membership: '
                . $caseName
                . '; expected=' . json_encode($expectedPhotoLabels)
                . '; actual=' . json_encode($actualPhotoLabels)
                . '; scoped=' . json_encode($safeScopedPhotoNames),
        );
    }
    $savedPhotoRule = row(
        $pdo,
        'SELECT rules_json FROM smart_galleries WHERE id = ?',
        [$scopeSmartId],
    );
    $wrongCategoryRule = [
        'version' => 1,
        'root' => [
            'type' => 'condition',
            'field' => 'photo_tag',
            'operator' => 'has_any_tags',
            'value' => [
                $tagRows['Scope music mismatch'],
                $tagRows['Scope PDF mismatch'],
            ],
        ],
    ];
    $wrongCategoryResponse = $admin->request(
        '/index.php?page=admin_smart_galleries',
        array_replace($scopeSave, [
            'rules_json' => json_encode(
                $wrongCategoryRule,
                JSON_THROW_ON_ERROR,
            ),
        ]),
        true,
    );
    check(
        $wrongCategoryResponse['status'] === 422
            && is_array($wrongCategoryResponse['json'])
            && ($wrongCategoryResponse['json']['ok'] ?? true) === false
            && row(
                $pdo,
                'SELECT rules_json FROM smart_galleries WHERE id = ?',
                [$scopeSmartId],
            ) === $savedPhotoRule,
        'Non-image tag IDs must be rejected without replacing the saved rule.',
    );

    $stage = 'real quick-tag mutation refreshes saved Smart Gallery membership';
    $alphaRule = [
        'version' => 1,
        'root' => [
            'type' => 'group',
            'operator' => 'AND',
            'children' => [
                [
                    'type' => 'condition',
                    'field' => 'gallery',
                    'operator' => 'equals',
                    'value' => $id,
                ],
                [
                    'type' => 'condition',
                    'field' => 'photo_tag',
                    'operator' => 'has_tag',
                    'value' => $tagRows['Scope alpha'],
                ],
            ],
        ],
    ];
    envelope(
        $admin->request(
            '/index.php?page=admin_smart_galleries'
                . '&id=' . $scopeSmartId,
            array_replace($scopeSave, [
                'rules_json' => json_encode(
                    $alphaRule,
                    JSON_THROW_ON_ERROR,
                ),
            ]),
            true,
        ),
        'Save mutable photo-tag Smart Gallery rule',
    );
    $readPhotoTagMembership = static function () use (
        $anonymous,
        $scopeSmartRoute,
    ): array {
        $page = $anonymous->request($scopeSmartRoute);
        $document = new DOMDocument();
        check(
            $page['status'] === 200 && @$document->loadHTML($page['body']),
            'Mutable photo-tag Smart Gallery failed to render.',
        );
        $xpath = new DOMXPath($document);
        $lightbox = $xpath->query('//*[@data-lightbox-config]')->item(0);
        check(
            $lightbox instanceof DOMElement,
            'Mutable Smart Gallery lightbox count is missing.',
        );
        $nodes = $xpath->query(
            '//*[@data-lightbox-image and @data-image-id]',
        );
        $ids = [];
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $ids[] = (int) $node->getAttribute('data-image-id');
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        return [
            'ids' => $ids,
            'total' => (int) $lightbox->getAttribute('data-lightbox-total'),
        ];
    };
    $expectedAlphaIds = [$tagPhotoIds[0], $tagPhotoIds[1]];
    sort($expectedAlphaIds, SORT_NUMERIC);
    $beforeQuickRemove = $readPhotoTagMembership();
    check(
        $beforeQuickRemove['ids'] === $expectedAlphaIds
            && $beforeQuickRemove['total'] === 2,
        'Saved photo_tag rule must initially expose both direct alpha assignments.',
    );
    $quickTagFields = [
        'csrf_token' => $csrf,
        'image_id' => $tagPhotoIds[0],
        'source_gallery_id' => $id,
    ];
    envelope(
        $admin->request(
            '/index.php?page=admin_public_update_image',
            $quickTagFields + [
                'action' => 'quick_tag_remove',
                'tag_id' => $tagRows['Scope alpha'],
            ],
            true,
        ),
        'Remove direct tag through quick photo-tag API',
    );
    $afterQuickRemove = $readPhotoTagMembership();
    check(
        $afterQuickRemove['ids'] === [$tagPhotoIds[1]]
            && $afterQuickRemove['total'] === 1,
        'Quick tag removal must refresh saved rule membership and count.',
    );
    envelope(
        $admin->request(
            '/index.php?page=admin_public_update_image',
            $quickTagFields + [
                'action' => 'quick_tag_remove',
                'tag_id' => $tagRows['Scope alpha'],
            ],
            true,
        ),
        'Repeat absent quick photo-tag removal',
    );
    check(
        $readPhotoTagMembership() === $afterQuickRemove,
        'Repeating removal of an absent direct tag must remain idempotent.',
    );
    envelope(
        $admin->request(
            '/index.php?page=admin_public_update_image',
            $quickTagFields + [
                'action' => 'quick_tag_add',
                'tag_id' => $tagRows['Scope alpha'],
            ],
            true,
        ),
        'Restore direct tag through quick photo-tag API',
    );
    $afterQuickAdd = $readPhotoTagMembership();
    check(
        $afterQuickAdd['ids'] === $expectedAlphaIds
            && $afterQuickAdd['total'] === 2,
        'Quick tag addition must restore saved rule membership and count.',
    );
    $stage = 'shared Smart photo tag capability on legacy storage';
    $scopeAdminRoute = '/index.php?page=admin_smart_galleries';
    $scopeUpdateRoute = $scopeAdminRoute . '&id=' . $scopeSmartId;
    $alphaSave = array_replace($scopeSave, [
        'id' => $scopeSmartId,
        'placement_mode' => 'root',
        'rules_json' => json_encode($alphaRule, JSON_THROW_ON_ERROR),
    ]);
    envelope($admin->request($scopeUpdateRoute, $alphaSave, true), 'List the tagged Smart Gallery at Home');
    $siblingSave = $alphaSave;
    unset($siblingSave['id']);
    $siblingSave['title'] = 'Photo tag scope sibling';
    $siblingSave['slug'] = 'photo-tag-scope-sibling';
    $siblingRule = $alphaRule;
    $siblingRule['root']['children'][1] = [
        'type' => 'condition',
        'field' => 'filename',
        'operator' => 'equals',
        'value' => (string) $image['filename'],
    ];
    $siblingSave['rules_json'] = json_encode($siblingRule, JSON_THROW_ON_ERROR);
    $siblingId = (int) envelope(
        $admin->request($scopeAdminRoute, $siblingSave, true),
        'List an independent non-tag Smart Gallery',
    )['smart_gallery_id'];
    $attachedId = (int) envelope($admin->request($scopeAdminRoute, array_replace($siblingSave, [
        'title' => 'Attached photo tag scope',
        'slug' => 'attached-photo-tag-scope',
        'placement_mode' => 'gallery',
        'rules_json' => $alphaSave['rules_json'],
    ]), true), 'Create a cycle-free photo tag attachment fixture')['smart_gallery_id'];
    $parentId = (int) $seed['root_id'];
    $pdo->prepare(
        'INSERT INTO smart_gallery_placements (smart_gallery_id, gallery_id, created_at) VALUES (?, ?, NOW())',
    )->execute([$attachedId, $parentId]);
    $attachmentParent = row($pdo, 'SELECT folder_path FROM galleries WHERE id = ?', [$parentId]);
    $attachedRoute = '/index.php?page=gallery&gallery_path=' . rawurlencode($attachmentParent['folder_path']);
    $readSmartCards = static function (string $route, array $smartIds) use ($anonymous): array {
        $page = $anonymous->request($route);
        $doc = new DOMDocument();
        $cards = [];
        if ($page['status'] === 200 && @$doc->loadHTML($page['body'])) {
            $xpath = new DOMXPath($doc);
            foreach ($smartIds as $smartId) {
                $card = '//article[@data-smart-gallery-id="' . $smartId . '"]';
                $cards[$smartId] = [
                    'count' => (int) $xpath->evaluate('string(' . $card . '//*[contains(@class,"subgallery-stack-count")])'),
                    'cover' => $xpath->evaluate('string(' . $card . '//img/@src)'),
                ];
            }
        }
        return ['status' => $page['status'], 'cards' => $cards];
    };
    $storedScopeRules = row($pdo, 'SELECT rules_json FROM smart_galleries WHERE id = ?', [$scopeSmartId]);
    $typedCards = $readSmartCards('/', [$scopeSmartId, $siblingId]);
    $typedAttached = $readSmartCards($attachedRoute, [$attachedId]);
    check(
        $typedCards['status'] === 200
            && ($typedCards['cards'][$scopeSmartId]['count'] ?? null) === 2
            && ($typedCards['cards'][$siblingId]['count'] ?? null) === 1
            && ($typedAttached['cards'][$attachedId]['count'] ?? null) === 2,
        'Typed Home must show both Smart cards. Status: ' . $typedCards['status']
            . '. Tagged count: ' . ($typedCards['cards'][$scopeSmartId]['count'] ?? 'missing')
            . '. Sibling count: ' . ($typedCards['cards'][$siblingId]['count'] ?? 'missing')
            . '. Attached count: ' . ($typedAttached['cards'][$attachedId]['count'] ?? 'missing'),
    );
    $indexedPhotos = $pdo->prepare(
        'SELECT DISTINCT item_key FROM gallery_visit_content_members WHERE node_key = ? AND item_key LIKE \'i:%\' ORDER BY item_key',
    );
    $expectedIndexedPhotos = array_map(static fn(int $photoId): string => 'i:' . $photoId, $expectedAlphaIds);
    sort($expectedIndexedPhotos, SORT_STRING);
    $pendingScope = $pdo->prepare('SELECT scope_key FROM gallery_visit_content_pending WHERE scope_key = ?');
    $pdo->exec('ALTER TABLE tags RENAME COLUMN media_type TO fixture_media_type');
    try {
        $legacyPage = $readPhotoTagMembership();
        $legacyCards = $readSmartCards('/', [$scopeSmartId, $siblingId]);
        $legacyAttached = $readSmartCards($attachedRoute, [$attachedId]);
        envelope(
            $admin->request($scopeUpdateRoute, $alphaSave, true),
            'Refresh the full Smart definition on legacy tag storage',
        );
        $indexedPhotos->execute(['s:' . $scopeSmartId]);
        $legacyIndexedPhotos = $indexedPhotos->fetchAll(PDO::FETCH_COLUMN);
        $pendingScope->execute(['s:' . $scopeSmartId]);
        $legacyPending = $pendingScope->fetchColumn() !== false;
    } finally {
        $pdo->exec('ALTER TABLE tags RENAME COLUMN fixture_media_type TO media_type');
    }
    envelope($admin->request($scopeAdminRoute, [
        'csrf_token' => $csrf,
        'action' => 'delete',
        'id' => $attachedId,
    ], true), 'Remove the attached Smart card fixture');
    envelope($admin->request($scopeUpdateRoute, $alphaSave, true), 'Recover the index on typed tag storage');
    $stage = 'transient Smart photo tag schema inspection and recovery';
    // Load the HTTP fixture copy for a service/database check. The override
    // below is process-local and is never presented as an HTTP observation.
    require_once $directory . '/app/bootstrap_full.php';
    check(
        \Gallery\Core\db()->query('SELECT DATABASE()')->fetchColumn() === 'gallery_workflow_' . $token,
        'Smart visit recovery probe connected outside the owned fixture.',
    );
    $indexedPhotos->execute(['s:' . $scopeSmartId]);
    $indexedBeforeUnknown = $indexedPhotos->fetchAll(PDO::FETCH_COLUMN);
    check($indexedBeforeUnknown === $expectedIndexedPhotos, 'Establish a real visit membership baseline.');
    $beforeUnknown = \Gallery\Models\gallery_visit_content_model_state();
    $untaggedRule = $alphaRule;
    $untaggedRule['root']['children'][1] = [
        'type' => 'condition',
        'field' => 'photo_tag',
        'operator' => 'untagged',
    ];
    $untaggedJson = json_encode($untaggedRule, JSON_THROW_ON_ERROR);
    $writeFixtureScopeRules = $pdo->prepare('UPDATE smart_galleries SET rules_json = ? WHERE id = ?');
    \Gallery\Services\schema_inspection_set_query_executor_for_tests(static function (
        string $type,
        string $table,
        string $object,
        ?string $argument = null,
    ): bool {
        if ($type === 'column' && $table === 'tags' && $object === 'media_type') {
            throw new RuntimeException('Photo category inspection fixture failure');
        }
        if ($type === 'column_definition_contains') {
            return \Gallery\Models\schema_inspection_model_column_definition_contains(
                $table, $object, (string) $argument,
            );
        }
        return \Gallery\Models\schema_inspection_model_object_exists($type, $table, $object);
    });
    try {
        check(\Gallery\Services\tag_media_type_schema_state() === 'unknown', 'Install the focused category probe failure.');
        \Gallery\Services\gallery_visit_content_update([], [$scopeSmartId]);
        $unknownVisitState = \Gallery\Models\gallery_visit_content_model_state();
        $indexedPhotos->execute(['s:' . $scopeSmartId]);
        $indexedAfterUnknown = $indexedPhotos->fetchAll(PDO::FETCH_COLUMN);
        $pendingScope->execute(['s:' . $scopeSmartId]);
        $unknownPending = $pendingScope->fetchColumn() !== false;
        $siblingRow = row($pdo, 'SELECT * FROM smart_galleries WHERE id = ?', [$siblingId]);
        $untaggedRow = array_replace(
            row($pdo, 'SELECT * FROM smart_galleries WHERE id = ?', [$scopeSmartId]),
            ['rules_json' => $untaggedJson],
        );
        $unknownCards = \Gallery\Services\smart_gallery_card_summaries([$untaggedRow, $siblingRow], true);
        check(
            ($unknownCards[$scopeSmartId]['valid'] ?? null) === false
                && $unknownCards[$scopeSmartId]['count'] === 0
                && $unknownCards[$scopeSmartId]['cover'] === null
                && ($unknownCards[$siblingId]['valid'] ?? null) === true
                && $unknownCards[$siblingId]['count'] === 1,
            'Unknown untagged rules must refuse the affected card and preserve sibling results.',
        );
        $writeFixtureScopeRules->execute([$untaggedJson, $scopeSmartId]);
        foreach (['changed source' => false, 'direct rebuild' => true] as $case => $rebuild) {
            $refused = false;
            try {
                \Gallery\Services\gallery_visit_content_refresh([$id], [], $rebuild);
            } catch (\Gallery\Services\SmartGalleryPhotoTagSchemaUnavailable) {
                $refused = true;
            }
            $pendingScope->execute(['s:' . $scopeSmartId]);
            check(
                $refused && $pendingScope->fetchColumn() !== false
                    && \Gallery\Models\gallery_visit_content_model_state() === $unknownVisitState,
                'Unknown untagged rules must preserve the visit revision and pending scope during ' . $case,
            );
        }
    } finally {
        $writeFixtureScopeRules->execute([$storedScopeRules['rules_json'], $scopeSmartId]);
        \Gallery\Services\smart_gallery_graph_cache_clear();
        \Gallery\Services\schema_inspection_set_query_executor_for_tests(null);
    }
    \Gallery\Services\gallery_visit_content_update([], []);
    $indexedPhotos->execute(['s:' . $scopeSmartId]);
    $recoveredIndexedPhotos = $indexedPhotos->fetchAll(PDO::FETCH_COLUMN);
    $pendingScope->execute(['s:' . $scopeSmartId]);
    $recoveredPending = $pendingScope->fetchColumn() !== false;
    check(
        $legacyPage === $beforeQuickRemove && $legacyCards === $typedCards && $legacyAttached === $typedAttached
            && $legacyIndexedPhotos === $expectedIndexedPhotos && !$legacyPending
            && row($pdo, 'SELECT rules_json FROM smart_galleries WHERE id = ?', [$scopeSmartId]) === $storedScopeRules
            && $unknownPending && $unknownVisitState['revision'] === $beforeUnknown['revision']
            && $indexedAfterUnknown === $indexedBeforeUnknown
            && !$recoveredPending && $recoveredIndexedPhotos === $expectedIndexedPhotos,
        'Smart photo tag projections or recovery diverged. Legacy Home status: ' . $legacyCards['status']
            . '. Legacy pending: ' . ($legacyPending ? 'yes' : 'no')
            . '. Unknown pending: ' . ($unknownPending ? 'yes' : 'no')
            . '. Unknown retained photos: ' . count($indexedAfterUnknown),
    );
    echo "PASS gallery workflow shared photo tag capability and durable visit recovery\n";
    envelope($admin->request($scopeAdminRoute, [
        'csrf_token' => $csrf,
        'action' => 'delete',
        'id' => $siblingId,
    ], true), 'Remove the independent Smart card fixture');
    envelope(
        $admin->request(
            '/index.php?page=admin_smart_galleries',
            [
                'csrf_token' => $csrf,
                'action' => 'delete',
                'id' => $scopeSmartId,
            ],
            true,
        ),
        'Remove photo-tag scope Smart Gallery',
    );
    echo
        "PASS gallery workflow direct photo-tag scope, typed isolation and legacy behavior\n";

    $stage = 'submitted Smart Gallery ranges and stored v1 compatibility';
    $rangeAdmin = '/index.php?page=admin_smart_galleries&lang=en';
    $rangeJson = static fn(string $field, array $bounds): string => json_encode([
        'version' => 1,
        'root' => [
            'type' => 'condition',
            'field' => $field,
            'operator' => 'between',
            'value' => $bounds,
        ],
    ], JSON_THROW_ON_ERROR);
    $validRange = $rangeJson('width', ['100', '200']);
    $legacyRange = $rangeJson('width', ['100', '']);
    $rangeFields = [
        'csrf_token' => $csrf,
        'action' => 'save',
        'title' => 'Smart range workflow',
        'slug' => 'smart-range-workflow',
        'enabled' => '1',
        'visibility' => 'public',
        'placement_mode' => 'unlisted',
        'rules_json' => $validRange,
    ];
    $rangeId = (int) envelope(
        $admin->request($rangeAdmin, $rangeFields, true), 'Save valid Smart range',
    )['smart_gallery_id'];
    $rangeEditor = $rangeAdmin . '&id=' . $rangeId;
    $rangeDuplicate = static fn(int $smartId): int => (int) envelope(
        $admin->request($rangeAdmin, [
            'csrf_token' => $csrf, 'action' => 'duplicate', 'id' => $smartId,
            'rules_json' => $rangeJson('width', ['999', '']),
        ], true),
        'Duplicate a stored Smart rule',
    )['mutation']['entity_ids'][0];
    $validCopy = $rangeDuplicate($rangeId);
    $setFixtureRange = $pdo->prepare('UPDATE smart_galleries SET rules_json = ? WHERE id = ?');
    $setFixtureRange->execute([$legacyRange, $rangeId]);
    $readRangeDefinition = static fn(int $smartId): array => row(
        $pdo, 'SELECT * FROM smart_galleries WHERE id = ?', [$smartId],
    );
    $storedLegacyRange = $readRangeDefinition($rangeId)['rules_json'];
    $legacyRangeForm = array_replace($rangeFields, [
        'rules_json' => $legacyRange,
        'description' => 'Metadata edit of the same stored range',
    ]);
    $historicIdRoute = '/index.php?page=smart_gallery&slug=smart-range-workflow';
    $legacyPublic = $anonymous->request($historicIdRoute);
    $legacyPreview = $admin->request($rangeEditor, array_replace($legacyRangeForm, ['action' => 'preview']));
    $legacyEdit = $admin->request($rangeEditor, $legacyRangeForm, true);
    $historicCopy = $rangeDuplicate($rangeId);
    $legacyRow = $readRangeDefinition($rangeId);
    $legacyCopyRow = $readRangeDefinition($historicCopy);
    check(
        $legacyPublic['status'] === 200 && $legacyPreview['status'] === 200
            && str_contains($legacyPreview['body'], 'This Smart Gallery currently matches')
            && ($legacyEdit['json']['ok'] ?? null) === true
            && $legacyRow['description'] === $legacyRangeForm['description']
            && $legacyRow['rules_json'] === $storedLegacyRange
            && $legacyCopyRow['rules_json'] === $storedLegacyRange
            && $legacyCopyRow['visibility'] === 'private' && (int) $legacyCopyRow['enabled'] === 0
            && json_decode($readRangeDefinition($validCopy)['rules_json'], true) === json_decode($validRange, true),
        'Stored v1 behavior changed. Public status ' . $legacyPublic['status']
            . ' preview status ' . $legacyPreview['status']
            . ' preview count ' . (str_contains($legacyPreview['body'], 'This Smart Gallery currently matches') ? 'present' : 'absent')
            . ' edit status ' . $legacyEdit['status']
            . ' edited rules ' . ($legacyRow['rules_json'] === $storedLegacyRange ? 'same' : 'changed')
            . ' copied rules ' . ($legacyCopyRow['rules_json'] === $storedLegacyRange ? 'same' : 'changed'),
    );

    $rangeSnapshot = static function () use ($pdo, $rangeId, $readRangeDefinition): array {
        return [
            'definition' => $readRangeDefinition($rangeId),
            'count' => (int) $pdo->query('SELECT COUNT(*) FROM smart_galleries')->fetchColumn(),
            'placements' => $pdo->query('SELECT * FROM smart_gallery_placements ORDER BY smart_gallery_id, gallery_id')->fetchAll(),
            'members' => $pdo->query('SELECT * FROM gallery_visit_content_members ORDER BY node_key, item_key, lane_key')->fetchAll(),
            'pending' => $pdo->query('SELECT scope_key FROM gallery_visit_content_pending ORDER BY scope_key')->fetchAll(),
            'state' => row($pdo, 'SELECT generation, revision, dirty FROM gallery_visit_content_state WHERE id = 1'),
        ];
    };
    $rangeFailures = [];
    foreach ([
        'new blank bound' => [$rangeAdmin, $legacyRange, 'Enter a valid numeric value.'],
        'changed blank bound' => [$rangeEditor, $rangeJson('width', ['200', '']), 'Enter a valid numeric value.'],
        'impossible calendar date' => [$rangeEditor, $rangeJson('capture_date', ['2026-02-30', '2026-03-01']), 'Enter a valid capture date.'],
    ] as $case => [$route, $json, $error]) {
        $beforeRangeRejection = $rangeSnapshot();
        $submission = array_replace($rangeFields, [
            'title' => 'Refused Smart range',
            'rules_json' => $json,
            'id' => $rangeId,
            'preserve_stored_rules' => '1',
        ]);
        $preview = $admin->request($route, array_replace($submission, ['action' => 'preview']));
        $save = $admin->request($route, $submission, true);
        if ($preview['status'] !== 200 || !str_contains($preview['body'], $error)
            || str_contains($preview['body'], 'This Smart Gallery currently matches')
            || $save['status'] !== 422 || ($save['json']['error'] ?? null) !== $error
            || ($save['json']['error_code'] ?? null) !== 'smart_gallery_validation_failed'
            || $rangeSnapshot() !== $beforeRangeRejection) {
            $rangeFailures[] = $case . ' preview ' . $preview['status'] . ' save ' . $save['status'];
        }
    }
    check($rangeFailures === [], 'Range preview or save accepted unsafe input. ' . implode(' and ', $rangeFailures));
    envelope($admin->request($rangeEditor, $rangeFields, true), 'Repair the historical range');
    $repairedRange = $rangeSnapshot();
    $staleRange = $admin->request($rangeEditor, $legacyRangeForm, true);
    check(
        $staleRange['status'] === 422 && $rangeSnapshot() === $repairedRange,
        'A stale legacy submission must not restore an invalid range after repair.',
    );
    foreach ([$rangeId, $validCopy, $historicCopy] as $rangeFixtureId) {
        envelope($admin->request($rangeAdmin, [
            'csrf_token' => $csrf, 'action' => 'delete', 'id' => $rangeFixtureId,
        ], true), 'Remove the Smart range fixture');
    }
    echo "PASS gallery workflow submitted Smart range validation and stored v1 compatibility\n";

    $stage = 'real Smart Gallery source music union';
    // PCM header/sample dimensions and IDs are exact audio-format vectors.
    $audioSamples = str_repeat("\x80", 8);
    $audioBytes =
        'RIFF'
        . pack('V', 36 + strlen($audioSamples))
        . 'WAVEfmt '
        . pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8)
        . 'data'
        . pack('V', strlen($audioSamples))
        . $audioSamples;
    $otherAudio = substr($audioBytes, 0, -1) . "\x81";
    $musicSources = [
        $seed['root_id'] => [[$audioBytes, 'Shared.wav', false]],
        $id => [
            [$audioBytes, 'Renamed.wav', false],
            [$otherAudio, 'Shared.wav', false],
            [substr($audioBytes, 0, -1) . "\x82", 'Hidden.wav', true],
        ],
        $seed['protected_id'] => [
            [substr($audioBytes, 0, -1) . "\x83", 'Denied.wav', false],
        ],
    ];
    $musicFolders = [];
    $musicFiles = [];
    foreach ($musicSources as $sourceId => $originals) {
        $sourceRow = row(
            $pdo,
            'SELECT folder_path FROM galleries WHERE id = ?',
            [$sourceId],
        );
        $musicFolder =
            $directory
            . '/galleries/'
            . $sourceRow['folder_path']
            . '/.gallery-music';
        $musicFolderExists = file_exists($musicFolder)
            || is_link($musicFolder);
        check(
            !is_link($musicFolder)
                && (is_dir($musicFolder)
                    || (!$musicFolderExists && mkdir($musicFolder, 0700))),
            'Smart audio seed requires an owned, non-symlink sidecar directory.',
        );
        $musicLockPath = $musicFolder . '/.lock';
        check(
            !is_link($musicLockPath),
            'Smart audio seed refuses a symlink coordination lock.',
        );
        $musicLock = fopen($musicLockPath, 'c');
        check(
            is_resource($musicLock),
            'Smart audio seed could not open the persistent coordination lock.',
        );
        // Public Smart Gallery reads earlier in this fixture can start attachment
        // reconciliation, which owns this same persistent sidecar lock.
        $musicLockAcquired = flock($musicLock, LOCK_EX);
        if (!$musicLockAcquired) {
            fclose($musicLock);
        }
        check(
            $musicLockAcquired,
            'Smart audio seed could not acquire the coordination lock.',
        );
        try {
            $musicEntries = scandir($musicFolder);
            $existingMusicEntries = is_array($musicEntries)
                ? array_values(array_diff($musicEntries, ['.', '..']))
                : [];
            check(
                is_array($musicEntries)
                    && ($existingMusicEntries === []
                        || $existingMusicEntries === ['.lock'])
                    && is_file($musicLockPath)
                    && !is_link($musicLockPath),
                'Smart audio seed requires no prior media/index payload; '
                    . 'the persistent regular coordination lock may remain.',
            );
            $musicFolders[] = $musicFolder;
            $musicTracks = [];
            foreach ($originals as $position => [$bytes, $name, $hidden]) {
                $trackId = sprintf('%032x', $position + 1);
                $file = $musicFolder . '/' . $trackId . '.bin';
                check(
                    file_put_contents($file, $bytes) === strlen($bytes),
                    'Could not seed exact source audio.',
                );
                $musicFiles[] = $file;
                $musicTracks[] = [
                    'id' => $trackId,
                    'filename' => $name,
                    'title' => $name,
                    'mime' => 'audio/wav',
                    'size' => strlen($bytes),
                    'sha256' => hash('sha256', $bytes),
                    'hidden' => $hidden,
                    'downloadable' => $hidden,
                ];
            }
            $indexFile = $musicFolder . '/index.json';
            file_put_contents($indexFile, json_encode([
                'format' => 'gallery_music_v1',
                'revision' => str_repeat('a', 32),
                'enabled' => false,
                'tracks' => $musicTracks,
            ], JSON_THROW_ON_ERROR));
            $musicFiles[] = $indexFile;
        } finally {
            flock($musicLock, LOCK_UN);
            fclose($musicLock);
        }
    }
    $conditions = [];
    foreach (array_keys($musicSources) as $sourceId) {
        $conditions[] = [
            'type' => 'condition',
            'field' => 'gallery',
            'operator' => 'equals',
            'value' => $sourceId,
        ];
    }
    $smartCreated = envelope(
        $admin->request(
            '/index.php?page=admin_smart_galleries',
            [
                'csrf_token' => $csrf,
                'action' => 'save',
                'title' => 'Smart music workflow',
                'description' => 'A **curated** set with [notes](https://example.test/notes).',
                'slug' => 'smart-music-workflow',
                'enabled' => '1',
                'visibility' => 'public',
                'placement_mode' => 'unlisted',
                'sort_mode' => 'capture_date',
                'sort_direction' => 'desc',
                'rules_json' => json_encode([
                    'version' => 1,
                    'root' => [
                        'type' => 'group',
                        'operator' => 'OR',
                        'children' => $conditions,
                    ],
                ], JSON_THROW_ON_ERROR),
                // One photo per page proves music membership is not page-local.
                'presentation_override_enabled' => '1',
                'presentation_grid_columns' => '1',
                'presentation_grid_rows' => '1',
                'presentation_pagination_enabled' => '1',
                'presentation_lightbox_enabled' => '1',
                'presentation_slideshow_enabled' => '1',
                'presentation_music_enabled' => '1',
                'presentation_map_enabled' => '1',
            ],
            true,
        ),
        'Create Smart music gallery',
    );
    $smartId = (int) $smartCreated['smart_gallery_id'];
    $savedSmart = row(
        $pdo,
        'SELECT presentation_json FROM smart_galleries WHERE id = ?',
        [$smartId],
    );
    check(
        json_decode($savedSmart['presentation_json'], true)['music_enabled']
            === true,
        'Smart music autoplay preference was not persisted.',
    );
    $smartRoute = '/index.php?page=smart_gallery&slug=smart-music-workflow';
    $stage = 'Smart Gallery public audience and secondary responses';
    $protectedSourceId = (int) $seed['protected_id'];
    $publicSourceId = (int) $seed['root_id'];
    $restrictedPhoto = row(
        $pdo,
        'SELECT id, nsfw_enabled, gps_lat, gps_lng FROM images WHERE gallery_id = ? ORDER BY id LIMIT 1',
        [$protectedSourceId],
    );
    $publicPhoto = row(
        $pdo,
        'SELECT id, nsfw_enabled, gps_lat, gps_lng FROM images WHERE gallery_id = ? ORDER BY id LIMIT 1',
        [$publicSourceId],
    );
    $publicPhotoId = (int) $publicPhoto['id'];
    $restrictedPhotoId = (int) $restrictedPhoto['id'];
    $lightboxRoute = '/index.php?page=smart_gallery_lightbox_data&id=' . $smartId;
    $mapRoute = '/index.php?page=smart_gallery_map_data&id=' . $smartId;
    $previewSuffix = '&view_as=anonymous';
    $sourceMapStates = [];
    foreach ([$publicSourceId, $protectedSourceId] as $sourceId) {
        $sourceMapStates[$sourceId] = row(
            $pdo,
            'SELECT gps_map_enabled FROM galleries WHERE id = ?',
            [$sourceId],
        )['gps_map_enabled'];
    }
    $readSmartPage = static function (Http $client, string $query = '') use (
        $smartRoute,
    ): array {
        $response = $client->request($smartRoute . $query);
        $document = new DOMDocument();
        check(
            $response['status'] === 200 && @$document->loadHTML($response['body']),
            'Expected an authorized Smart Gallery document.',
        );
        $xpath = new DOMXPath($document);
        $ids = [];
        foreach ($xpath->query('//*[@data-lightbox-image and @data-image-id]') as $card) {
            $ids[] = (int) $card->getAttribute('data-image-id');
        }
        $sources = [];
        foreach ($xpath->query('//a[contains(@class,"smart-gallery-source-filter-chip")]') as $chip) {
            parse_str((string) parse_url($chip->getAttribute('href'), PHP_URL_QUERY), $params);
            $count = $chip->getElementsByTagName('strong')->item(0);
            $sources[(int) ($params['source_gallery_id'] ?? 0)] = (int) $count?->textContent;
        }
        $configuration = $xpath->query('//*[@data-lightbox-config]')->item(0);
        return [
            'ids' => $ids,
            'total' => (int) $configuration?->getAttribute('data-lightbox-total'),
            'sources' => $sources,
        ];
    };
    try {
        $pdo->prepare(
            'UPDATE galleries SET gps_map_enabled = 1 WHERE id IN (?, ?)',
        )->execute([$publicSourceId, $protectedSourceId]);
        $pdo->prepare(
            'UPDATE images SET gps_lat = 50, gps_lng = 14 WHERE id IN (?, ?)',
        )->execute([$publicPhotoId, $restrictedPhotoId]);
        // The Smart Gallery owns its viewer modes across every physical source.
        $smartCaptionDefaults = ['fullscreen' => true, 'font' => 'serif'];
        $smartPresentation = json_decode($savedSmart['presentation_json'], true, flags: JSON_THROW_ON_ERROR);
        $smartPresentation['description_overlay'] = ['version' => 1] + $smartCaptionDefaults;
        $pdo->prepare('UPDATE smart_galleries SET presentation_json = ? WHERE id = ?')
            ->execute([json_encode($smartPresentation, JSON_THROW_ON_ERROR), $smartId]);
        // Use the ordinary Admin response as a positive control before
        // evaluating anonymous output in independent and shared Admin sessions.
        foreach ([
            $lightboxRoute => 'items',
            $mapRoute => 'points',
        ] as $route => $field) {
            $authorized = $admin->request($route);
            $authorizedItems = $authorized['json'][$field] ?? [];
            check(
                $authorized['status'] === 200
                    && in_array($publicPhotoId, array_column($authorizedItems, 'id'), true)
                    && in_array($restrictedPhotoId, array_column($authorizedItems, 'id'), true),
                'Ordinary Admin did not retain both permitted Smart source records.',
            );
            foreach ([
                $admin->request($route . $previewSuffix),
                $anonymous->request($route),
            ] as $visitorResponse) {
                $visitorItems = $visitorResponse['json'][$field] ?? [];
                $visitorIds = array_column($visitorItems, 'id');
                check(
                    $visitorResponse['status'] === 200
                        && in_array($publicPhotoId, $visitorIds, true)
                        && !in_array($restrictedPhotoId, $visitorIds, true)
                        && str_contains(
                            strtolower($visitorResponse['headers']['cache-control'] ?? ''),
                            'no-store',
                        ),
                    'Smart secondary response retained protected source metadata or cache authority.',
                );
                foreach ($visitorItems as $item) {
                    check(
                        !isset($item['description_edit_url'])
                            && empty($item['quick_tag_enabled'])
                            && empty($item['quick_photo_tags']),
                        'Smart visitor metadata included Admin editor configuration.',
                    );
                }
                if ($field === 'items') {
                    $publicItem = array_column($visitorItems, null, 'id')[$publicPhotoId];
                    check(
                        ($visitorResponse['json']['description_overlay_defaults'] ?? null) === $smartCaptionDefaults
                            && ($publicItem['source_gallery_id'] ?? null) === $publicSourceId
                            && ($publicItem['map_location']['lat'] ?? null) === 50
                            && !array_key_exists('description_overlay', $publicItem),
                        'The Smart window must share virtual caption settings and retain the authorized physical location.',
                    );
                }
            }
        }
        $previewPage = $admin->request($smartRoute . $previewSuffix);
        $previewDom = new DOMDocument();
        check(
            $previewPage['status'] === 200
                && @$previewDom->loadHTML($previewPage['body'])
                && !str_contains($previewPage['body'], 'Denied.wav'),
            'Smart anonymous-preview page retained protected attachment metadata.',
        );
        $previewXPath = new DOMXPath($previewDom);
        $lazyConfig = $previewXPath->query('//*[@data-lightbox-endpoint]')->item(0);
        check(
            $lazyConfig instanceof DOMElement
                && str_contains($lazyConfig->getAttribute('data-lightbox-endpoint'), 'view_as=anonymous')
                && str_contains($lazyConfig->getAttribute('data-lightbox-gallery-map-url'), 'view_as=anonymous')
                && json_decode($lazyConfig->getAttribute('data-description-overlay-defaults'), true) === $smartCaptionDefaults
                && $previewXPath->query('//*[@data-lightbox-image]/div[@class="public-photo-action-row"]')->length === 0,
            'Smart lazy requests must retain the anonymous-preview audience.',
        );
        check(
            $admin->request(
                $smartRoute . $previewSuffix . '&source_gallery_id=' . $protectedSourceId,
            )['status'] === 404,
            'Explicit source selection must not bypass the preview visitor grant.',
        );

        $readOrder = $pdo->prepare(
            "SELECT id, gallery_id FROM images WHERE gallery_id IN (?, ?)
              AND visibility = 'public' AND nsfw_enabled = 0
              ORDER BY exif_taken_at DESC, id DESC",
        );
        $readOrder->execute([$publicSourceId, $id]);
        $expectedCards = $readOrder->fetchAll(PDO::FETCH_ASSOC);
        $expectedIds = array_map('intval', array_column($expectedCards, 'id'));
        $sourceCounts = array_count_values(array_map(
            'intval', array_column($expectedCards, 'gallery_id'),
        ));
        $total = count($expectedIds);
        $firstPage = $readSmartPage($anonymous);
        check(
            $total >= 3 && $firstPage['total'] === $total
                && $firstPage['sources'] == [0 => $total] + $sourceCounts,
            'Visitor count and grouped sources must exclude the password-gated source.',
        );
        foreach ([
            '' => $expectedIds[0],
            '&photo_page=2' => $expectedIds[1],
            '&photo_page=' . $total => $expectedIds[$total - 1],
            '&photo_page=' . PHP_INT_MAX => $expectedIds[$total - 1],
            '&photo_page=invalid' => $expectedIds[0],
            '&source_gallery_id=invalid' => $expectedIds[0],
        ] as $query => $expectedId) {
            $result = $readSmartPage($anonymous, $query);
            check(
                $result['ids'] === [$expectedId]
                    && $result['total'] === $total
                    && $result['sources'] === $firstPage['sources'],
                'Smart Gallery pagination must preserve stable order, count and source summary.',
            );
        }
        $filteredPage = $readSmartPage($anonymous, '&source_gallery_id=' . $publicSourceId);
        $expectedFiltered = array_values(array_filter(
            $expectedCards,
            static fn(array $image): bool => (int) $image['gallery_id'] === $publicSourceId,
        ));
        check(
            $filteredPage['ids'] === [(int) $expectedFiltered[0]['id']]
                && $filteredPage['total'] === count($expectedFiltered)
                && $filteredPage['sources'] === $firstPage['sources'],
            'Selecting a source must narrow only the image count and page.',
        );
        $missingSource = (int) $pdo->query('SELECT MAX(id) FROM galleries')->fetchColumn() + 1;
        check(
            $anonymous->request($smartRoute . '&source_gallery_id=' . $missingSource)['status'] === 404
                && $anonymous->request($smartRoute . '&source_gallery_id=' . $protectedSourceId)['status'] === 404
                && $readSmartPage($admin, $previewSuffix) === $firstPage
                && isset($readSmartPage($admin)['sources'][$protectedSourceId]),
            'Independent and same-cookie preview audiences must retain their own source authorization.',
        );

        $protectedState = row(
            $pdo,
            'SELECT slug, access_password_hash FROM galleries WHERE id = ?',
            [$protectedSourceId],
        );
        $passwordUpdate = $pdo->prepare('UPDATE galleries SET access_password_hash = ? WHERE id = ?');
        $photoTitle = row($pdo, 'SELECT title FROM images WHERE id = ?', [$restrictedPhotoId]);
        $publicPhotoTitle = row($pdo, 'SELECT title FROM images WHERE id = ?', [$publicPhotoId]);
        $photoTitleUpdate = $pdo->prepare('UPDATE images SET title = ? WHERE id = ?');
        try {
            $searchTitle = 'fixture-search-password-source';
            $photoTitleUpdate->execute([$searchTitle, $restrictedPhotoId]);
            $photoTitleUpdate->execute([$searchTitle, $publicPhotoId]);
            $searchRoute = '/index.php?page=public_search&q=' . rawurlencode($searchTitle);
            $searchPhotoKey = 'photo:' . $restrictedPhotoId;
            $password = 'read-scope-fixture-only';
            $passwordUpdate->execute([password_hash($password, PASSWORD_DEFAULT), $protectedSourceId]);
            $visitor = new Http($origin);
            $gate = '/index.php?page=gallery&slug=' . rawurlencode($protectedState['slug']);
            $submitAccess = [
                'csrf_token' => $visitor->token($gate),
                'gallery_id' => $protectedSourceId,
                'requirement_id' => $protectedSourceId,
            ];
            $selection = '&source_gallery_id=' . $protectedSourceId;
            $mediaRoute = '/index.php?page=media&id=' . $restrictedPhotoId;
            $visitor->request('/index.php?page=gallery_access', $submitAccess + ['gallery_password' => 'incorrect']);
            check(
                $visitor->request($smartRoute . $selection)['status'] === 404
                    && $visitor->request($mediaRoute)['status'] === 404,
                'A rejected password must grant neither a Smart scope nor direct media.',
            );
            $granted = $visitor->request(
                '/index.php?page=gallery_access',
                $submitAccess + ['gallery_password' => $password],
            );
            $protectedPage = $readSmartPage($visitor, $selection);
            $grantedSearch = $visitor->request($searchRoute);
            $deniedSearch = $anonymous->request($searchRoute);
            $adminSearch = $admin->request($searchRoute);
            $previewSearch = $admin->request($searchRoute . $previewSuffix
                . '&context_only=1&gallery_id=' . $protectedSourceId);
            check(
                $adminSearch['status'] === 200
                    && isset($adminSearch['json']['save_smart_gallery_url'], $adminSearch['json']['save_smart_gallery_label'])
                    && in_array($searchPhotoKey, array_column($adminSearch['json']['results'], 'key'), true)
                    && $previewSearch['status'] === 200
                    && !isset($previewSearch['json']['save_smart_gallery_url'])
                    && !isset($previewSearch['json']['save_smart_gallery_label'])
                    && !in_array($searchPhotoKey, array_column($previewSearch['json']['results'], 'key'), true)
                    && in_array('photo:' . $publicPhotoId, array_column($previewSearch['json']['results'], 'key'), true),
                'Admin search retains its action while anonymous preview drops the inaccessible branch, protected result and action.',
            );
            check(
                $grantedSearch['status'] === 200
                    && in_array($searchPhotoKey, array_column($grantedSearch['json']['results'], 'key'), true)
                    && $deniedSearch['status'] === 200
                    && !in_array($searchPhotoKey, array_column($deniedSearch['json']['results'], 'key'), true),
                'Compatibility search must apply the canonical password grant to the photo source.',
            );
            check(
                $granted['status'] === 302
                    && $protectedPage['total'] > 0
                    && $protectedPage['total'] === $protectedPage['sources'][$protectedSourceId]
                    && $visitor->request($mediaRoute)['status'] === 200
                    && $anonymous->request($mediaRoute)['status'] === 404,
                'The password grant must be scoped to its visitor, including separate media authorization.',
            );
        } finally {
            $photoTitleUpdate->execute([$photoTitle['title'], $restrictedPhotoId]);
            $photoTitleUpdate->execute([$publicPhotoTitle['title'], $publicPhotoId]);
            $passwordUpdate->execute([$protectedState['access_password_hash'], $protectedSourceId]);
        }

        $listingState = row(
            $pdo, 'SELECT access_listing, visibility FROM galleries WHERE id = ?', [$id],
        );
        $listingUpdate = $pdo->prepare('UPDATE galleries SET access_listing = ?, visibility = ? WHERE id = ?');
        $rulesBefore = row($pdo, 'SELECT rules_json FROM smart_galleries WHERE id = ?', [$smartId]);
        $updateRules = $pdo->prepare('UPDATE smart_galleries SET rules_json = ? WHERE id = ?');
        try {
            foreach ([['unlisted', 'public'], ['listed', 'private']] as [$listing, $visibility]) {
                $listingUpdate->execute([$listing, $visibility, $id]);
                check(
                    !isset($readSmartPage($anonymous)['sources'][$id])
                        && !isset($readSmartPage($admin)['sources'][$id])
                        && $admin->request($smartRoute . '&source_gallery_id=' . $id)['status'] === 404,
                    'Changing a source policy must immediately remove it from both Smart summaries and filtered pages.',
                );
            }
            $updateRules->execute([json_encode([
                'version' => 1,
                'root' => ['type' => 'condition', 'field' => 'gallery', 'operator' => 'equals', 'value' => $id],
            ], JSON_THROW_ON_ERROR), $smartId]);
            check(
                $readSmartPage($anonymous) === ['ids' => [], 'total' => 0, 'sources' => []],
                'A fresh read after a rule change must correctly show an empty gallery.',
            );
        } finally {
            $updateRules->execute([$rulesBefore['rules_json'], $smartId]);
            $listingUpdate->execute([$listingState['access_listing'], $listingState['visibility'], $id]);
        }

        $pdo->prepare(
            'UPDATE images SET nsfw_enabled = 1 WHERE id = ?',
        )->execute([$publicPhotoId]);
        check(
            $readSmartPage($anonymous)['total'] === $total - 1
                && $readSmartPage($admin, $previewSuffix)['total'] === $total - 1
                && $readSmartPage($admin)['sources'][$publicSourceId] === $sourceCounts[$publicSourceId],
            'The immediate public count and grouped summary must follow the current NSFW policy.',
        );
        $ageVisitor = new Http($origin);
        $ageGate = '/index.php?page=media&id=' . $publicPhotoId;
        $ageGrant = $ageVisitor->request('/index.php?page=gallery_access', [
            'csrf_token' => $ageVisitor->token($gate),
            'gallery_id' => $publicSourceId,
            'image_id' => $publicPhotoId,
            'access_action' => 'confirm_nsfw_age',
            'adult_confirmed' => '1',
        ]);
        check(
            $ageGrant['status'] === 302
                && $readSmartPage($ageVisitor)['total'] === $total
                && $ageVisitor->request($ageGate)['status'] === 200,
            'The visitor NSFW grant must apply to a new page read and to independently authorized media.',
        );
        foreach ([$lightboxRoute => 'items', $mapRoute => 'points'] as $route => $field) {
            $authorized = $admin->request($route);
            $preview = $admin->request($route . $previewSuffix);
            check(
                $authorized['status'] === 200
                    && $preview['status'] === 200
                    && in_array($publicPhotoId, array_column($authorized['json'][$field], 'id'), true)
                    && !in_array($publicPhotoId, array_column($preview['json'][$field], 'id'), true),
                'Smart anonymous preview must enforce NSFW authorization independently of Admin identity.',
            );
        }
        $restrictedTag = 'fixture-nsfw-photo-discovery';
        $pdo->prepare(
            'INSERT INTO tags (name, slug, media_type, created_at, updated_at) VALUES (?, ?, ?, NOW(), NOW())',
        )->execute([$restrictedTag, $restrictedTag, 'image']);
        $restrictedTagId = (int) $pdo->lastInsertId();
        try {
            $pdo->prepare(
                'INSERT INTO image_tags (image_id, tag_id) VALUES (?, ?)',
            )->execute([$publicPhotoId, $restrictedTagId]);
            $tagRoute = '/index.php?page=tag&slug=' . $restrictedTag;
            $searchRoute = '/index.php?page=public_search&q=' . $restrictedTag;
            $adminSearch = $admin->request($searchRoute);
            check(
                $admin->request($tagRoute)['status'] === 200
                    && $adminSearch['status'] === 200
                    && $adminSearch['json']['results'] !== [],
                'Ordinary Admin must retain discoverability of authorized NSFW metadata.',
            );
            foreach ([
                [$anonymous, ''],
                [$admin, $previewSuffix],
            ] as [$client, $suffix]) {
                $visitorSearch = $client->request($searchRoute . $suffix);
                check(
                    $client->request($tagRoute . $suffix)['status'] === 404
                        && $visitorSearch['status'] === 200
                        && $visitorSearch['json']['results'] === [],
                    'Tag and compatibility search must not disclose a restricted photo association.',
                );
            }
        } finally {
            $pdo->prepare('DELETE FROM image_tags WHERE tag_id = ?')
                ->execute([$restrictedTagId]);
            $pdo->prepare('DELETE FROM tags WHERE id = ?')
                ->execute([$restrictedTagId]);
        }
    } finally {
        $pdo->prepare('UPDATE smart_galleries SET presentation_json = ? WHERE id = ?')
            ->execute([$savedSmart['presentation_json'], $smartId]);
        foreach ($sourceMapStates as $sourceId => $previousMapState) {
            $pdo->prepare(
                'UPDATE galleries SET gps_map_enabled = ? WHERE id = ?',
            )->execute([$previousMapState, $sourceId]);
        }
        foreach ([$publicPhoto, $restrictedPhoto] as $photoState) {
            $pdo->prepare(
                'UPDATE images SET nsfw_enabled = ?, gps_lat = ?, gps_lng = ? WHERE id = ?',
            )->execute([
                $photoState['nsfw_enabled'],
                $photoState['gps_lat'],
                $photoState['gps_lng'],
                $photoState['id'],
            ]);
        }
    }
    echo "PASS Smart Gallery public audience, source filtering and secondary responses\n";

    $sourceAudioUrl = '';
    foreach (['', '&photo_page=2', '&source_gallery_id=' . $id] as $view) {
        $smartPage = $anonymous->request($smartRoute . $view . '&lang=cs');
        check(
            $smartPage['status'] === 200,
            'Real runtime Smart music page did not render.',
        );
        $document = new DOMDocument();
        check(
            @$document->loadHTML($smartPage['body']),
            'Smart music page HTML cannot be parsed.',
        );
        $xpath = new DOMXPath($document);
        check(
            $xpath->query(
                '//section[contains(@class,"hero")]'
                    . '//div[@data-gallery-attachment-applets]',
            )->length === 1
                && $xpath->query('//*[@data-music-duration-total]')->length
                    === 1,
            'Smart hero must use the shared responsive music summary applet.',
        );
        $launchers = $xpath->query('//a[@data-gallery-presentation-start]');
        $share = $xpath->query('//*[@data-presentation-url]');
        check(
            $launchers->length === 1 && $share->length === 1,
            'Smart gallery is missing its presentation launcher/share applet.',
        );
        $launchUrl = $launchers->item(0)->getAttribute('href');
        parse_str((string) parse_url($launchUrl, PHP_URL_QUERY), $launchQuery);
        check(
            $launchQuery['lang'] === 'cs'
                && $launchQuery['presentation'] === '1'
                && $launchQuery['autoplay'] === '1'
                && $launchQuery['presentation_music'] === '1'
                && $launchQuery['presentation_fullscreen'] === '1'
                && $launchQuery['presentation_interval'] === 'medium'
                && $launchQuery['presentation_transition'] === 'medium'
                && !isset($launchQuery['photo_page'])
                && (int) ($launchQuery['source_gallery_id'] ?? 0)
                    === (str_contains($view, 'source_gallery_id') ? $id : 0)
                && $share->item(0)->getAttribute('data-presentation-url')
                    === $launchUrl,
            'Smart share must snapshot playback, locale and selected source only.',
        );
        check(
            $anonymous->request($launchUrl)['status'] === 200,
            'Fresh anonymous Smart presentation link was rejected.',
        );
        if ($view === '') {
            foreach ([
                '/smart/smart-music-workflow?unexpected=1',
                '/smart/smart-music-workflow?presentation=1&presentation=1',
                '/smart/smart-music-workflow?presentation_music[]=1',
                '/smart/smart-music-workflow?source_gallery_id=-1',
                '//example.invalid/smart/smart-music-workflow?presentation=1',
            ] as $unsafeRoute) {
                $refused = false;
                try {
                    $anonymous->request($unsafeRoute);
                } catch (RuntimeException $error) {
                    $refused = str_contains(
                        $error->getMessage(),
                        'supported same-origin application route',
                    );
                }
                check(
                    $refused,
                    'Smart-link transport accepted an unsafe route.',
                );
            }
        }
        $scripts = $xpath->query('//script[@data-gallery-music-playlist]');
        check(
            $scripts->length === 1,
            'Smart page must own one merged playlist.',
        );
        $playlist = json_decode(
            $scripts->item(0)->textContent,
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        check(
            $playlist['galleryId'] === -$smartId
                && $playlist['enabled']
                && count($playlist['tracks']) === 2,
            'Pagination/filtering lost source music, visibility or deduplication.',
        );
        $actualHashes = [];
        foreach ($playlist['tracks'] as $track) {
            $audio = $anonymous->request($track['url']);
            check(
                $audio['status'] === 200,
                'Merged source audio failed its real protected delivery route.',
            );
            $actualHashes[] = hash('sha256', $audio['body']);
            parse_str(
                (string) parse_url($track['url'], PHP_URL_QUERY),
                $params,
            );
            if ((int) $params['id'] === $id)
                $sourceAudioUrl = $track['url'];
        }
        sort($actualHashes);
        $expectedHashes = [
            hash('sha256', $audioBytes),
            hash('sha256', $otherAudio),
        ];
        sort($expectedHashes);
        check(
            $actualHashes === $expectedHashes,
            'Hidden/protected audio leaked or renamed bytes were not deduplicated.',
        );
    }
    check(
        $sourceAudioUrl !== '',
        'Missing independently addressable source audio.',
    );
    $pdo->prepare('UPDATE galleries SET visibility = ? WHERE id = ?')
        ->execute(['private', $id]);
    check(
        $anonymous->request($sourceAudioUrl)['status'] === 404,
        'Old merged audio URL bypassed a revoked source-gallery grant.',
    );
    $afterRevocation = $anonymous->request($smartRoute);
    check(
        $afterRevocation['status'] === 200
            && !str_contains($afterRevocation['body'], 'Renamed.wav')
            && !str_contains($afterRevocation['body'], 'Hidden.wav')
            && !str_contains($afterRevocation['body'], 'Denied.wav'),
        'Smart presentation retained inaccessible source metadata.',
    );
    $pdo->prepare('UPDATE galleries SET visibility = ? WHERE id = ?')
        ->execute(['public', $id]);

    $stage = 'Admin media capability switches and physical storage totals';
    $mediaPdfBytes = galleryWorkflowOfpFixturePdf();
    $fragmentedId = galleryWorkflowFragmentedPdf($admin, $anonymous, $csrf, $id, $directory, $mediaPdfBytes);
    $fragmentedPath = $folder . '/.gallery-pdf-documents/' . $fragmentedId . '.pdf';
    check(hash_file('sha256', $fragmentedPath) === hash('sha256', $mediaPdfBytes), 'Persisted multipart original digest matches.');
    envelope($admin->request('/index.php?page=admin_edit_gallery&id=' . $id, [
        'csrf_token' => $csrf,
        'id' => $id,
        'pdf_action' => 'delete',
        'document_id' => $fragmentedId,
        'confirmed' => '1',
    ], true), 'Remove verified disposable original');
    $mediaPdfSource = $directory . '/admin-attachment.pdf';
    file_put_contents($mediaPdfSource, $mediaPdfBytes);
    $mediaEditRoute = '/index.php?page=admin_edit_gallery&id=' . $id;
    $mediaPdfUploadRoute = $mediaEditRoute . '&original_pdf_upload=1';
    $mediaPdfUpload = [
        'csrf_token' => $csrf,
        'id' => $id,
        'pdf_action' => 'upload',
        'pdf_upload_key' => bin2hex(random_bytes(32)),
        'pdf_title' => 'Stored attachment',
        'pdf_file' => new CURLFile(
            $mediaPdfSource,
            'application/pdf',
            'Stored.pdf',
        ),
    ];
    $mediaDocument = envelope($admin->request(
        $mediaPdfUploadRoute,
        $mediaPdfUpload,
        true,
    ), 'Upload independent media PDF');
    $mediaDocumentId = $mediaDocument['document_id'];
    $mediaPdfReplay = envelope($admin->request($mediaPdfUploadRoute, $mediaPdfUpload, true), 'Replay independent media PDF');
    check($mediaPdfReplay['document_id'] === $mediaDocumentId, 'Ordinary browser PDF retries retain the original document ID.');
    $mediaPdfRoute =
        '/index.php?page=gallery_ofp_pdf&id='
        . $id
        . '&document='
        . $mediaDocumentId;
    $mediaOriginalPath =
        $folder
        . '/.gallery-pdf-documents/'
        . $mediaDocumentId
        . '.pdf';
    file_put_contents($folder . '/simbrief-ofp.pdf', $mediaPdfBytes);
    file_put_contents($folder . '/simbrief-ofp-manifest.json', json_encode([
        'format' => 'php_gallery_simbrief_ofp_manifest_v1',
        'ofp_pdf_file' => 'simbrief-ofp.pdf',
    ], JSON_THROW_ON_ERROR));
    $stage = 'Smart PDF applets, protected originals and presentation sharing';
    foreach (['', '&photo_page=2', '&source_gallery_id=' . $id] as $view) {
        $smartPdfPage = $anonymous->request($smartRoute . $view);
        $smartPdfDom = new DOMDocument();
        check(
            $smartPdfPage['status'] === 200
                && @$smartPdfDom->loadHTML($smartPdfPage['body']),
            'Smart PDF hero did not render through the production runtime.',
        );
        $smartPdfXpath = new DOMXPath($smartPdfDom);
        $pdfCount = $smartPdfXpath->query(
            '//*[@data-gallery-pdf-documents]//a[@data-pdf-title-link]',
        )->length;
        $pdfComment = 'PDF documents: ' . $pdfCount
            . ($pdfCount === 1 ? ' document' : ' documents');
        check(
            $smartPdfXpath->query(
                '//*[@data-gallery-attachment-applets]/comment()[normalize-space(.)="'
                    . $pdfComment . '"]',
            )->length === 1
                && $smartPdfXpath->query('//head/meta[@name="description"]')
                    ->item(0)?->getAttribute('content') === 'A curated set with notes.',
            'Smart PDF counts and the landing-page description must reflect the authorized response.',
        );
        check(
            $smartPdfXpath->query(
                '//section[contains(@class,"hero")]//div[@data-gallery-attachment-applets]'
                    . '/section[@data-gallery-pdf-documents]',
            )->length === 1
                && $smartPdfXpath->query('//*[@data-pdf-page-total]')->length
                    === 1
                && str_contains($smartPdfPage['body'], 'Stored attachment')
                && $smartPdfXpath->query(
                    '//section[@data-gallery-pdf-documents]//a[@data-pdf-title-link]'
                        . '[normalize-space(.)="simbrief-ofp.pdf"]',
                )->length === 1,
            'Pagination/filtering lost source PDF summaries or the OFP.',
        );
        foreach ($smartPdfXpath->query(
            '//section[@data-gallery-pdf-documents]//a[@data-simbrief-ofp-open]',
        ) as $pdfLink) {
            $pdfOriginal = $anonymous->request($pdfLink->getAttribute('href'));
            check(
                $pdfOriginal['status'] === 200
                    && str_starts_with($pdfOriginal['body'], '%PDF-'),
                'Smart PDF link did not retain protected physical delivery.',
            );
        }
        check(
            $smartPdfXpath->query(
                '//section[@data-gallery-pdf-documents]//form',
            )->length === 0,
            'Smart PDF aggregate exposed physical mutation controls.',
        );
    }
    foreach (['1', '0'] as $hidden) {
        envelope(
            $admin->request(
                $mediaEditRoute,
                [
                    'csrf_token' => $csrf,
                    'id' => $id,
                    'pdf_action' => 'visibility',
                    'document_id' => $mediaDocumentId,
                    'hidden' => $hidden,
                ],
                true,
            ),
            'Toggle source PDF visibility',
        );
        foreach ([$anonymous, $admin] as $audience) {
            $smartPdfPage = $audience->request($smartRoute);
            check(
                $smartPdfPage['status'] === 200
                    && str_contains($smartPdfPage['body'], 'Stored attachment')
                        === ($hidden === '0'),
                'Smart public discovery leaked hidden PDFs to an audience.',
            );
        }
        check(
            $anonymous->request($mediaPdfRoute)['status']
                === ($hidden === '1' ? 404 : 200),
            'Physical PDF delivery ignored visibility after Smart discovery.',
        );
    }
    $pdo->prepare('UPDATE galleries SET visibility = ? WHERE id = ?')
        ->execute(['private', $id]);
    check(
        $anonymous->request($mediaPdfRoute)['status'] === 404
            && !str_contains(
                $anonymous->request($smartRoute)['body'],
                'Stored attachment',
            ),
        'Smart PDF metadata or original survived source-access revocation.',
    );
    $pdo->prepare('UPDATE galleries SET visibility = ? WHERE id = ?')
        ->execute(['public', $id]);
    $mediaMusicSettings = envelope(
        $admin->request(
            $mediaEditRoute,
            [
                'csrf_token' => $csrf,
                'id' => $id,
                'music_action' => 'settings',
                'music_revision' => str_repeat('a', 32),
                'music_enabled' => '1',
            ],
            true,
        ),
        'Persist source music preference',
    );
    $musicFiles[] = $folder . '/.gallery-music/.lock';
    $mediaStoredHashes = [];
    foreach (array_merge($musicFiles, [
        $mediaOriginalPath,
        $folder . '/.gallery-pdf-documents/index.json',
        $folder . '/simbrief-ofp.pdf',
    ]) as $mediaPath) {
        $mediaStoredHashes[$mediaPath] = hash_file('sha256', $mediaPath);
    }

    $mediaFeatures = $admin->request('/index.php?page=admin_features');
    $mediaDocumentDom = new DOMDocument();
    check(
        $mediaFeatures['status'] === 200
            && @$mediaDocumentDom->loadHTML($mediaFeatures['body']),
        'Canonical Admin Features did not render.',
    );
    $mediaFeatureXpath = new DOMXPath($mediaDocumentDom);
    $mediaRegistryRevision = $mediaFeatureXpath
        ->query(
            '//input[@name="feature_registry_revision"]',
        )
        ->item(0)
        ->getAttribute('value');
    $mediaEnabledKeys = [];
    foreach ($mediaFeatureXpath->query(
        '//input[@name="enabled_features[]"][@checked]',
    ) as $mediaCheckbox) {
        $mediaEnabledKeys[] = $mediaCheckbox->getAttribute('value');
    }
    check(
        in_array('gallery_pdf_documents', $mediaEnabledKeys, true)
            && in_array('gallery_music', $mediaEnabledKeys, true),
        'New and upgraded installations must initially expose both media types.',
    );
    $featurePatchFields = [
        'csrf_token' => $csrf,
        'feature_registry_revision' => $mediaRegistryRevision,
        'feature_changes[downloads]' => '0',
    ];
    check(
        $anonymous->request('/index.php?page=admin_features', $featurePatchFields, true)['status'] === 401,
        'Anonymous feature autosave must be refused.',
    );
    check(
        $admin->request('/index.php?page=admin_features', array_replace(
            $featurePatchFields,
            ['csrf_token' => 'invalid'],
        ), true)['status'] === 400,
        'Feature autosave must verify CSRF.',
    );
    $featurePatchResponse = $admin->request(
        '/index.php?page=admin_features', $featurePatchFields, true,
    );
    check(
        $featurePatchResponse['status'] === 200
            && ($featurePatchResponse['json']['ok'] ?? false) === true
            && str_contains($featurePatchResponse['json']['groups_html'] ?? '', 'data-feature-row="downloads"')
            && ($featurePatchResponse['json']['registry_revision'] ?? '') === $mediaRegistryRevision,
        'Scoped feature autosave must return authoritative health without redirecting.',
    );
    $featurePassiveRead = $admin->request('/index.php?page=admin_features', null, true);
    check(
        $featurePassiveRead['status'] === 200
            && $featurePassiveRead['json']['groups_html'] === $featurePatchResponse['json']['groups_html'],
        'Passive recovery must read the exact committed feature state.',
    );
    $featureStaleResponse = $admin->request('/index.php?page=admin_features', array_replace(
        $featurePatchFields,
        ['feature_registry_revision' => 'stale', 'feature_changes[downloads]' => '1'],
    ), true);
    check(
        $featureStaleResponse['status'] === 409
            && ($featureStaleResponse['json']['ok'] ?? true) === false
            && $featureStaleResponse['json']['groups_html'] === $featurePatchResponse['json']['groups_html'],
        'Stale autosave must return unchanged authoritative state with a failure status.',
    );
    $featureRestoreResponse = $admin->request('/index.php?page=admin_features', array_replace(
        $featurePatchFields,
        ['feature_changes[downloads]' => in_array('downloads', $mediaEnabledKeys, true) ? '1' : '0'],
    ), true);
    check($featureRestoreResponse['status'] === 200, 'Restore the fixture download preference.');

    $mediaSetCapabilities = static function (
        bool $pdfEnabled,
        bool $musicEnabled,
    ) use ($admin, $csrf, $mediaRegistryRevision, $mediaEnabledKeys): void {
        $enabled = array_values(array_diff($mediaEnabledKeys, [
            'gallery_pdf_documents',
            'gallery_music',
        ]));
        if ($pdfEnabled)
            $enabled[] = 'gallery_pdf_documents';
        if ($musicEnabled)
            $enabled[] = 'gallery_music';
        $response = $admin->request('/index.php?page=admin_features', [
            'csrf_token' => $csrf,
            'feature_registry_revision' => $mediaRegistryRevision,
            'enabled_features' => $enabled,
        ]);
        check(
            $response['status'] === 302,
            'Media masters must save through the canonical Features form.',
        );
    };
    $mediaGalleryRoute =
        '/index.php?page=gallery&gallery_path='
        . rawurlencode($gallery['folder_path']);
    $stage = 'physical gallery presentation preferences';
    $presentationBefore = row(
        $pdo,
        'SELECT * FROM galleries WHERE id = ?',
        [$id],
    );
    $presentationEdit = [
        'csrf_token' => $csrf,
        'id' => $id,
        'title' => $presentationBefore['title'],
        'description' => $presentationBefore['description'],
        'parent_id' => $presentationBefore['parent_id'] ?? 0,
        'slug' => $presentationBefore['slug'],
        'visibility' => 'public',
        'folder_name' => basename($presentationBefore['folder_path']),
        'edit_revision' => (string) $presentationBefore['edit_revision'],
        'gallery_presentation_present' => '1',
        'gallery_presentation_enabled' => '1',
        'gallery_presentation_autoplay' => '1',
        'gallery_presentation_interval' => 'fast',
        'gallery_presentation_transition' => 'slow',
        'return_tab' => 'admin-edit-media',
    ];
    check(
        $anonymous->request($mediaEditRoute, $presentationEdit, true)['status']
            === 401,
        'Anonymous presentation settings write must be refused.',
    );
    envelope(
        $admin->request($mediaEditRoute, $presentationEdit, true),
        'Save presentation defaults',
    );
    $presentationSaved = row(
        $pdo,
        'SELECT presentation_json, edit_revision FROM galleries WHERE id = ?',
        [$id],
    );
    $presentationState = json_decode(
        $presentationSaved['presentation_json'],
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    check(
        $presentationState['music'] === false
            && $presentationState['autoplay'] === true
            && $presentationState['interval'] === 'fast'
            && $presentationState['transition'] === 'slow',
        'Presentation preferences did not persist in their gallery row.',
    );
    $presentationSidecar = json_decode(
        (string) file_get_contents(
            $folder . '/gallery.json',
        ),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    check(
        $presentationSidecar['presentation'] === $presentationState,
        'Gallery export lost presentation preferences.',
    );
    check(
        $admin->request($mediaEditRoute, $presentationEdit, true)['status']
            === 409,
        'Stale presentation changes must not overwrite a newer revision.',
    );
    $presentationMarkup = $anonymous->request($mediaGalleryRoute)['body'];
    check(
        str_contains($presentationMarkup, 'presentation_music=0')
            && str_contains($presentationMarkup, 'presentation_interval=fast')
            && str_contains($presentationMarkup, 'presentation_transition=slow')
            && str_contains($presentationMarkup, 'data-presentation-music="0"'),
        'Public launch/share URLs did not snapshot stored presentation defaults.',
    );
    $presentationEdit['edit_revision'] =
        (string) $presentationSaved['edit_revision'];
    $presentationEdit['gallery_presentation_enabled'] = '0';
    unset($presentationEdit['gallery_presentation_autoplay']);
    $presentationEdit['gallery_presentation_music'] = '1';
    envelope(
        $admin->request($mediaEditRoute, $presentationEdit, true),
        'Hide public presentation actions',
    );
    check(
        json_decode(
            row(
                $pdo,
                'SELECT presentation_json FROM galleries WHERE id = ?',
                [$id],
            )['presentation_json'],
            true,
        )['autoplay'] === false,
        'Explicit default autoplay-off did not persist.',
    );
    check(
        !str_contains(
            $anonymous->request($mediaGalleryRoute)['body'],
            'data-gallery-presentation-start',
        ),
        'Hidden presentation action remained.',
    );
    $presentationEdit['edit_revision'] = (string) row(
        $pdo,
        'SELECT edit_revision FROM galleries WHERE id = ?',
        [$id],
    )['edit_revision'];
    $presentationEdit['gallery_presentation_enabled'] = '1';
    $presentationEdit['gallery_presentation_autoplay'] = '1';
    envelope(
        $admin->request($mediaEditRoute, $presentationEdit, true),
        'Restore public presentation actions',
    );
    $stage = 'Smart attachment admission before physical gallery edits';
    $attachmentSmartRoute = '/index.php?page=admin_smart_galleries';
    $attachmentSmart = envelope($admin->request($attachmentSmartRoute, [
        'csrf_token' => $csrf,
        'action' => 'save',
        'title' => 'Editor attachment admission fixture',
        'enabled' => '1',
        'visibility' => 'public',
        'placement_mode' => 'unlisted',
        'rules_json' => json_encode([
            'version' => 1,
            'root' => [
                'type' => 'condition',
                'field' => 'filename',
                'operator' => 'equals',
                'value' => (string) $image['filename'],
            ],
        ], JSON_THROW_ON_ERROR),
    ], true), 'Create a cycle-free Smart attachment fixture');
    $attachmentSmartId = (int) $attachmentSmart['smart_gallery_id'];
    $attachmentControl = 'smart_gallery_children[' . $attachmentSmartId . '][enabled]';
    $attachmentEditRoute = $mediaEditRoute . '&lang=en';
    $attachmentEdit = $presentationEdit + ['smart_gallery_children_present' => '1'];
    $attachmentError = 'Smart Galleries require the pending database migration.';
    $attachmentPayload = static function () use ($pdo, $id, $folder, $image): array {
        $galleryRow = row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$id]);
        unset($galleryRow['edit_revision']);
        $tags = $pdo->prepare('SELECT tag_id FROM gallery_tags WHERE gallery_id = ? ORDER BY tag_id');
        $tags->execute([$id]);
        $placements = $pdo->prepare(
            'SELECT * FROM smart_gallery_placements WHERE gallery_id = ? ORDER BY smart_gallery_id',
        );
        $placements->execute([$id]);
        clearstatcache();
        return [
            'gallery' => $galleryRow,
            'tags' => $tags->fetchAll(PDO::FETCH_COLUMN),
            'placements' => $placements->fetchAll(PDO::FETCH_ASSOC),
            'sidecar' => hash_file('sha256', $folder . '/gallery.json'),
            'original' => hash_file('sha256', $folder . '/' . $image['relative_path']),
        ];
    };
    // Keep the installed migration ledger and attachment/read schema intact.
    // Renaming only the Smart column preserves its original data for cleanup.
    $pdo->exec('ALTER TABLE smart_galleries RENAME COLUMN presentation_json TO fixture_presentation_json');
    $attachmentPayloadChanges = [];
    $attachmentRevisionChanges = [];
    try {
        $denialBaseline = $attachmentPayload();
        $denialRevision = row($pdo, 'SELECT edit_revision FROM galleries WHERE id = ?', [$id]);
        $denialInput = $attachmentEdit + [$attachmentControl => '1'];
        $denialInput['edit_revision'] = (string) $denialRevision['edit_revision'];
        check(
            $anonymous->request($attachmentEditRoute, $denialInput, true)['status'] === 401
                && $admin->request($attachmentEditRoute,
                    array_replace($denialInput, ['csrf_token' => 'invalid']), true)['status'] === 400
                && $admin->request($attachmentEditRoute,
                    array_replace($denialInput, ['edit_revision' => (string) ($denialRevision['edit_revision'] - 1)]),
                    true)['status'] === 409
                && $attachmentPayload() === $denialBaseline
                && row($pdo, 'SELECT edit_revision FROM galleries WHERE id = ?', [$id]) === $denialRevision,
            'Authorization, CSRF and stale revision must refuse before Smart assignment.',
        );

        foreach ([
            'empty JSON selection' => [false, true],
            'nonempty JSON selection' => [true, true],
            'nonempty native selection' => [true, false],
        ] as $case => [$selected, $json]) {
            $beforeAttachment = $attachmentPayload();
            $revision = (int) row($pdo, 'SELECT edit_revision FROM galleries WHERE id = ?', [$id])['edit_revision'];
            $input = array_replace($attachmentEdit, [
                'edit_revision' => (string) $revision,
                'description' => 'Rejected attachment edit: ' . $case,
            ]);
            if ($selected) {
                $input[$attachmentControl] = '1';
            }
            $refusal = $admin->request($attachmentEditRoute, $input, $json);
            if ($json) {
                check(
                    $refusal['status'] === 422
                        && ($refusal['json']['ok'] ?? null) === false
                        && ($refusal['json']['error'] ?? null) === $attachmentError
                        && array_key_exists('mutation', $refusal['json'])
                        && $refusal['json']['mutation'] === null,
                    'Smart attachment JSON edit must return the migration refusal without a completion envelope.',
                );
            } else {
                check(
                    $refusal['status'] === 302 && isset($refusal['headers']['location']),
                    'Smart attachment native edit must redirect after the refusal.',
                );
                $refusalPage = $admin->request(explode('#', $refusal['headers']['location'], 2)[0]);
                check(
                    str_contains($refusalPage['body'], $attachmentError)
                        && !str_contains($refusalPage['body'], 'Gallery saved.'),
                    'Smart attachment native edit must display the migration refusal without a success notice.',
                );
            }
            $afterAttachment = $attachmentPayload();
            foreach ($beforeAttachment as $component => $value) {
                if ($afterAttachment[$component] !== $value) {
                    $attachmentPayloadChanges[] = $case . ' ' . $component;
                }
            }
            $afterRevision = (int) row(
                $pdo, 'SELECT edit_revision FROM galleries WHERE id = ?', [$id],
            )['edit_revision'];
            if ($afterRevision !== $revision + 1) {
                $attachmentRevisionChanges[] = $case . ' advanced by ' . ($afterRevision - $revision);
            }
        }
        check(
            $attachmentPayloadChanges === [] && $attachmentRevisionChanges === [],
            'Smart schema refusal must preserve payload and only reserve one revision. Changed payload: '
                . implode(' and ', $attachmentPayloadChanges) . '. Unexpected revision advances: '
                . implode(' and ', $attachmentRevisionChanges),
        );
        $noMarkerEdit = $presentationEdit;
        $noMarkerEdit['edit_revision'] = (string) $afterRevision;
        envelope(
            $admin->request($attachmentEditRoute, $noMarkerEdit, true),
            'Save without the Smart attachment marker while the Smart write schema is incomplete',
        );
        $toggleSmart = static function (bool $enabled) use ($admin, $featurePatchFields): void {
            $featureInput = array_diff_key($featurePatchFields, ['feature_changes[downloads]' => true]);
            $response = $admin->request('/index.php?page=admin_features', $featureInput + [
                'feature_changes[smart_galleries]' => $enabled ? '1' : '0',
            ], true);
            check($response['status'] === 200 && ($response['json']['ok'] ?? null) === true,
                'Set the Smart Gallery capability for the owned editor fixture.');
        };
        $toggleSmart(false);
        try {
            $disabledEdit = $attachmentEdit;
            $disabledEdit['edit_revision'] = (string) row(
                $pdo, 'SELECT edit_revision FROM galleries WHERE id = ?', [$id],
            )['edit_revision'];
            envelope($admin->request($attachmentEditRoute, $disabledEdit + [$attachmentControl => '1'], true),
                'Ignore a submitted Smart attachment while the capability is disabled');
            check(
                $attachmentPayload()['placements'] === $denialBaseline['placements'],
                'A disabled Smart capability must not change its attachments.',
            );
        } finally {
            $toggleSmart(true);
        }
    } finally {
        $pdo->exec('ALTER TABLE smart_galleries RENAME COLUMN fixture_presentation_json TO presentation_json');
    }
    envelope($admin->request($attachmentEditRoute, array_replace($attachmentEdit, [
        'edit_revision' => (string) row($pdo, 'SELECT edit_revision FROM galleries WHERE id = ?', [$id])['edit_revision'],
        $attachmentControl => '1',
    ]), true), 'Assign the Smart Gallery with a current revision after restoring the schema');
    check(
        (int) row($pdo,
            'SELECT smart_gallery_id FROM smart_gallery_placements WHERE gallery_id = ? AND smart_gallery_id = ?',
            [$id, $attachmentSmartId],
        )['smart_gallery_id'] === $attachmentSmartId,
        'Successful retry did not persist the Smart attachment.',
    );
    envelope($admin->request($attachmentSmartRoute, [
        'csrf_token' => $csrf,
        'action' => 'delete',
        'id' => $attachmentSmartId,
    ], true), 'Remove the owned Smart attachment fixture');
    echo "PASS gallery workflow Smart attachment admission preserves physical payload and permits a current retry\n";

    $presentationPage = $anonymous->request(
        $mediaGalleryRoute
            . '&lang=en&autoplay=1&presentation_music=0'
            . '&presentation_interval=fast&presentation_transition=slow',
    );
    check(
        $presentationPage['status'] === 200
            && str_contains(
                $presentationPage['body'],
                'data-gallery-presentation-start',
            ),
        'Fresh anonymous presentation link must reach the public gallery.',
    );
    foreach ([[false, true], [true, false], [false, false]] as [
        $pdfEnabled,
        $musicEnabled,
    ]) {
        $mediaSetCapabilities($pdfEnabled, $musicEnabled);
        $mediaPage = $anonymous->request($mediaGalleryRoute);
        check(
            $mediaPage['status'] === 200,
            'Disabling optional attachments broke the physical gallery.',
        );
        check(
            str_contains($mediaPage['body'], 'data-gallery-pdf-documents')
                === $pdfEnabled
                && str_contains(
                    $mediaPage['body'],
                    'data-gallery-music-playlist',
                )
                    === $musicEnabled,
            'Public PDF/music presentation ignored independent master state.',
        );
        if (!$pdfEnabled && !$musicEnabled) {
            check(
                str_contains(
                    $mediaPage['body'],
                    'data-gallery-presentation-start',
                )
                    && !str_contains($mediaPage['body'], 'data-pdf-page-total')
                    && !str_contains(
                        $mediaPage['body'],
                        'data-music-duration-total',
                    ),
                'Both masters OFF must retain photo presentation without'
                    . ' attachment summaries or players.',
            );
        }
        $mediaSmartPage = $anonymous->request($smartRoute);
        check(
            $mediaSmartPage['status'] === 200
                && str_contains(
                    $mediaSmartPage['body'],
                    'data-gallery-pdf-documents',
                ) === $pdfEnabled
                && str_contains(
                    $mediaSmartPage['body'],
                    'data-gallery-music-playlist',
                ) === $musicEnabled
                && str_contains(
                    $mediaSmartPage['body'],
                    'data-gallery-presentation-start',
                ),
            'Smart hero ignored independent media masters or lost presentation.',
        );
        $legacyMediaEditor = $admin->request($mediaEditRoute
            . '&tab=admin-edit-documents&panel=1&lang=en');
        $canonicalMediaLocation = (string) (
            $legacyMediaEditor['headers']['location'] ?? ''
        );
        check(
            $legacyMediaEditor['status'] === 302
                && str_contains($canonicalMediaLocation, 'tab=admin-edit-media')
                && str_contains($canonicalMediaLocation, 'media_section=pdf')
                && str_contains($canonicalMediaLocation, 'panel=1')
                && str_contains($canonicalMediaLocation, 'lang=en'),
            'The legacy Documents bookmark must preserve panel and language while redirecting to Media / PDF.',
        );
        $mediaEditor = $admin->request($canonicalMediaLocation);
        check(
            $mediaEditor['status'] === 200
                && str_contains(
                    $mediaEditor['body'],
                    'data-admin-tab-target="admin-edit-media"',
                )
                && str_contains(
                    $mediaEditor['body'],
                    'data-gallery-presentation-editor',
                ),
            'Core presentation settings must survive both attachment masters OFF.',
        );
        check(
            str_contains($mediaEditor['body'], 'data-gallery-pdf-documents')
                === $pdfEnabled
                && str_contains(
                    $mediaEditor['body'],
                    'data-gallery-music-playlist',
                )
                    === $musicEnabled,
            'Editor tables ignored independent media capability state.',
        );
        $mediaPicker = $admin->request(
            '/index.php?page=admin_upload&panel=1&gallery_id=' . $id,
        );
        $mediaPickerDom = new DOMDocument();
        check(
            $mediaPicker['status'] === 200
                && @$mediaPickerDom->loadHTML($mediaPicker['body']),
            'The mounted upload form failed after a capability change.',
        );
        $mediaPickerXpath = new DOMXPath($mediaPickerDom);
        $mediaAccept = $mediaPickerXpath
            ->query('//input[@name="images[]"]')
            ->item(0)
            ->getAttribute('accept');
        check(
            str_contains($mediaAccept, '.pdf') === $pdfEnabled
                && str_contains($mediaAccept, '.mp3') === $musicEnabled,
            'The ordinary file chooser advertises a disabled media format.',
        );
        check(
            $mediaPickerXpath->query(
                '//*[@data-gallery-upload-pdf-options]',
            )->length > 0
                === $pdfEnabled,
            'Disabled PDF conversion controls remained in the upload form.',
        );
        if (!$pdfEnabled) {
            foreach ([
                $mediaPdfRoute,
                '/index.php?page=gallery_ofp_pdf&id=' . $id,
                '/index.php?page=media&id=' . $id . '&ofp=1',
            ] as $mediaUrl) {
                $denied = $anonymous->request($mediaUrl);
                check(
                    $denied['status'] === 404
                        && str_starts_with(
                            $denied['headers']['content-type'] ?? '',
                            'text/plain',
                        )
                        && !str_contains(strtolower($denied['body']), '<html'),
                    'PDF OFF leaked bytes or a gallery HTML media response.',
                );
                check(
                    $anonymous->request(
                        $mediaUrl,
                        null,
                        false,
                        'HEAD',
                    )['status'] === 404,
                    'PDF HEAD escaped global OFF.',
                );
            }
            $denied = $admin->request($mediaEditRoute, $mediaPdfUpload, true);
            check(
                $denied['status'] === 403
                    && ($denied['json']['error'] ?? '') === 'feature_disabled',
                'A stale PDF upload form bypassed the server master.',
            );
            foreach (['begin', 'finalize'] as $mediaAction) {
                check(
                    $admin->request(
                        $mediaEditRoute,
                        [
                            'csrf_token' => $csrf,
                            'id' => $id,
                            'pdf_action' => $mediaAction,
                        ],
                        true,
                    )['status'] === 403,
                    'A stale PDF conversion action bypassed global OFF.',
                );
            }
            check(
                $admin->request(
                    $mediaEditRoute,
                    [
                        'csrf_token' => $csrf,
                        'id' => $id,
                        'simbrief_action' => 'upload_pdf',
                    ],
                    true,
                )['status'] === 403,
                'Historical SimBrief upload bypassed PDF OFF.',
            );
            check(
                $admin->request(
                    '/index.php?page=admin_upload_browser_batch',
                    [
                        'csrf_token' => $csrf,
                        'gallery_id' => $id,
                        'pdf_conversion_token' => str_repeat('a', 32),
                    ],
                    true,
                )['status'] === 403,
                'A prepared conversion batch bypassed PDF OFF.',
            );
        }
        if (!$musicEnabled) {
            $denied = $anonymous->request($sourceAudioUrl);
            check(
                $denied['status'] === 404
                    && str_starts_with(
                        $denied['headers']['content-type'] ?? '',
                        'text/plain',
                    ),
                'Music OFF leaked protected audio bytes.',
            );
            check(
                $anonymous->request(
                    $sourceAudioUrl,
                    null,
                    false,
                    'HEAD',
                )['status'] === 404,
                'Audio HEAD escaped global OFF.',
            );
            check(
                $admin->request(
                    $mediaEditRoute,
                    [
                        'csrf_token' => $csrf,
                        'id' => $id,
                        'music_action' => 'upload',
                        'music_revision' =>
                            $mediaMusicSettings['music_revision'],
                        'music_file' => new CURLFile(
                            $musicFiles[0],
                            'audio/wav',
                            'Must-not-upload.wav',
                        ),
                    ],
                    true,
                )['status'] === 403,
                'A stale music upload form bypassed the server master.',
            );
        }
    }
    foreach ($mediaStoredHashes as $mediaPath => $mediaDigest) {
        check(
            hash_file('sha256', $mediaPath) === $mediaDigest,
            'Capability OFF or a rejected operation changed retained bytes.',
        );
    }
    $storageRoute = '/index.php?page=admin_storage_statistics_update';
    $mediaStorage = $admin->request(
        $storageRoute,
        [
            'csrf_token' => $csrf,
            'action' => 'start',
        ],
        true,
    );
    for (
        $mediaStep = 0;
        $mediaStep < GALLERY_WORKFLOW_STORAGE_MAX_STEPS
        && ($mediaStorage['json']['status'] ?? '') === 'running';
        $mediaStep++
    ) {
        $mediaStorage = $admin->request(
            $storageRoute,
            [
                'csrf_token' => $csrf,
                'action' => 'step',
            ],
            true,
        );
    }
    check(
        $mediaStorage['status'] === 200
            && ($mediaStorage['json']['status'] ?? '') === 'complete',
        'The real manual accounting job did not complete.',
    );
    $mediaCache = row(
        $pdo,
        'SELECT setting_value FROM app_settings WHERE setting_key = ?',
        ['admin_storage_statistics_cache_v3'],
    );
    $mediaSnapshot = json_decode(
        $mediaCache['setting_value'],
        true,
        flags: JSON_THROW_ON_ERROR,
    );
    check(
        $mediaSnapshot['pdf_count'] === 2
            && $mediaSnapshot['pdf_bytes'] === (2 * strlen($mediaPdfBytes))
            && $mediaSnapshot['music_count'] === 5
            && $mediaSnapshot['music_bytes'] === (5 * strlen($audioBytes))
            && $mediaSnapshot['total_media_bytes']
                === (
                    $mediaSnapshot['total_picture_bytes']
                    + $mediaSnapshot['pdf_bytes']
                    + $mediaSnapshot['music_bytes']
                ),
        'Physical totals lost disabled/hidden copies or counted Smart unions.',
    );
    $inspectorRoute = '/index.php?page=admin_storage_inspector';
    $inspectorRequest = [
        'csrf_token' => $csrf,
        'context' => 'table-data',
        'table' => 'galleries',
        'pageSize' => '1',
    ];
    $unauthorizedInspector = $anonymous->request($inspectorRoute, $inspectorRequest, true);
    check(
        ($unauthorizedInspector['json']['ok'] ?? false) !== true,
        'Anonymous requests obtained inspector data.',
    );
    $invalidInspector = $admin->request(
        $inspectorRoute, ['table' => 'users'] + $inspectorRequest, true,
    );
    check($invalidInspector['status'] === 400, 'Inspector admitted a protected table projection.');
    $admittedInspector = $admin->request($inspectorRoute, $inspectorRequest, true);
    check(
        $admittedInspector['status'] === 200
            && count($admittedInspector['json']['grid']['rows'] ?? []) === 1
            && in_array('title', $admittedInspector['json']['grid']['columns'] ?? [], true)
            && !in_array('access_password_hash', $admittedInspector['json']['grid']['columns'] ?? [], true)
            && ($admittedInspector['json']['diagnostics']['queries'] ?? 0) >= 1,
        'Inspector failed its bound, projection or database observation contract.',
    );
    $tableList = $admin->request(
        $inspectorRoute, ['context' => 'gallery-database'] + $inspectorRequest, true,
    );
    check(
        in_array('table-data', array_column($tableList['json']['rows'] ?? [], 'context'), true),
        'An admitted database list did not expose a Data navigation target.',
    );
    $protectedTable = $admin->request(
        $inspectorRoute, ['context' => 'table-metadata', 'table' => 'users'] + $inspectorRequest, true,
    );
    check(
        ($protectedTable['json']['metadataOnly'] ?? false)
            && isset($protectedTable['json']['statistics']['engine'])
            && !isset($protectedTable['json']['grid']),
        'The protected table did not expose its metadata-only fallback.',
    );
    check(
        ($protectedTable['json']['tableTabs'] ?? null) === ['data' => false, 'definition' => false, 'statistics' => true],
        'Restricted table tabs must only admit statistics.',
    );
    foreach (['galleries', 'images', 'tags', 'gallery_tags', 'image_tags', 'image_thumbnail_variants',
        'schema_migrations', 'gallery_attachment_storage'] as $admittedTable) {
        $tableEntry = $admin->request($inspectorRoute, [
            'context' => 'table-metadata', 'table' => $admittedTable,
        ] + $inspectorRequest, true);
        check(
            $tableEntry['status'] === 200
                && ($tableEntry['json']['tableTabs'] ?? null) === ['data' => true, 'definition' => true, 'statistics' => true]
                && !isset($tableEntry['json']['grid'], $tableEntry['json']['definition']),
            'An admitted table must advertise available views without fetching their contents.',
        );
    }
    $protectedDefinition = $admin->request($inspectorRoute, [
        'context' => 'table-definition', 'table' => 'users',
    ] + $inspectorRequest, true);
    check(
        $protectedDefinition['status'] === 400 && !isset($protectedDefinition['json']['diagnostics']),
        'The protected Definition request must be refused before querying the inspector.',
    );
    $migrationData = $admin->request(
        $inspectorRoute, ['table' => 'schema_migrations'] + $inspectorRequest, true,
    );
    check(
        ($migrationData['json']['grid']['columns'] ?? []) === ['version', 'applied_at'],
        'Migration inspection escaped its version/time projection.',
    );
    $existingImage = row(
        $pdo, 'SELECT id, filename, relative_path, mime_type, thumbnail_derivative_version, thumbnail_source_identity_version
             FROM images WHERE gallery_id = ? AND filename = ?',
        [(int) $seed['root_id'], 'sample-1.jpg'],
    );
    $classification = [
        ['name' => 'storage-classification-probe.PNG', 'target' => 'png'],
        ['name' => 'storage-classification-probe.JPEG ', 'target' => 'jpg'],
        ['name' => 'storage-classification-probe.TIF', 'target' => 'tiff'],
        ['name' => 'storage-classification-probe.long-extension', 'target' => 'other'],
    ];
    $setIndexedName = $pdo->prepare('UPDATE images SET filename = ? WHERE id = ?');
    try {
        foreach ($classification as $case) {
            $setIndexedName->execute([$case['name'], $existingImage['id']]);
            $sourceType = $admin->request($inspectorRoute, [
                'context' => 'source-type', 'target' => $case['target'],
            ] + $inspectorRequest, true);
            $byIdentity = array_column($sourceType['json']['rows'] ?? [], 'name', 'id');
            check(
                $sourceType['status'] === 200 && ($byIdentity[$existingImage['id']] ?? null) === $case['name'],
                'The source-type group did not return the exact matching indexed image.',
            );
        }
        $emptySource = $admin->request($inspectorRoute, [
            'context' => 'source-type', 'target' => 'zztst725',
        ] + $inspectorRequest, true);
        check(
            $emptySource['status'] === 200 && ($emptySource['json']['rows'] ?? null) === [],
            'A valid source group without entries must remain an empty result.',
        );
    } finally {
        $setIndexedName->execute([$existingImage['filename'], $existingImage['id']]);
    }
    $sourceIdentity = ['image' => (string) $existingImage['id']] + $inspectorRequest;
    $originalDetail = $admin->request(
        $inspectorRoute, ['context' => 'source-detail'] + $sourceIdentity, true,
    );
    $galleryOpenUrl = $originalDetail['json']['galleryUrl'] ?? '';
    $galleryEditUrl = $originalDetail['json']['galleryEditUrl'] ?? '';
    $imageEditUrl = $originalDetail['json']['sourceEditUrl'] ?? '';
    check(
        ($originalDetail['json']['sourcePreview'] ?? false)
            && $galleryOpenUrl !== '' && $galleryEditUrl !== '' && $imageEditUrl !== '',
        'A registered original did not expose separate open and edit actions.',
    );
    $galleryOpen = $admin->request($galleryOpenUrl);
    $galleryDestination = $galleryOpen['headers']['location'] ?? '';
    check(
        in_array($galleryOpen['status'], [301, 302, 303, 307, 308], true)
            && $galleryDestination !== '' && !str_contains($galleryDestination, 'admin_edit_gallery')
            && $admin->request($galleryDestination)['status'] === 200,
        'Opening the gallery did not reach its actual gallery view.',
    );
    check(
        str_contains($galleryEditUrl, 'admin_edit_gallery') && $admin->request($galleryEditUrl)['status'] === 200
            && str_contains($imageEditUrl, 'admin_edit_image') && $admin->request($imageEditUrl)['status'] === 200,
        'The explicit editor destinations did not open their existing interfaces.',
    );
    $originalPreview = $admin->request(
        $inspectorRoute, ['context' => 'source-preview'] + $sourceIdentity,
    );
    check(
        $originalPreview['status'] === 200
            && $originalPreview['body'] === file_get_contents($sample)
            && ($originalPreview['headers']['x-content-type-options'] ?? '') === 'nosniff',
        'The original preview did not send the exact private registered file.',
    );
    check(
        $anonymous->request($inspectorRoute, ['context' => 'source-preview'] + $sourceIdentity)['status'] !== 200
            && $admin->request($inspectorRoute, ['context' => 'source-master-preview'] + $sourceIdentity)['status'] === 404,
        'An unauthorized stream or a nonexistent master was admitted.',
    );
    $thumbDirectory = dirname($sample) . '/thumbs';
    check(is_dir($thumbDirectory) || mkdir($thumbDirectory), 'Could not provision the isolated derivatives directory.');
    $fixtureStem = pathinfo($existingImage['filename'], PATHINFO_FILENAME);
    if ((int) $existingImage['thumbnail_source_identity_version'] === 1) {
        $fixtureStem .= '_' . hash('sha256', $existingImage['relative_path']);
    }
    $variantRelative = 'thumbs/' . $fixtureStem . '_thumb' . GALLERY_WORKFLOW_INSPECTOR_THUMBNAIL_SIZE . '.jpg';
    $variantPath = dirname($sample) . '/' . $variantRelative;
    $variantBytes = file_get_contents(dirname($sample) . '/sample-2.jpg');
    check(!file_exists($variantPath) && is_string($variantBytes), 'The isolated derivative path was already occupied.');
    check(file_put_contents($variantPath, $variantBytes) === strlen($variantBytes), 'Could not provision derivative bytes.');
    $pdo->prepare(
        "INSERT INTO image_thumbnail_variants
            (image_id, size_px, format, file_size, derivative_version, checked_at, created_at, updated_at)
         VALUES (?, ?, 'jpg', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())",
    )->execute([
        $existingImage['id'], GALLERY_WORKFLOW_INSPECTOR_THUMBNAIL_SIZE,
        strlen($variantBytes), max(1, (int) $existingImage['thumbnail_derivative_version']),
    ]);
    $indexedVariant = $pdo->lastInsertId();
    try {
        $sourcePage = $admin->request($inspectorRoute, [
            'context' => 'source-gallery', 'target' => (string) $seed['root_id'],
        ] + $inspectorRequest, true);
        $sourceRows = array_column($sourcePage['json']['rows'] ?? [], null, 'id');
        $largestSource = $admin->request(
            $inspectorRoute, ['context' => 'source-largest'] + $inspectorRequest, true,
        );
        $sourceQueries = $sourcePage['json']['diagnostics']['queries'] ?? null;
        check(count($sourceRows) >= 2, 'The fixture photo list must contain more than one source.');
        check(
            $sourceQueries === 2 && $sourceQueries === ($largestSource['json']['diagnostics']['queries'] ?? null),
            'Photo-list preview metadata must use one bounded batch alongside the source page.',
        );
        // Earlier browser scenarios may already have registered smaller derivatives.
        // Derive expected selections from the exact indexed variants offered for this source.
        $variantList = $admin->request($inspectorRoute, ['context' => 'source-detail'] + $sourceIdentity, true);
        $eligibleVariants = $variantList['json']['variants'] ?? [];
        check(in_array($indexedVariant, array_column($eligibleVariants, 'id'), true), 'The isolated derivative is not indexed.');
        $candidates = [];
        foreach ($eligibleVariants as $candidate) {
            if (preg_match('/\A(WEBP|JPG) · ([0-9]+) px\z/u', $candidate['name'], $parts)) {
                $candidates[(int) $parts[2]][$parts[1]] = $candidate['id'];
            }
        }
        ksort($candidates, SORT_NUMERIC);
        $smallest = reset($candidates);
        $preferredHover = $smallest;
        foreach ($candidates as $width => $formats) {
            if ($width >= GALLERY_WORKFLOW_INSPECTOR_HOVER_FIXTURE_SIZE) {
                $preferredHover = $formats;
                break;
            }
        }
        check(
            is_array($smallest) && is_array($preferredHover)
                && ($sourceRows[$existingImage['id']]['preview'] ?? null) === [
                    'small' => $smallest['WEBP'] ?? $smallest['JPG'],
                    'large' => $preferredHover['WEBP'] ?? $preferredHover['JPG'],
                ],
            'The photo list must select the smallest and suitable existing hover variant.',
        );
        $variantDetail = $admin->request($inspectorRoute, [
            'context' => 'thumbnail-detail', 'image' => $indexedVariant,
        ] + $inspectorRequest, true);
        check(
            isset($variantDetail['json']['thumbnail']['details'])
                && !isset($variantDetail['json']['sourceEditUrl']),
            'A derived image must not offer an independent editor.',
        );
        $variantPreview = $admin->request($inspectorRoute, [
            'context' => 'thumbnail-preview', 'image' => $indexedVariant,
        ] + $inspectorRequest);
        check(
            $variantPreview['status'] === 200 && $variantPreview['body'] === $variantBytes,
            'The thumbnail preview did not send the exact indexed variant.',
        );
    } finally {
        unlink($variantPath);
        $pdo->prepare('DELETE FROM image_thumbnail_variants WHERE id = ?')->execute([$indexedVariant]);
    }
    $fixtureMaster = dirname($sample) . '/thumbs/inspector-master_display_' . $existingImage['id'] . '.webp';
    $sourceIdentityUpdate = $pdo->prepare(
        'UPDATE images SET filename = ?, relative_path = ?, mime_type = ? WHERE id = ?',
    );
    try {
        $sourceIdentityUpdate->execute(['inspector-master.dng', 'inspector-master.dng', 'image/x-adobe-dng', $existingImage['id']]);
        $missingMaster = $admin->request($inspectorRoute, ['context' => 'source-master-preview'] + $sourceIdentity);
        check(
            $missingMaster['status'] === 404 && !is_file($fixtureMaster),
            'Inspecting a missing display master generated a derivative.',
        );
        $raster = imagecreatefromjpeg($sample);
        check($raster !== false && imagewebp($raster, $fixtureMaster), 'Could not provision the exact WebP fixture.');
        $masterPreview = $admin->request($inspectorRoute, ['context' => 'source-master-preview'] + $sourceIdentity);
        check(
            $masterPreview['status'] === 200 && $masterPreview['body'] === file_get_contents($fixtureMaster)
                && ($masterPreview['headers']['content-type'] ?? '') === 'image/webp',
            'Inspecting a display master returned a substituted file.',
        );
    } finally {
        if (is_file($fixtureMaster)) {
            unlink($fixtureMaster);
        }
        $sourceIdentityUpdate->execute([
            $existingImage['filename'], $existingImage['relative_path'], $existingImage['mime_type'], $existingImage['id'],
        ]);
    }
    $inspectorExport = $admin->request(
        $inspectorRoute,
        [
            'context' => 'table-export', 'format' => 'json', 'columns' => ['id'],
            'filters' => [['column' => 'id', 'operator' => '=', 'value' => (string) $id]],
        ] + $inspectorRequest,
        true,
    );
    check(
        $inspectorExport['status'] === 200
            && ($inspectorExport['headers']['x-storage-export-limited'] ?? '') === '0'
            && $inspectorExport['json'] === [['id' => (string) $id]],
        'The inspector did not produce the authorized filtered export.',
    );
    $mediaSetCapabilities(true, true);
    $pdfInspector = $admin->request($inspectorRoute, [
        'context' => 'attachment-detail', 'target' => 'pdf:' . $id . ':' . $mediaDocumentId,
    ] + $inspectorRequest, true);
    $pdfInspectorUrl = $pdfInspector['json']['attachmentUrl'] ?? '';
    check(
        $pdfInspectorUrl !== '' && $admin->request($pdfInspectorUrl)['body'] === $mediaPdfBytes,
        'The inspector PDF link did not open the selected original through its existing route.',
    );
    $repositoryDirectory = $directory . '/data/music';
    check(is_dir($repositoryDirectory) || mkdir($repositoryDirectory, recursive: true), 'Cannot provision the isolated music repository.');
    $fixtureAudioId = bin2hex(random_bytes(16));
    $fixtureAudioPath = $repositoryDirectory . '/' . $fixtureAudioId . '.bin';
    $pdo->exec("INSERT INTO music_songs (title, created_at, updated_at) VALUES ('Inspector Audio', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $fixtureSongId = $pdo->lastInsertId();
    try {
        $pdo->prepare(
            "INSERT INTO music_repository_assets
                (id, song_id, filename, indexed_title, mime, byte_size, sha256, created_at, updated_at)
             VALUES (?, ?, 'Inspector.wav', 'Inspector Audio', 'audio/wav', ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
        )->execute([$fixtureAudioId, $fixtureSongId, strlen($audioBytes), hash('sha256', $audioBytes)]);
        check(file_put_contents($fixtureAudioPath, $audioBytes) === strlen($audioBytes), 'Cannot provision the exact audio fixture.');
        $repositoryTarget = 'repository:0:' . $fixtureAudioId;
        $repositoryDetail = $admin->request($inspectorRoute, [
            'context' => 'attachment-detail', 'target' => $repositoryTarget,
        ] + $inspectorRequest, true);
        $repositoryAudio = $admin->request($inspectorRoute, [
            'context' => 'repository-audio', 'target' => $repositoryTarget,
        ] + $inspectorRequest);
        check(
            ($repositoryDetail['json']['repositoryAvailable'] ?? false)
                && $repositoryAudio['status'] === 200 && $repositoryAudio['body'] === $audioBytes,
            'The inspector repository link did not stream the exact registered audio.',
        );
    } finally {
        if (is_file($fixtureAudioPath)) {
            unlink($fixtureAudioPath);
        }
        $pdo->prepare('DELETE FROM music_repository_assets WHERE id = ?')->execute([$fixtureAudioId]);
        $pdo->prepare('DELETE FROM music_songs WHERE id = ?')->execute([$fixtureSongId]);
    }
    check(
        $anonymous->request($mediaPdfRoute)['body'] === $mediaPdfBytes
            && $anonymous->request($sourceAudioUrl)['body'] === $otherAudio,
        'Re-enabling did not restore the same protected originals.',
    );
    check(
        str_contains(
            $anonymous->request($smartRoute)['body'],
            'data-gallery-music-playlist',
        ),
        'Re-enabling music did not restore the Smart playlist.',
    );
    foreach ([
        $mediaOriginalPath,
        $folder . '/.gallery-pdf-documents/index.json',
        $folder . '/.gallery-pdf-documents/.lock',
        $folder . '/simbrief-ofp.pdf',
        $folder . '/simbrief-ofp-manifest.json',
        $mediaPdfSource,
    ] as $mediaPath) {
        check(
            unlink($mediaPath),
            'Cannot retire the owned PDF capability seed.',
        );
    }
    check(
        rmdir($folder . '/.gallery-pdf-documents'),
        'Cannot retire the owned document sidecar.',
    );
    echo "PASS gallery workflow media masters and physical storage totals\n";

    envelope(
        $admin->request(
            '/index.php?page=admin_smart_galleries',
            [
                'csrf_token' => $csrf,
                'action' => 'delete',
                'id' => $smartId,
            ],
            true,
        ),
        'Remove owned Smart music gallery',
    );
    foreach ($musicFiles as $file)
        check(unlink($file), 'Cannot retire audio seed.');
    foreach ($musicFolders as $path) {
        // Automatic reconciliation can create the persistent source lock even
        // before these fixture tracks exist. Retire only fixture-owned audio;
        // unlinking that coordination inode would split concurrent writers.
        $entries = scandir($path);
        check(is_array($entries), 'Cannot inspect owned audio sidecar.');
        $remaining = array_values(array_diff($entries, ['.', '..']));
        check(
            $remaining === []
                || $remaining === ['.lock']
                && is_file($path . '/.lock')
                && !is_link($path . '/.lock'),
            'Unexpected payload remains in the owned audio sidecar.',
        );
        if ($remaining === []) {
            check(rmdir($path), 'Cannot retire empty audio sidecar.');
        }
    }
    echo
        "PASS gallery workflow real Smart music union and source authorization\n";

    $stage = 'real runtime OFP public HTTP and anonymous preflight';
    $ofpBytes = galleryWorkflowOfpFixturePdf();
    check(
        file_put_contents($folder . '/simbrief-ofp.pdf', $ofpBytes) === strlen(
            $ofpBytes,
        ),
        'Could not persist the original OFP bytes in the real fixture gallery.',
    );
    check(
        file_put_contents($folder . '/simbrief-ofp-manifest.json', json_encode([
            'format' => 'php_gallery_simbrief_ofp_manifest_v1',
            'ofp_pdf_file' => 'simbrief-ofp.pdf',
        ], JSON_THROW_ON_ERROR)) !== false,
        'Could not persist the real OFP attachment manifest.',
    );
    $ofpLinks = galleryWorkflowOfpLinks(
        $anonymous,
        (string) $gallery['folder_path'],
        $id,
    );
    galleryWorkflowOfpAssertPdf($anonymous, $ofpLinks['inline'], $ofpBytes);
    galleryWorkflowOfpAssertPdf(
        $anonymous,
        $ofpLinks['download'],
        $ofpBytes,
        true,
    );
    $ofpHead = $anonymous->request($ofpLinks['inline'], null, false, 'HEAD');
    check(
        $ofpHead['status'] === 200
            && $ofpHead['body'] === ''
            && str_starts_with(
                (string) ($ofpHead['headers']['content-type'] ?? ''),
                'application/pdf',
            )
            && (int) ($ofpHead['headers']['content-length'] ?? -1) === strlen(
                $ofpBytes,
            ),
        'Real runtime OFP HEAD must expose PDF headers but no content.',
    );
    galleryWorkflowOfpAssertPdf(
        $anonymous,
        '/index.php?page=media&id=' . $id . '&ofp=1',
        $ofpBytes,
    );
    galleryWorkflowOfpAssertPdf(
        $anonymous,
        '/index.php?page=media&id=' . $id . '&ofp=1&download=1',
        $ofpBytes,
        true,
    );
    $unexpectedOFP = $anonymous->request($ofpLinks['inline'] . '&unexpected=1');
    check(
        $unexpectedOFP['status'] === 404
            && $unexpectedOFP['body'] === "Not found.\n",
        'The real anonymous SEO guard must continue rejecting unknown query keys.',
    );
    echo
        "PASS gallery workflow original OFP public GET/HEAD/download/legacy and SEO guard\n";

    $stage = 'missing-folder catalog preservation';
    $childFields = array_replace($fields, [
        'title' => 'HTTP nested',
        'folder_name' => 'nested',
        'parent_id' => $id,
        'operation_key' => $admin->operationKey(
            '/index.php?page=admin_new_gallery&panel=1',
        ),
    ]);
    $childId = (int) envelope(
        $admin->request(
            '/index.php?page=admin_new_gallery',
            $childFields,
            true,
        ),
        'Child',
    )['gallery_id'];
    $catalogBefore = row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$id]);
    $childBefore = row(
        $pdo,
        'SELECT * FROM galleries WHERE id = ?',
        [$childId],
    );
    $imageBefore = row(
        $pdo,
        'SELECT * FROM images WHERE id = ?',
        [$image['id']],
    );
    $galleryCountBefore = countRows($pdo, 'galleries');
    // Both paths are beneath the validated disposable fixture; never touch the live site.
    $displaced = $directory . '/displaced-gallery';
    check(
        !file_exists($displaced) && rename($folder, $displaced),
        'Could not displace the owned fixture folder.',
    );
    try {
        $conflict = $admin->request(
            '/index.php?page=admin_new_gallery',
            array_replace($fields, [
                'operation_key' => $admin->operationKey(
                    '/index.php?page=admin_new_gallery&panel=1',
                ),
            ]),
            true,
        );
        $conflictBody = json_decode(
            $conflict['body'],
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        check(
            $conflict['status'] === 409
                && empty($conflictBody['ok'])
                && ($conflictBody['error_code'] ?? '')
                    === 'gallery_catalog_conflict',
            'Missing-folder create must return a typed conflict.',
        );
        check(
            row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$id])
                === $catalogBefore
                && row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$childId])
                    === $childBefore
                && row(
                    $pdo,
                    'SELECT * FROM images WHERE id = ?',
                    [$image['id']],
                ) === $imageBefore
                && countRows($pdo, 'galleries') === $galleryCountBefore,
            'Refused creation changed the original catalog subtree.',
        );
        check(
            !is_dir($folder)
                && hash_file(
                    'sha256',
                    $displaced . '/' . $image['relative_path'],
                ) === hash_file('sha256', $sample),
            'Refused creation changed storage or lost the recoverable original.',
        );
    } finally {
        check(
            !file_exists($folder) && rename($displaced, $folder),
            'Could not restore the owned fixture folder.',
        );
    }
    echo
        "PASS gallery workflow missing-folder create preserves subtree and original\n";

    $stage = 'prepared upload lost response retry';
    $session = 'workflow-' . $token;
    $archive = $directory . '/batch.zip';
    $zip = new ZipArchive();
    check(
        $zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) === true,
        'Could not create prepared upload fixture.',
    );
    $zip->addFromString('manifest.json', json_encode([
        'upload_session_id' => $session,
        'batch_index' => 0,
        'items' => [[
            'original_name' => 'retry.jpg',
            'prepared_name' => 'retry.jpg',
            'original_path' => 'originals/retry.jpg',
            'original_mime' => 'image/jpeg',
            'original_width' => 48,
            'original_height' => 32,
            'source_index' => 0,
            'variants' => [],
        ]],
    ], JSON_THROW_ON_ERROR));
    $zip->addFile($sample, 'originals/retry.jpg');
    $zip->setCompressionName('manifest.json', ZipArchive::CM_STORE);
    $zip->setCompressionName('originals/retry.jpg', ZipArchive::CM_STORE);
    $zip->close();
    $batch = [
        'csrf_token' => $csrf,
        'gallery_id' => (string) $id,
        'upload_session_id' => $session,
        'batch_index' => '0',
        'total_batches' => '1',
        'zip_batch' => new CURLFile($archive, 'application/zip', 'batch.zip'),
    ];
    $beforePreparedBatchImages = countRows($pdo, 'images');
    $beforePreparedBatchJpgFiles = glob($folder . '/*.jpg');
    check(
        is_array($beforePreparedBatchJpgFiles),
        'Could not enumerate fixture JPGs before prepared upload.',
    );
    // Intentionally discard the accepted response: the retry gets no client-side result from the first call.
    $admin->request('/index.php?page=admin_upload_browser_batch', $batch, true);
    $afterPreparedBatchJpgFiles = glob($folder . '/*.jpg');
    check(
        countRows($pdo, 'images') === ($beforePreparedBatchImages + 1)
            && is_array($afterPreparedBatchJpgFiles)
            && count($afterPreparedBatchJpgFiles)
                === count($beforePreparedBatchJpgFiles) + 1,
        'First prepared batch did not persist exactly one image.',
    );
    $accepted = row(
        $pdo,
        'SELECT id, relative_path FROM images WHERE gallery_id = ? ORDER BY id DESC LIMIT 1',
        [$id],
    );
    envelope(
        $admin->request(
            '/index.php?page=admin_upload_browser_batch',
            $batch,
            true,
        ),
        'Retry',
    );
    $afterPreparedBatchRetryJpgFiles = glob($folder . '/*.jpg');
    check(
        countRows($pdo, 'images') === ($beforePreparedBatchImages + 1),
        'Retry duplicated upload rows.',
    );
    check(
        row(
            $pdo,
            'SELECT id, relative_path FROM images WHERE gallery_id = ? ORDER BY id DESC LIMIT 1',
            [$id],
        ) === $accepted,
        'Retry changed upload identity.',
    );
    check(
        is_array($afterPreparedBatchRetryJpgFiles)
            && count($afterPreparedBatchRetryJpgFiles)
                === count($afterPreparedBatchJpgFiles),
        'Retry duplicated original files.',
    );
    echo
        "PASS gallery workflow prepared upload retry preserves identity and count\n";

    $stage = 'edit visibility and protected media';
    $edit = [
        'csrf_token' => $csrf,
        'id' => $id,
        'title' => 'HTTP edited',
        'description' => 'Persisted workflow description',
        'parent_id' => $seed['root_id'],
        'slug' => $gallery['slug'],
        'visibility' => 'unpublished',
        'edit_revision' => (string) row(
            $pdo,
            'SELECT edit_revision FROM galleries WHERE id = ?',
            [$id],
        )['edit_revision'],
    ];
    check(
        $anonymous->request(
            '/index.php?page=admin_edit_gallery&id=' . $id,
            $edit,
            true,
        )['status'] === 401,
        'Anonymous edit must fail.',
    );
    check(
        $admin->request(
            '/index.php?page=admin_edit_gallery&id=' . $id,
            array_replace($edit, ['csrf_token' => 'invalid']),
            true,
        )['status'] === 400,
        'Invalid CSRF edit must fail.',
    );
    check(
        row($pdo, 'SELECT title FROM galleries WHERE id = ?', [$id])['title']
            === $fields['title'],
        'Rejected edit changed title.',
    );
    envelope(
        $admin->request(
            '/index.php?page=admin_edit_gallery&id=' . $id,
            $edit,
            true,
        ),
        'Edit',
    );
    $updated = row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$id]);
    $gallery = $updated;
    $folder = $directory . '/galleries/' . $updated['folder_path'];
    $original = $folder . '/' . $image['relative_path'];
    check(
        $updated['title'] === $edit['title']
            && $updated['description'] === $edit['description']
            && $updated['visibility'] === 'unpublished',
        'Edited database values mismatch.',
    );
    $sidecar = json_decode(
        (string) file_get_contents($folder . '/gallery.json'),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    check(
        ($sidecar['title'] ?? '') === $edit['title'],
        'Edited sidecar title mismatch.',
    );
    // Unpublished is intentionally unlisted but accessible by direct URL in this CMS.
    check(
        $anonymous->request(
            '/index.php?page=media&id=' . $image['id'],
        )['status'] === 200,
        'Unpublished direct-access compatibility changed.',
    );

    $stage = 'real runtime unpublished OFP PDF against migrated gallery model';
    $unpublishedLinks = galleryWorkflowOfpLinks(
        $anonymous,
        (string) $updated['folder_path'],
        $id,
    );
    galleryWorkflowOfpAssertPdf(
        $anonymous,
        $unpublishedLinks['inline'],
        $ofpBytes,
    );
    galleryWorkflowOfpAssertPdf(
        $anonymous,
        $unpublishedLinks['download'],
        $ofpBytes,
        true,
    );
    $unpublishedHead = $anonymous->request(
        $unpublishedLinks['inline'],
        null,
        false,
        'HEAD',
    );
    check(
        $unpublishedHead['status'] === 200
            && $unpublishedHead['body'] === ''
            && str_starts_with(
                (string) ($unpublishedHead['headers']['content-type'] ?? ''),
                'application/pdf',
            )
            && (int) (
                $unpublishedHead['headers']['content-length'] ?? -1
            ) === strlen($ofpBytes),
        'Unpublished direct-link OFP HEAD lost its original metadata.',
    );
    galleryWorkflowOfpAssertPdf(
        $anonymous,
        '/index.php?page=media&id=' . $id . '&ofp=1',
        $ofpBytes,
    );
    galleryWorkflowOfpAssertPdf(
        $anonymous,
        '/index.php?page=media&id=' . $id . '&ofp=1&download=1',
        $ofpBytes,
        true,
    );
    echo
        "PASS gallery workflow unpublished OFP same-session gallery/GET/HEAD/download/legacy\n";

    $edit['visibility'] = 'private';
    $edit['edit_revision'] = (string) $updated['edit_revision'];
    envelope(
        $admin->request(
            '/index.php?page=admin_edit_gallery&id=' . $id,
            $edit,
            true,
        ),
        'Private',
    );
    check(
        row(
            $pdo,
            'SELECT visibility FROM galleries WHERE id = ?',
            [$id],
        )['visibility'] === 'private',
        'Private visibility was not persisted.',
    );
    check(
        $anonymous->request(
            '/index.php?page=media&id=' . $image['id'],
        )['status'] === 404,
        'Private original exposed.',
    );

    $stage = 'real runtime private OFP security boundary';
    foreach ([
        $unpublishedLinks['inline'],
        $unpublishedLinks['download'],
        '/index.php?page=media&id=' . $id . '&ofp=1',
    ] as $privateRoute) {
        $privatePdf = $anonymous->request($privateRoute);
        check(
            $privatePdf['status'] === 404
                && $privatePdf['body'] === 'Flight plan unavailable.',
            'Private source gallery PDF must not be disclosed to anonymous visitors.',
        );
    }
    galleryWorkflowOfpAssertPdf($admin, $unpublishedLinks['inline'], $ofpBytes);
    echo
        "PASS gallery workflow private OFP access control preserves real Admin access\n";

    $protectedImage = row(
        $pdo,
        'SELECT * FROM images WHERE gallery_id = ? LIMIT 1',
        [$seed['protected_id']],
    );
    $protectedGallery = row(
        $pdo,
        'SELECT folder_path FROM galleries WHERE id = ?',
        [$seed['protected_id']],
    );
    $gate = (new Http($origin))->request(
        '/index.php?page=gallery&gallery_path=' . rawurlencode($protectedGallery['folder_path']),
    );
    $gateDocument = new DOMDocument();
    check(
        $gate['status'] === 200 && @$gateDocument->loadHTML($gate['body']),
        'A password-protected gallery must still render the access gate.',
    );
    $gateXPath = new DOMXPath($gateDocument);
    check(
        $gateXPath->query('//head/meta[@name="description" or @property="og:image"]'
            . '|//head/script[@type="application/ld+json"]')->length === 0
            && $gateXPath->query(
                '//comment()[starts-with(normalize-space(.), "PHOTO GRID")]',
            )->length === 0,
        'The password gate must never publish hidden descriptions, media metadata or card counts.',
    );
    foreach (['media', 'thumb'] as $route) {
        $denied = $anonymous->request(
            '/index.php?page=' . $route . '&id=' . $protectedImage['id'],
        );
        check(
            in_array($denied['status'], [302, 403, 404], true),
            'Protected media did not deny anonymous access.',
        );
    }
    $edit['visibility'] = 'public';
    $edit['edit_revision'] = (string) row(
        $pdo,
        'SELECT edit_revision FROM galleries WHERE id = ?',
        [$id],
    )['edit_revision'];
    envelope(
        $admin->request(
            '/index.php?page=admin_edit_gallery&id=' . $id,
            $edit,
            true,
        ),
        'Publish',
    );
    $public = $anonymous->request('/index.php?page=media&id=' . $image['id']);
    check(
        $public['status'] === 200
            && hash('sha256', $public['body']) === hash_file(
                'sha256',
                $original,
            ),
        'Published original unavailable or incorrect.',
    );

    $stage = 'real runtime republished and unlisted OFP';
    $republishedLinks = galleryWorkflowOfpLinks(
        $anonymous,
        (string) $gallery['folder_path'],
        $id,
    );
    galleryWorkflowOfpAssertPdf(
        $anonymous,
        $republishedLinks['inline'],
        $ofpBytes,
    );
    $pdo->prepare(
        "UPDATE galleries SET access_listing = 'unlisted' WHERE id = ?",
    )->execute([$id]);
    $unlistedLinks = galleryWorkflowOfpLinks(
        $anonymous,
        (string) $gallery['folder_path'],
        $id,
    );
    galleryWorkflowOfpAssertPdf(
        $anonymous,
        $unlistedLinks['inline'],
        $ofpBytes,
    );
    galleryWorkflowOfpAssertPdf(
        $anonymous,
        $unlistedLinks['download'],
        $ofpBytes,
        true,
    );
    $pdo->prepare(
        "UPDATE galleries SET access_listing = 'listed' WHERE id = ?",
    )->execute([$id]);
    echo "PASS gallery workflow original OFP republished/unlisted access\n";

    echo
        "PASS gallery workflow edit publish unpublish and protected media authorization\n";

    $stage = 'recoverable subtree delete and restore';
    $beforeDelete = countRows($pdo, 'galleries');
    $imagesBeforeSubtreeDelete = countRows($pdo, 'images');
    $delete = [
        'csrf_token' => $csrf,
        'gallery_ids' => [$id],
        'action' => 'delete',
    ];
    check(
        $admin->request(
            '/index.php?page=admin_bulk_galleries',
            array_replace($delete, ['csrf_token' => 'invalid']),
            true,
        )['status'] === 400,
        'Invalid CSRF delete must fail.',
    );
    check(
        $anonymous->request(
            '/index.php?page=admin_bulk_galleries',
            $delete,
            true,
        )['status'] === 401,
        'Anonymous delete must fail.',
    );
    check(
        countRows($pdo, 'galleries') === $beforeDelete && is_file($original),
        'Rejected delete changed persistence.',
    );
    check(
        $admin->request(
            '/index.php?page=admin_bulk_galleries',
            $delete,
        )['status'] === 302,
        'Delete fallback must redirect.',
    );
    check(
        row(
            $pdo,
            'SELECT id FROM galleries WHERE id IN (?, ?)',
            [$id, $childId],
        ) === []
            && !is_dir($folder),
        'Deleted subtree remains live.',
    );
    $trash = row(
        $pdo,
        "SELECT * FROM gallery_trash_entries WHERE status = 'trashed' ORDER BY id DESC LIMIT 1",
    );
    check($trash !== [], 'Recoverable trash record missing.');
    check(
        $anonymous->request(
            '/index.php?page=media&id=' . $image['id'],
        )['status'] !== 200,
        'Deleted original remains public.',
    );
    $restore = ['csrf_token' => $csrf, 'trash_token' => $trash['trash_token']];
    check(
        $anonymous->request(
            '/index.php?page=admin_trash_restore',
            $restore,
            true,
        )['status'] === 401,
        'Anonymous restore must fail.',
    );
    check(
        $admin->request(
            '/index.php?page=admin_trash_restore',
            array_replace($restore, ['csrf_token' => 'invalid']),
            true,
        )['status'] === 400,
        'Invalid CSRF restore must fail.',
    );
    // A synthetic unresolved reservation belongs only to this disposable DB.
    // Its missing ledger also exercises conservative handling of unknown state.
    $trashToken = (string) $trash['trash_token'];
    $trashFolder = (string) $trash['original_folder_path'];
    check(preg_match('/\A[a-f0-9]{32}\z/', $trashToken) === 1
        && $trashFolder === $gallery['folder_path']
        && $trash['trash_relative_path'] === 'data/gallery-trash/' . $trashToken,
        'The owned trash fixture must identify the expected gallery and storage.');
    $trashOriginal = $directory . '/' . $trash['trash_relative_path']
        . '/payload/' . $trashFolder . '/' . $image['relative_path'];
    clearstatcache(true, $trashOriginal);
    check(is_file($trashOriginal), 'The owned trash payload must exist.');
    $trashDigest = hash_file('sha256', $trashOriginal);
    check(is_string($trashDigest), 'The owned trash payload must be readable.');
    $trashActor = (int) $pdo->query(
        "SELECT id FROM users WHERE username = 'workflow_admin' AND role = 'admin'",
    )->fetchColumn();
    check($trashActor > 0, 'The owned workflow administrator must exist.');
    $trashKey = hash('sha256', 'trash restore fixture ' . $trashToken);
    $trashPayloadHash = hash('sha256', 'trash restore fixture');
    $trashPathHash = hash('sha256', $trashFolder);
    $trashGalleriesBefore = countRows($pdo, 'galleries');
    $trashImagesBefore = countRows($pdo, 'images');
    $insertReservation = $pdo->prepare(
        'INSERT INTO linked_gallery_create_reservations '
        . '(path_hash, active_path_hash, folder_path, actor_id, key_hash, payload_hash, state) '
        . "VALUES (?, ?, ?, ?, ?, ?, 'pending')",
    );
    $insertReservation->execute([
        $trashPathHash, $trashPathHash, $trashFolder, $trashActor,
        $trashKey, $trashPayloadHash,
    ]);
    try {
        $refusedRestore = $admin->request(
            '/index.php?page=admin_trash_restore', $restore, true,
        );
        clearstatcache(true, $trashOriginal);
        clearstatcache(true, $folder);
        check($refusedRestore['status'] === 422
            && ($refusedRestore['json']['ok'] ?? null) === false
            && ($refusedRestore['json']['error_code'] ?? null) === 'gallery_trash_restore_failed'
            && row($pdo, 'SELECT * FROM gallery_trash_entries WHERE trash_token = ?', [$trashToken]) === $trash
            && countRows($pdo, 'galleries') === $trashGalleriesBefore
            && countRows($pdo, 'images') === $trashImagesBefore
            && !is_dir($folder) && is_file($trashOriginal)
            && hash_file('sha256', $trashOriginal) === $trashDigest,
            'Unknown reservation state must leave the trash entry, rows and payload unchanged.');
    } finally {
        $deleteReservation = $pdo->prepare(
            'DELETE FROM linked_gallery_create_reservations '
            . 'WHERE actor_id = ? AND key_hash = ? AND folder_path = ? AND payload_hash = ?',
        );
        $deleteReservation->execute([$trashActor, $trashKey, $trashFolder, $trashPayloadHash]);
    }
    envelope(
        $admin->request('/index.php?page=admin_trash_restore', $restore, true),
        'Restore',
    );
    $restored = row(
        $pdo,
        'SELECT * FROM galleries WHERE folder_path = ?',
        [$gallery['folder_path']],
    );
    check(
        $restored['title'] === $edit['title']
            && $restored['description'] === $edit['description']
            && $restored['visibility'] === 'public',
        'Restored gallery metadata mismatch.',
    );
    $child = row(
        $pdo,
        'SELECT parent_id FROM galleries WHERE title = ?',
        ['HTTP nested'],
    );
    check(
        (int) $child['parent_id'] === (int) $restored['id']
            && countRows($pdo, 'galleries') === $beforeDelete,
        'Restored subtree relationship mismatch.',
    );
    check(
        countRows($pdo, 'images') === $imagesBeforeSubtreeDelete
            && hash_file('sha256', $original) === hash_file('sha256', $sample),
        'Restored original mismatch.',
    );
    $admin->request('/index.php?page=admin_trash_restore', $restore, true);
    check(
        countRows($pdo, 'galleries') === $beforeDelete
            && countRows($pdo, 'images') === $imagesBeforeSubtreeDelete,
        'Repeat restore duplicated persistence.',
    );
    echo "PASS gallery workflow trash subtree restoration and repeat control\n";

    $stage = 'selected nested consistency proposal';
    $planFields = array_replace($fields, [
        'title' => 'Plan Parent', 'parent_id' => 0,
        'operation_key' => $admin->operationKey(
            '/index.php?page=admin_new_gallery&panel=1',
        ),
    ]);
    $planParent = (int) envelope($admin->request(
        '/index.php?page=admin_new_gallery', $planFields, true,
    ), 'Create proposal parent')['gallery_id'];
    $planFields = array_replace($planFields, [
        'title' => 'Plan Child', 'parent_id' => $planParent,
        'operation_key' => $admin->operationKey(
            '/index.php?page=admin_new_gallery&panel=1',
        ),
    ]);
    $planChild = (int) envelope($admin->request(
        '/index.php?page=admin_new_gallery', $planFields, true,
    ), 'Create proposal child')['gallery_id'];
    // Seed a historical noncanonical nested directory in disposable storage.
    $planRoot = $directory . '/galleries/';
    check(rename($planRoot . 'plan-parent/plan-child',
        $planRoot . 'plan-parent/Plan Child')
        && rename($planRoot . 'plan-parent', $planRoot . 'Plan Parent'),
        'Could not prepare the isolated historical path vector.');
    // The derived lookup key must describe the seeded legacy path too; leaving
    // the previous hash would model a different catalog corruption/collision.
    $planUpdate = $pdo->prepare('UPDATE galleries SET folder_path = ?, '
        . 'folder_path_hash = ? WHERE id = ?');
    $planUpdate->execute(['Plan Parent', hash('sha256', 'Plan Parent'), $planParent]);
    $planUpdate->execute(['Plan Parent/Plan Child',
        hash('sha256', 'Plan Parent/Plan Child'), $planChild]);
    $planStart = $admin->request($consistencyRoute, [
        'csrf_token' => $csrf, 'action' => 'start', 'scope' => 'names',
    ], true);
    $planReport = galleryWorkflowConsistencyRun($admin, $planStart['json'], $csrf);
    $planExport = $admin->request($consistencyRoute . '&format=json')['json'];
    $planChanges = array_column(
        $planExport['groups']['g' . $planChild]['changes'], 'proposed', 'field',
    );
    check($planChanges['folder_value'] === 'Plan Parent/plan-child',
        'An unselected existing parent must retain its exact physical spelling.');
    $planRepair = $admin->request($consistencyRoute, [
        'csrf_token' => $csrf, 'action' => 'repair',
        'token' => $planReport['token'], 'groups' => ['g' . $planChild],
        'sequence' => (string) $planReport['sequence'],
    ], true);
    $planAfter = galleryWorkflowConsistencyRun($admin, $planRepair['json'], $csrf);
    $planActual = row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$planChild]);
    check($planActual['folder_path'] === $planChanges['folder_value']
        && (int) $planActual['parent_id'] === $planParent
        && is_dir($planRoot . $planChanges['folder_value'])
        && is_dir($planRoot . 'Plan Parent'),
        'Actual selected repair must match its proposal and preserve the unselected parent.');
    $planRemaining = $admin->request($consistencyRoute . '&format=json')['json'];
    check(!isset($planRemaining['groups']['g' . $planChild])
        && isset($planRemaining['groups']['g' . $planParent])
        && $planAfter['repairable_groups'] > 0 && $planAfter['moves'] !== [],
        'A completed subset must disappear and leave the next subset selectable.');
    $oldAdmission = $admin->request($consistencyRoute, [
        'csrf_token' => $csrf, 'action' => 'repair', 'token' => $planReport['token'],
        'sequence' => (string) $planReport['sequence'], 'all' => '1',
    ], true);
    check($oldAdmission['status'] === 409 && is_dir($planRoot . 'Plan Parent'),
        'A delayed previous batch request must not start repairs on remaining rows.');
    $nextRepair = $admin->request($consistencyRoute, [
        'csrf_token' => $csrf, 'action' => 'repair', 'token' => $planAfter['token'],
        'sequence' => (string) $planAfter['sequence'], 'groups' => ['g' . $planParent],
    ], true);
    check($nextRepair['status'] === 200,
        'The next subset must be admitted without starting a new report.');
    $nextCompleted = galleryWorkflowConsistencyRun($admin, $nextRepair['json'], $csrf);
    clearstatcache();
    $nextExport = $admin->request($consistencyRoute . '&format=json')['json'];
    check($nextCompleted['token'] === $planReport['token']
        && !isset($nextExport['groups']['g' . $planChild])
        && !isset($nextExport['groups']['g' . $planParent])
        && count($nextExport['results']) > count($planRemaining['results'])
        && is_dir($planRoot . 'plan-parent/plan-child'),
        'Sequential repairs must reuse the report, retain history and move descendants.');
    echo "PASS gallery workflow selected nested proposal equals physical repair\n";

    $stage = 'disk-authoritative gallery import';
    $rawImport = 'Import Disk Name';
    $rawImportFolder = $directory . '/galleries/' . $rawImport;
    mkdir($rawImportFolder);
    copy($sample, $rawImportFolder . '/imported.jpg');
    file_put_contents($rawImportFolder . '/gallery.json', json_encode([
        'title' => 'Conflicting Sidecar Title', 'visibility' => 'unpublished',
        'newest_uploads_first' => 1,
    ], JSON_THROW_ON_ERROR));
    $import = $admin->request('/index.php?page=admin_import', [
        'csrf_token' => $csrf, 'folders' => [$rawImport],
        'discovery_action' => 'import_in_place', 'ajax' => '1',
    ], true);
    check($import['status'] === 200 && ($import['json']['ok'] ?? false) === true,
        'Disk-authoritative import did not complete.');
    clearstatcache();
    $importedDisk = row($pdo, 'SELECT * FROM galleries WHERE folder_path = ?', [
        'import-disk-name',
    ]);
    check($importedDisk['title'] === $rawImport
        && (int) $importedDisk['newest_uploads_first'] === 1
        && is_file($directory . '/galleries/import-disk-name/imported.jpg')
        && !is_dir($rawImportFolder),
        'Import must take its title from disk and canonicalize the actual folder.');
    $importedSidecar = json_decode((string) file_get_contents(
        $directory . '/galleries/import-disk-name/gallery.json',
    ), true, 512, JSON_THROW_ON_ERROR);
    check($importedSidecar['title'] === $rawImport
        && (int) $importedSidecar['newest_uploads_first'] === 1,
        'Conflicting imported sidecar title survived disk normalization.');
    echo "PASS gallery workflow disk-authoritative import and canonical folder\n";

    $stage = 'opt-in newest-upload order and explicit reorder';
    $orderingFields = array_replace($fields, [
        'title' => 'Upload ordering',
        'folder_name' => 'upload-ordering',
        'operation_key' => $admin->operationKey(
            '/index.php?page=admin_new_gallery&panel=1',
        ),
    ]);
    $orderingCreated = envelope(
        $admin->request('/index.php?page=admin_new_gallery', $orderingFields, true),
        'Create ordering gallery',
    );
    $orderingId = (int) $orderingCreated['gallery_id'];
    $orderingGallery = row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$orderingId]);
    check((int) $orderingGallery['newest_uploads_first'] === 0,
        'New galleries must preserve manual order by default.');
    $orderingRoute = '/index.php?page=admin_edit_gallery&id=' . $orderingId;
    $preference = [
        'csrf_token' => $csrf,
        'id' => (string) $orderingId,
        'action' => 'save_display_preference',
        'preference' => 'newest_uploads_first',
        'value' => '1',
        'edit_revision' => (string) $orderingGallery['edit_revision'],
        'ajax' => '1',
    ];
    $preferenceResult = envelope(
        $admin->request($orderingRoute, $preference, true),
        'Enable newest ordering',
    );
    check(($preferenceResult['setting_values']['newest_uploads_first'] ?? null) === true,
        'Display must return the confirmed saved ordering preference.');
    // The Images form works without script and must use the same guarded row.
    $withoutScript = $preference;
    unset($withoutScript['ajax']);
    $withoutScript['value'] = '0';
    $withoutScript['edit_revision'] = (string) $preferenceResult['edit_revision'];
    $fallbackResponse = $admin->request($orderingRoute, $withoutScript);
    $fallbackGallery = row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$orderingId]);
    check($fallbackResponse['status'] === 302
        && (int) $fallbackGallery['newest_uploads_first'] === 0,
        'The native Images form must save and redirect without JavaScript.');
    $withoutScript['value'] = '1';
    $withoutScript['edit_revision'] = (string) $fallbackGallery['edit_revision'];
    check($admin->request($orderingRoute, $withoutScript)['status'] === 302
        && (int) row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$orderingId])['newest_uploads_first'] === 1,
        'The native Images form must also enable the same saved preference.');
    foreach (['first.jpg', 'second.jpg'] as $uploadName) {
        $orderingUpload = [
            'csrf_token' => $csrf,
            'gallery_id' => (string) $orderingId,
            'upload_mode' => 'existing',
            'images[]' => new CURLFile($sample, 'image/jpeg', $uploadName),
            'operation_key' => $admin->operationKey(
                '/index.php?page=admin_upload&gallery_id=' . $orderingId,
            ),
        ];
        envelope($admin->request('/index.php?page=admin_upload', $orderingUpload, true),
            'Upload for newest ordering');
    }
    $orderQuery = $pdo->prepare(
        'SELECT id FROM images WHERE gallery_id = ? ORDER BY sort_order, filename',
    );
    $orderQuery->execute([$orderingId]);
    $newestOrder = array_map('intval', $orderQuery->fetchAll(PDO::FETCH_COLUMN));
    check(count($newestOrder) === 2 && $newestOrder[0] > $newestOrder[1],
        'The later classic upload must precede the earlier one.');
    $reorderRoute = '/index.php?page=admin_reorder_images';
    $reorder = [
        'csrf_token' => $csrf,
        'gallery_id' => (string) $orderingId,
        'image_order' => json_encode(array_reverse($newestOrder), JSON_THROW_ON_ERROR),
        'ajax' => '1',
    ];
    envelope($admin->request($reorderRoute, $reorder, true), 'Manual order');
    envelope($admin->request($reorderRoute, $reorder + ['order_mode' => 'newest'], true),
        'Force newest order');
    $orderQuery->execute([$orderingId]);
    check(array_map('intval', $orderQuery->fetchAll(PDO::FETCH_COLUMN)) === $newestOrder,
        'Explicit newest sorting must restore the complete persisted order.');
    echo "PASS gallery workflow opt-in upload and explicit newest ordering\n";

    $stage = 'numbered galleries with shared titles';
    $createRoute = '/index.php?page=admin_new_gallery';
    $flightQuery = 'SELECT title, folder_path, slug, url_slug, url_path '
        . 'FROM galleries WHERE id = ?';
    $numberedFields = array_replace($fields, ['title' => 'Repeated flight']);
    $flightIds = [];
    foreach (['repeated-flight', 'repeated-flight-2'] as $expectedLeaf) {
        $numberedFields['operation_key'] = $admin->operationKey($createRoute . '&panel=1');
        $receipt = envelope($admin->request($createRoute, $numberedFields, true),
            'Create gallery with the same flight title');
        $flightId = (int) $receipt['gallery_id'];
        $flightIds[] = $flightId;
        $flight = row($pdo, $flightQuery, [$flightId]);
        check($flight['title'] === $numberedFields['title']
            && basename($flight['folder_path']) === $expectedLeaf,
            'Explicit creation must keep the display title and allocate a distinct folder.');
    }
    $replay = envelope($admin->request($createRoute, $numberedFields, true),
        'Replay numbered create');
    check((int) $replay['gallery_id'] === $flightId,
        'A replay of the same creation operation cannot allocate another suffix.');

    $child = envelope($admin->request($createRoute, array_replace($fields, [
        'title' => 'Leg photos',
        'parent_id' => $orderingId,
        'operation_key' => $admin->operationKey($createRoute . '&panel=1'),
    ]), true), 'Create descendant for rename');
    $physicalParent = dirname($flight['folder_path']);
    $parentRoot = $directory . '/galleries/' . $physicalParent;
    $unmanagedPath = $parentRoot . '/repeated-flight-3';
    $marker = 'owned fixture file in a candidate suffix slot';
    check(file_put_contents($unmanagedPath, $marker) === strlen($marker),
        'Failed to block one candidate with an unmanaged file.');
    $firstFlight = row($pdo, $flightQuery, [$flightIds[0]]);
    $beforeRename = row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$orderingId]);
    $renameFields = [
        'id' => $orderingId,
        'csrf_token' => $csrf,
        'title' => $numberedFields['title'],
        'edit_revision' => (string) $beforeRename['edit_revision'],
    ];
    envelope($admin->request($orderingRoute, $renameFields, true), 'Rename to an occupied title');
    $renamed = row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$orderingId]);
    $childRow = row($pdo, 'SELECT * FROM galleries WHERE id = ?', [$child['gallery_id']]);
    $renamedFolder = $parentRoot . '/repeated-flight-4';
    $renamedPhoto = row($pdo, 'SELECT * FROM images WHERE id = ?', [$newestOrder[0]]);
    clearstatcache();
    $renamedSidecar = json_decode((string) file_get_contents(
        $renamedFolder . '/gallery.json',
    ), true, flags: JSON_THROW_ON_ERROR);
    check($renamed['folder_path'] === $physicalParent . '/repeated-flight-4'
        && $renamed['title'] === $numberedFields['title']
        && $renamedSidecar['title'] === $numberedFields['title']
        && $childRow['folder_path'] === $renamed['folder_path'] . '/leg-photos'
        && (int) $childRow['parent_id'] === $orderingId
        && (int) $renamedPhoto['gallery_id'] === $orderingId
        && hash_file('sha256', $renamedFolder . '/' . $renamedPhoto['relative_path'])
            === hash_file('sha256', $sample)
        && !is_dir($directory . '/galleries/' . $beforeRename['folder_path'])
        && file_get_contents($unmanagedPath) === $marker,
        'Rename must skip occupied paths and carry the complete owned subtree.');
    check($firstFlight === row($pdo, $flightQuery, [$flightIds[0]])
        && $flight === row($pdo, $flightQuery, [$flightId])
        && $renamed['url_path'] !== $firstFlight['url_path']
        && $renamed['url_path'] !== $flight['url_path'],
        'Existing gallery and URL ownership must survive a same-title rename.');

    // Free an earlier slot and save the same title at the acknowledged revision.
    check(unlink($unmanagedPath), 'Could not clear the owned suffix slot.');
    $renameFields['edit_revision'] = (string) $renamed['edit_revision'];
    envelope($admin->request($orderingRoute, $renameFields, true), 'Save an already numbered title');
    check(row($pdo, 'SELECT folder_path FROM galleries WHERE id = ?', [$orderingId])
        ['folder_path'] === $renamed['folder_path'],
        'A subsequent save must retain the existing compatible numbered folder.');

    // Import an unregistered numbered sibling whose sidecar supplies the shared title.
    $numberedImport = $physicalParent . '/repeated-flight-5';
    $numberedImportFolder = $directory . '/galleries/' . $numberedImport;
    check(mkdir($numberedImportFolder)
        && copy($sample, $numberedImportFolder . '/flight.jpg')
        && file_put_contents($numberedImportFolder . '/gallery.json', json_encode([
            'title' => $numberedFields['title'], 'visibility' => 'unpublished',
        ], JSON_THROW_ON_ERROR)) !== false, 'Could not seed a numbered import.');
    $numberedImportResponse = $admin->request('/index.php?page=admin_import', [
        'csrf_token' => $csrf, 'folders' => [$numberedImport],
        'discovery_action' => 'import_in_place', 'ajax' => '1',
    ], true);
    check($numberedImportResponse['status'] === 200
        && ($numberedImportResponse['json']['ok'] ?? false) === true,
        'Numbered gallery import did not complete.');
    $numberedImportRow = row($pdo, 'SELECT title FROM galleries WHERE folder_path = ?', [
        $numberedImport,
    ]);
    check($numberedImportRow['title'] === $numberedFields['title'],
        'Discovery and import must retain a numbered folder and its readable title.');

    $beforeDelete = countRows($pdo, 'galleries');

    $stage = 'expired session';
    $admin->request('/index.php?page=admin_logout', ['csrf_token' => $csrf]);
    check(
        $admin->request(
            '/index.php?page=admin_new_gallery',
            $fields,
            true,
        )['status'] === 401,
        'Logged-out session could still mutate.',
    );
    check(
        countRows($pdo, 'galleries') === $beforeDelete,
        'Expired-session mutation changed rows.',
    );
    echo "PASS gallery workflow expired session rejects mutation\n";
} catch (Throwable $exception) {
    // No response bodies, SQL exceptions, cookies, configuration, or tokens reach audit/CI output.
    $detail = get_class($exception) === RuntimeException::class
        ? $exception->getMessage()
        : basename($exception->getFile()) . ' line ' . $exception->getLine();
    fwrite(STDERR, 'FAIL gallery workflow ' . $stage . ': ' . $detail . "\n");
    exit(1);
}
