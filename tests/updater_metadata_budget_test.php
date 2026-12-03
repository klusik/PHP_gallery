<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/updater_metadata_budget_test.php
 * Module Type: Regression Test
 * Purpose: Count real discovery-service GitHub calls using confined transport fixtures.
 * Responsibilities: Verify branch fallback, passive notes, pending-history reuse and local reconciliation.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);
namespace Gallery\Core {
    /**
     * Identify the synthetic fixture/gallery remote for discovery requests.
     * Type: string. Units: GitHub owner/repository. Scope: offline budget test.
     * Consumers: updater discovery service's confined transport URLs.
     * Rationale: count realistic requests without reaching a live repository.
     */
    const CMS_GITHUB_REPOSITORY = 'fixture/gallery';

    /**
     * Try fixture branches in main, then master order.
     * Type: list<string>. Units: branch names. Scope: offline budget test.
     * Consumers: updater metadata discovery fallback.
     * Rationale: two candidates expose both request budgeting and fallback order.
     */
    const CMS_UPDATE_BRANCHES = ['main', 'master'];

    /** Return the installed fixture release. @return string Installed release. */
    function cms_current_version(): string
    {
        return '1.0';
    }

    /** Escape rendered notes. @param string $value Fixture text. @return string HTML-safe text. */
    function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    }
}

namespace Gallery\Services {
    /** Return a confined cache root. @return string Temporary fixture directory. */
    function application_update_project_root(): string
    {
        return $GLOBALS['budget_root'];
    }

    /** Supply no rate backoff. @return array{active:bool} Policy fixture. */
    function cms_github_api_wait_state(): array
    {
        return ['active' => $GLOBALS['budget_policy_wait'] ?? false];
    }

    /** Return passive discovery. @param int $ttl Cache lifetime. @param bool $refresh Whether HTTP is allowed. @return array<string,mixed> Cached release metadata. */
    function cached_application_update_check(int $ttl, bool $refresh): array
    {
        return $GLOBALS['budget_status'];
    }

    /** Confine the production GitHub gateway to fixture responses.
     * @param string $url Trusted API URL. @param int $timeout Request budget. @param array<int,string> $headers Transport headers. @param bool $conditional Cache validation.
     * @param bool $allowNotFound Whether the caller accepts an ordinary 404.
     * @return array{body:string,status?:int,headers?:array<string,string>,from_cache?:bool,not_modified?:bool} Synthetic content response.
     */
    function cms_github_api_get(
        string $url,
        int $timeout,
        array $headers,
        bool $conditional,
        bool $allowNotFound = false,
    ): array {
        $GLOBALS['budget_calls'][] = $url;
        if (isset($GLOBALS['budget_api'][$url])) {
            $response = $GLOBALS['budget_api'][$url];
            if ($response['status'] >= 400
                && !($response['status'] === 404 && $allowNotFound)) {
                throw new \RuntimeException('Fixture HTTP request failed.', $response['status']);
            }
            return $response;
        }
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $branch = (string) $query['ref'];
        if ($branch === 'main' && $GLOBALS['budget_main_missing'])
            throw new \RuntimeException('Missing fixture branch');
        $version = $GLOBALS['budget_remote_version'];
        return [
            'body' => str_contains($url, 'PATCH_NOTES.md')
                ? "## Version $version\nFresh pending notes\n## Version 1.0\nRemote stale installed notes\n"
                : "<?php const CMS_VERSION = '$version';",
        ];
    }
}

namespace {
    require_once __DIR__ . '/../app/services/updates_job_lookup.php';
    require_once __DIR__ . '/../app/services/updates_remote.php';
    require_once __DIR__ . '/../app/services/updates_patch_notes.php';
    // The real wait predicate delegates to the gateway policy fixture.
    require_once __DIR__ . '/../app/services/updates_status.php';

    /** Require a transport-budget behavior. @param bool $value Expected behavior. @param string $message Failure description. @return void Throws on failure. */
    function metadata_budget_assert(bool $value, string $message): void
    {
        if (!$value)
            throw new \RuntimeException($message);
    }

    $safe = \Gallery\Services\application_update_safe_error(
        new \RuntimeException('https://private.invalid/token?secret=value'),
    );
    metadata_budget_assert(
        !function_exists('Gallery\\Services\\application_update_start_job')
            && $safe['reference'] === strtoupper(substr(hash('sha256',
                'https://private.invalid/token?secret=value'), 0,
                \Gallery\Services\APPLICATION_UPDATE_ERROR_REFERENCE_LENGTH))
            && !str_contains(json_encode($safe), 'private.invalid'),
        'Shared discovery diagnostics must stay redacted without worker loading.',
    );

    $GLOBALS['budget_root'] =
        sys_get_temp_dir() . '/gallery-metadata-' . bin2hex(random_bytes(6));
    mkdir($GLOBALS['budget_root']);
    file_put_contents(
        $GLOBALS['budget_root'] . '/PATCH_NOTES.md',
        "## Version 1.0\nInstalled package notes\n",
    );
    $GLOBALS['budget_calls'] = [];
    $GLOBALS['budget_api'] = [];
    $GLOBALS['budget_remote_version'] = '1.0';
    $GLOBALS['budget_main_missing'] = false;
    $GLOBALS['budget_status'] = [
        'branch' => 'main',
        'latest_version' => '2.0',
        'update_available' => true,
    ];
    try {
        $apiRoot = 'https://api.github.com/repos/fixture/gallery';
        $initialCommit = str_repeat('b', 40);
        $initialRelease = [
            'id' => 729,
            'tag_name' => 'v_1.0',
            'target_commitish' => $initialCommit,
            'published_at' => '2026-01-01T00:00:00Z',
            'draft' => false,
            'prerelease' => false,
            'assets' => [[
                'id' => 728,
                'name' => 'production.zip',
                'state' => 'uploaded',
                'browser_download_url' => 'https://github.com/fixture/gallery/releases/download/v_1.0/production.zip',
                'size' => 2048,
                'digest' => 'sha256:' . str_repeat('e', 64),
            ]],
        ];
        $GLOBALS['budget_api'][$apiRoot . '/releases/latest'] = [
            'status' => 200,
            'body' => json_encode($initialRelease, JSON_THROW_ON_ERROR),
        ];
        $GLOBALS['budget_api'][$apiRoot . '/git/ref/tags/v_1.0'] = [
            'status' => 200,
            'body' => json_encode([
                'ref' => 'refs/tags/v_1.0',
                'object' => ['sha' => $initialCommit, 'type' => 'commit'],
            ], JSON_THROW_ON_ERROR),
        ];
        $status = \Gallery\Services\check_application_update(true);
        metadata_budget_assert(
            count($GLOBALS['budget_calls']) === 3
                && $status['branch'] === 'main'
                && $status['stable_release']['version'] === '1.0'
                && !$status['update_available'],
            'A same-version published release must be pinned but remain unavailable as a downgrade.',
        );
        $firstDiscoveryCallCount = count($GLOBALS['budget_calls']);
        $notes = \Gallery\Services\application_patch_notes_viewer_data(
            'main',
            0,
        );
        metadata_budget_assert(
            count($GLOBALS['budget_calls']) === $firstDiscoveryCallCount
                && str_contains(
                    $notes['versions']['1.0']['markdown'],
                    'Installed package notes',
                )
                && !isset($notes['versions']['1.0']['html']),
            'A passive page must return raw installed notes offline; HTML belongs to the view.',
        );
        $GLOBALS['budget_remote_version'] = '2.0';
        $releaseCommit = str_repeat('c', 40);
        $release = [
            'id' => 730,
            'tag_name' => 'v_2.0',
            'target_commitish' => $releaseCommit,
            'published_at' => '2026-02-01T00:00:00Z',
            'draft' => false,
            'prerelease' => false,
            'assets' => [[
                'id' => 731,
                'name' => 'production.zip',
                'state' => 'uploaded',
                'browser_download_url' => 'https://github.com/fixture/gallery/releases/download/v_2.0/production.zip',
                'size' => 4096,
                'digest' => 'sha256:' . str_repeat('d', 64),
            ]],
        ];
        $GLOBALS['budget_api'][$apiRoot . '/releases/latest'] = [
            'status' => 200,
            'body' => json_encode($release, JSON_THROW_ON_ERROR),
        ];
        $GLOBALS['budget_api'][$apiRoot . '/git/ref/tags/v_2.0'] = [
            'status' => 200,
            'body' => json_encode([
                'ref' => 'refs/tags/v_2.0',
                'object' => ['sha' => $releaseCommit, 'type' => 'commit'],
            ], JSON_THROW_ON_ERROR),
        ];
        $GLOBALS['budget_calls'] = [];
        $status = \Gallery\Services\check_application_update(true);
        metadata_budget_assert(
            count($GLOBALS['budget_calls']) === 4
                && $status['stable_release'] === [
                    'version' => '2.0',
                    'tag' => 'v_2.0',
                    'commit' => $releaseCommit,
                    'release_id' => 730,
                    'asset_id' => 731,
                    'url' => $release['assets'][0]['browser_download_url'],
                    'bytes' => 4096,
                    'sha256' => str_repeat('d', 64),
                ]
                && $status['discovery_state'] === 'published',
            'Stable discovery must bind the published release to one immutable asset.',
        );
        $GLOBALS['budget_api'][$apiRoot . '/releases/latest'] = [
            'status' => 404,
            'body' => '',
        ];
        $GLOBALS['budget_calls'] = [];
        $waiting = \Gallery\Services\check_application_update(true);
        metadata_budget_assert(
            $waiting['stable_release'] === null
                && $waiting['discovery_state'] === 'unknown'
                && $waiting['latest_version'] === null
                && $waiting['discovery_evidence']['endpoint'] === 'stable_latest_release'
                && $waiting['discovery_evidence']['http_status'] === 404
                && !$waiting['update_available'],
            'A branch version ahead of publication must remain an ordinary unavailable update.',
        );
        $GLOBALS['budget_api'][$apiRoot . '/releases/latest'] = [
            'status' => 503,
            'body' => '',
        ];
        $transportUnavailable = \Gallery\Services\check_application_update(true);
        metadata_budget_assert(
            $transportUnavailable['stable_release'] === null
                && $transportUnavailable['discovery_state'] === 'unavailable'
                && $transportUnavailable['discovery_evidence']['http_status'] === 503
                && !$transportUnavailable['update_available'],
            'A transient release metadata failure must defer discovery without admitting installation.',
        );
        $draft = $release;
        $draft['draft'] = true;
        $GLOBALS['budget_api'][$apiRoot . '/releases/latest'] = [
            'status' => 200,
            'body' => json_encode($draft, JSON_THROW_ON_ERROR),
        ];
        $draftWaiting = \Gallery\Services\check_application_update(true);
        metadata_budget_assert(
            $draftWaiting['stable_release'] === null
                && $draftWaiting['discovery_state'] === 'unknown'
                && !$draftWaiting['update_available'],
            'A draft release must not become an installable stable candidate.',
        );
        $incomplete = $release;
        unset($incomplete['assets'][0]['digest']);
        $GLOBALS['budget_api'][$apiRoot . '/releases/latest'] = [
            'status' => 200,
            'body' => json_encode($incomplete, JSON_THROW_ON_ERROR),
        ];
        $incompleteWaiting = \Gallery\Services\check_application_update(true);
        metadata_budget_assert(
            $incompleteWaiting['stable_release'] === null
                && $incompleteWaiting['discovery_state'] === 'unknown',
            'Incomplete package metadata must fail closed as not yet installable.',
        );
        $GLOBALS['budget_api'][$apiRoot . '/releases/latest'] = [
            'status' => 200,
            'body' => json_encode($release, JSON_THROW_ON_ERROR),
        ];
        $correctTag = $GLOBALS['budget_api'][$apiRoot . '/git/ref/tags/v_2.0'];
        $GLOBALS['budget_api'][$apiRoot . '/git/ref/tags/v_2.0'] = [
            'status' => 404,
            'body' => '',
        ];
        $missingTag = \Gallery\Services\check_application_update();
        metadata_budget_assert(
            $missingTag['stable_release'] === null
                && $missingTag['discovery_reason'] === 'tag_not_found'
                && $missingTag['discovery_evidence']['endpoint'] === 'stable_tag_ref',
            'A missing exact tag for a published release must be classified separately from no publication.',
        );
        $GLOBALS['budget_api'][$apiRoot . '/git/ref/tags/v_2.0'] = [
            'status' => 200,
            'body' => json_encode([
                'ref' => 'refs/tags/v_2.0',
                'object' => ['sha' => $initialCommit, 'type' => 'commit'],
            ], JSON_THROW_ON_ERROR),
        ];
        $mismatchedTag = \Gallery\Services\check_application_update();
        metadata_budget_assert(
            $mismatchedTag['stable_release'] === null
                && $mismatchedTag['discovery_reason'] === 'tag_identity_mismatch',
            'The tag must resolve to the full commit pinned by the release publisher.',
        );
        $GLOBALS['budget_api'][$apiRoot . '/git/ref/tags/v_2.0'] = $correctTag;
        $GLOBALS['budget_calls'] = [];
        $publishedAgain = \Gallery\Services\check_application_update();
        $publishedCallCount = count($GLOBALS['budget_calls']);
        metadata_budget_assert(
            $publishedAgain['stable_release']['asset_id'] === 731
                && $publishedAgain['update_available']
                && !in_array($apiRoot . '/contents/app/bootstrap.php?ref=main',
                    $GLOBALS['budget_calls'], true),
            'A later publication must become eligible without reading the moving branch marker.',
        );
        $notes = \Gallery\Services\application_patch_notes_viewer_data('main');
        metadata_budget_assert(
            count($GLOBALS['budget_calls']) === $publishedCallCount
                && isset($notes['versions']['2.0'])
                && str_contains(
                    $notes['versions']['1.0']['markdown'],
                    'Installed package notes',
                ),
            'Viewer must reuse pending history while preferring installed package notes.',
        );
        $GLOBALS['budget_calls'] = [];
        \Gallery\Services\check_application_update(true);
        metadata_budget_assert(
            count($GLOBALS['budget_calls']) <= 4,
            'Repeated discovery must stay within the bounded branch and release metadata budget.',
        );
        $GLOBALS['budget_calls'] = [];
        $GLOBALS['budget_main_missing'] = true;
        $status = \Gallery\Services\check_application_update(true);
        metadata_budget_assert(
            $status['branch'] === 'master'
                && count($GLOBALS['budget_calls']) === 6,
            'A genuinely missing preferred branch must retain bootstrap/notes fallback and pending history on master.',
        );
        $GLOBALS['budget_calls'] = [];
        $GLOBALS['budget_policy_wait'] = true;
        $waitingPolicy = \Gallery\Services\check_application_update(true);
        metadata_budget_assert(
            $waitingPolicy['discovery_reason'] === 'github_policy_wait'
                && $GLOBALS['budget_calls'] === [],
            'An explicit check must respect the persisted provider wait window.',
        );
        $GLOBALS['budget_policy_wait'] = false;
        $GLOBALS['budget_status']['stable_release'] = $publishedAgain['stable_release'];
        $installed = \Gallery\Services\application_update_installed_status(
            '2.0',
            'main',
        );
        metadata_budget_assert(
            $installed['current_version'] === '2.0'
                && !$installed['update_available']
                && $GLOBALS['budget_calls'] === [],
            'Finalization must clear former availability without remote discovery.',
        );
        $rollback = \Gallery\Services\application_update_installed_status(
            '1.0',
            'main',
        );
        metadata_budget_assert(
            $rollback['update_available']
                && $rollback['latest_version'] === '2.0',
            'Rollback must preserve a known newer stable release.',
        );
    } finally {
        foreach (glob($GLOBALS['budget_root'] . '/cache/patch-notes/*.json')
            ?: [] as $path)
            unlink($path);
        if (is_dir($GLOBALS['budget_root'] . '/cache/patch-notes'))
            rmdir($GLOBALS['budget_root'] . '/cache/patch-notes');
        if (is_dir($GLOBALS['budget_root'] . '/cache'))
            rmdir($GLOBALS['budget_root'] . '/cache');
        unlink($GLOBALS['budget_root'] . '/PATCH_NOTES.md');
        rmdir($GLOBALS['budget_root']);
    }
    echo "Updater metadata budget: PASS\n";
}
