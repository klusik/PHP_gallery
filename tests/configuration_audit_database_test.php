<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: tests/configuration_audit_database_test.php
 * Module Type: Database Regression Test
 * Purpose: Exercise Configuration Audit persistence and acknowledgements on the disposable MySQL fixture.
 * Responsibilities: Verify stable revisions, scoped actions, rollback, retention and redaction.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);

namespace Gallery\Core {
    /** Return the explicitly provisioned disposable database to production owners.
     * @return \PDO Fixture-owned database connection.
     */
    function db(): \PDO { return $GLOBALS['configurationAuditFixtureDb']; }
}

namespace Gallery\Services {
    /** Render deterministic English fallbacks without loading installation catalogs.
     * @param string $key Localization key.
     * @param string|array<string,bool|float|int|string|null>|null $fallback English text or legacy parameters.
     * @param array<string,bool|float|int|string|null> $parameters Placeholder values.
     * @return string Fallback with the supplied placeholders replaced.
     */
    function t(string $key, string|array|null $fallback = null, array $parameters = []): string
    {
        if (is_array($fallback)) { $parameters = $fallback; $fallback = null; }
        $text = is_string($fallback) ? $fallback : $key;
        foreach ($parameters as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }
        return $text;
    }
}

namespace {
    /** Count prepared executions made through the real Configuration Audit PDO model.
     * Purpose: Assert the engine's bounded bulk-read and the detail query ceiling.
     * Type: PDOStatement subclass.
     * Consumers: Focused SQL-count assertions below.
     * @return void Captures every call to execute before delegating to MySQL.
     */
    final class ConfigurationAuditCountingStatement extends \PDOStatement
    {
        /** @var int Prepared statement executions since the last assertion reset. */
        public static int $executions = 0;

        /** PDO creates this statement only from its prepared owner connection.
         * @return void Initializes the instrumentation statement.
         */
        protected function __construct() {}

        /** Count the real execute and retain its exact database behavior.
         * @param array<int|string,mixed>|null $params Positional or named bindings.
         * @return bool Whether MySQL accepted the statement.
         */
        public function execute(?array $params = null): bool
        {
            ++self::$executions;
            return parent::execute($params);
        }
    }

    require_once __DIR__ . '/support/gallery_workflow_http.php';
    require_once __DIR__ . '/../app/models/configuration_audit.php';
    require_once __DIR__ . '/../app/services/configuration_audit_engine.php';
    require_once __DIR__ . '/../app/services/configuration_audit_status.php';
    require_once __DIR__ . '/../app/services/configuration_audit.php';

    use function GalleryWorkflow\check;
    use function GalleryWorkflow\fixtureDatabase;
    use function GalleryWorkflow\validateFixture;

    /** Keep test-local finding identities below the schema's 96 byte limit.
     * Type: int. Units: random bytes. Scope: one isolated finding prefix.
     * Consumers: ownership marker and synthetic finding IDs.
     * Rationale: 12 bytes provide a collision-resistant fixture namespace.
     */
    const CONFIGURATION_AUDIT_FIXTURE_RANDOM_BYTES = 12;

    /** Bound the independent fully bootstrapped engine and restore child.
     * Type: int. Units: seconds. Scope: one actual Configuration Audit pass.
     * Consumers: proc_open monitoring in this disposable database owner.
     * Rationale: 60 seconds comfortably covers a fresh application bootstrap,
     * one bounded scan and its verification while terminating a stuck child.
     */
    const CONFIGURATION_AUDIT_ENGINE_CHILD_TIMEOUT_SECONDS = 60;

    /** Poll the owned child without adding a shell or unbounded blocking read.
     * Type: int. Units: microseconds. Scope: engine probe child lifecycle.
     * Consumers: proc_get_status deadline monitor.
     * Rationale: 20000 microseconds provides prompt timeout cleanup with low CPU.
     */
    const CONFIGURATION_AUDIT_ENGINE_CHILD_POLL_MICROSECONDS = 20000;

    if (!getenv('GALLERY_WORKFLOW_FIXTURE')) {
        $required = getenv('GALLERY_WORKFLOW_REQUIRED') === '1';
        echo ($required ? 'BLOCKED' : 'SKIP')
            . " configuration audit requires the disposable workflow database\n";
        exit($required ? 1 : 0);
    }

    $pdo = null;
    $originalState = null;
    $originalAcknowledgements = [];
    $createdActorId = null;
    $originalSettings = [];
    $engineSettingKeys = [];
    try {
        $token = (string) getenv('GALLERY_WORKFLOW_TOKEN');
        $directory = validateFixture((string) getenv('GALLERY_WORKFLOW_FIXTURE'), $token);
        $pdo = fixtureDatabase($directory, $token);
        $GLOBALS['configurationAuditFixtureDb'] = $pdo;
        check($pdo->setAttribute(\PDO::ATTR_STATEMENT_CLASS,
            [ConfigurationAuditCountingStatement::class, []]),
            'Disposable MySQL must accept the SQL-count statement probe.');
        $originalState = $pdo->query(
            'SELECT * FROM configuration_audit_state WHERE id = 1',
        )->fetch(\PDO::FETCH_ASSOC);
        check(is_array($originalState), 'Configuration Audit singleton migration is missing.');
        $originalAcknowledgements = $pdo->query(
            'SELECT actor_id, finding_id, fingerprint, created_at, expires_at '
            . 'FROM configuration_audit_acknowledgements',
        )->fetchAll(\PDO::FETCH_ASSOC);
        $owner = $pdo->query(
            "SELECT id FROM users WHERE username = 'workflow_admin' AND role = 'admin'",
        )->fetchColumn();
        check(is_numeric($owner), 'Disposable fixture administrator is unavailable.');
        $actorId = (int) $owner;
        $actorName = 'configuration_audit_' . bin2hex(random_bytes(CONFIGURATION_AUDIT_FIXTURE_RANDOM_BYTES));
        $pdo->prepare(
            "INSERT INTO users (username, password_hash, role, created_at, updated_at) "
            . "VALUES (?, ?, 'admin', NOW(), NOW())",
        )->execute([$actorName, password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT)]);
        $createdActorId = (int) $pdo->lastInsertId();

        $engineSettingValues = [
            'public_language_selector_languages' => '["cs","en"]',
            'browser_upload_max_zip_batch_bytes' => '16777216',
            'pagination_columns' => 'invalid-fixture-value',
            'thumbnail_compatibility_mode' => 'legacy',
            'feature_flag.picture_game.enabled' => '1',
            'feature_flag.image_voting.enabled' => '0',
            'admin_legacy_upload_navigation_enabled' => '1',
            'password_reset_smtp_username' => 'private-test-user',
            'password_reset_smtp_password' => 'private-test-password',
        ];
        $noticeSetting = 'thumbnail_maintenance_notice_enabled';
        $engineSettingKeys = [
            ...array_keys($engineSettingValues),
            'gallery_trash_purge_batch',
            $noticeSetting,
            'thumbnail_notice_dismissed_until',
            'thumbnail_notice_dismissed_inventory',
        ];
        $engineSettingMarks = implode(',', array_fill(0, count($engineSettingKeys), '?'));
        $oldSettings = $pdo->prepare(
            "SELECT setting_key, setting_value, updated_at FROM app_settings WHERE setting_key IN ($engineSettingMarks)",
        );
        $oldSettings->execute($engineSettingKeys);
        foreach ($oldSettings->fetchAll(\PDO::FETCH_ASSOC) as $oldSetting) {
            $originalSettings[$oldSetting['setting_key']] = $oldSetting;
        }
        $saveSetting = $pdo->prepare(
            'INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, NOW()) '
            . 'ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=VALUES(updated_at)',
        );
        foreach ($engineSettingValues as $key => $value) {
            $saveSetting->execute([$key, $value]);
        }
        $pdo->prepare('DELETE FROM app_settings WHERE setting_key IN (?, ?, ?, ?)')
            ->execute([
                'gallery_trash_purge_batch',
                $noticeSetting,
                'thumbnail_notice_dismissed_until',
                'thumbnail_notice_dismissed_inventory',
            ]);

        $child = proc_open(
            [PHP_BINARY, __DIR__ . '/support/configuration_audit_engine_probe.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $childPipes,
            dirname(__DIR__),
            getenv(),
            ['bypass_shell' => true],
        );
        check(is_resource($child), 'Actual Configuration Audit child must start.');
        fclose($childPipes[0]);
        stream_set_blocking($childPipes[1], false);
        stream_set_blocking($childPipes[2], false);
        $childOutput = '';
        $childError = '';
        $childDeadline = hrtime(true)
            + CONFIGURATION_AUDIT_ENGINE_CHILD_TIMEOUT_SECONDS * 1_000_000_000;
        do {
            $childStatus = proc_get_status($child);
            $childOutput .= stream_get_contents($childPipes[1]);
            $childError .= stream_get_contents($childPipes[2]);
            if (!$childStatus['running']) { break; }
            if (hrtime(true) >= $childDeadline) {
                proc_terminate($child);
                throw new \RuntimeException('Actual Configuration Audit child exceeded its deadline.');
            }
            usleep(CONFIGURATION_AUDIT_ENGINE_CHILD_POLL_MICROSECONDS);
        } while (true);
        $childOutput .= stream_get_contents($childPipes[1]);
        $childError .= stream_get_contents($childPipes[2]);
        fclose($childPipes[1]);
        fclose($childPipes[2]);
        $childExit = proc_close($child);
        check($childExit === 0 || $childStatus['exitcode'] === 0,
            'Actual Configuration Audit engine/restore child failed.');
        $engineEvidence = json_decode($childOutput, true, flags: JSON_THROW_ON_ERROR);
        check(trim($childError) === '', 'Actual engine child must not emit PHP warnings.');
        $noticeFinding = $engineEvidence['setting.' . $noticeSetting] ?? [];
        check(($noticeFinding['effective'] ?? null) === '0'
            && ($noticeFinding['default'] ?? null) === '1'
            && ($noticeFinding['value_format'] ?? '') === 'toggle',
            'Configuration Audit must expose the disabled notice and its enabled default.');
        $engineEvidenceJson = json_encode($engineEvidence, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        check(($engineEvidence['setting.public_language_selector_languages']['status'] ?? '') === 'customized'
            && str_contains((string) ($engineEvidence['setting.public_language_selector_languages']['effective'] ?? ''), 'cs')
            && str_contains((string) ($engineEvidence['setting.public_language_selector_languages']['effective'] ?? ''), 'en'),
            'The real engine must canonically normalize the typed equivalent language list. Actual: ' . $engineEvidenceJson);
        check(($engineEvidence['setting.browser_upload_max_zip_batch_bytes']['effective'] ?? null) === '16'
            && ($engineEvidence['setting.browser_upload_max_zip_batch_bytes']['value_format'] ?? '') === 'value',
            'ZIP batch bytes must be represented to the audit as 16 MiB. Actual: ' . $engineEvidenceJson);
        check(($engineEvidence['setting.pagination_columns']['status'] ?? '') === 'invalid'
            && ($engineEvidence['setting.pagination_columns']['source'] ?? 'fallback') === 'fallback',
            'Invalid stored numeric input must report the canonical fallback without trusting the raw value. Actual: ' . $engineEvidenceJson);
        check(($engineEvidence['setting.thumbnail_compatibility_mode']['status'] ?? '') === 'legacy',
            'The real engine must report the active legacy thumbnail mode. Actual: ' . $engineEvidenceJson);
        check(($engineEvidence['feature.picture_game']['reason'] ?? '') === 'feature_dependency'
            && ($engineEvidence['feature.picture_game']['status'] ?? '') === 'conflicting'
            && ($engineEvidence['feature.picture_game']['value_format'] ?? '') === 'toggle',
            'A configured feature blocked by its dependency must be reported as a conflict. Actual: ' . $engineEvidenceJson);
        check(($engineEvidence['setting.admin_legacy_upload_navigation_enabled']['reset'] ?? false) === true
            && ($engineEvidence['setting.admin_legacy_upload_navigation_enabled']['value_format'] ?? '') === 'toggle'
            && ($engineEvidence['stale_restore'] ?? '') === 'stale'
            && ($engineEvidence['safe_restore']['outcome'] ?? '') === 'ok',
            'The real engine must expose safe verified restore and reject a newer Admin value. Actual: ' . $engineEvidenceJson);
        check(($engineEvidence['redacted'] ?? false) === true,
            'SMTP credentials must remain absent from the persisted real audit.');
        check(($engineEvidence['trash_absent_default']['stored_rows'] ?? -1) === 0
            && ($engineEvidence['trash_absent_default']['effective'] ?? null) === '25'
            && ($engineEvidence['trash_absent_default']['default'] ?? null) === '25'
            && ($engineEvidence['trash_absent_default']['finding'] ?? true) === false,
            'An absent Trash batch setting must use its effective owner default without a customized finding.');

        $prefix = 'setting.audit_fixture_' . bin2hex(random_bytes(CONFIGURATION_AUDIT_FIXTURE_RANDOM_BYTES));
        $mainId = $prefix . '.main';
        $retiredId = $prefix . '.retired';
        $criticalId = $prefix . '.critical';
        $mainFingerprint = hash('sha256', $prefix . ':main-state');
        $retiredFingerprint = hash('sha256', $prefix . ':retired-state');
        $snapshot = ['coverage' => ['fixture_scope'], 'findings' => [
            $mainId => ['id' => $mainId, 'fingerprint' => $mainFingerprint,
                'severity' => 'warning', 'status' => 'customized', 'setting' => $prefix,
                'label' => 'Fixture setting',
                'effective' => '1', 'default' => '0', 'value_format' => 'toggle', 'non_default' => true],
            $retiredId => ['id' => $retiredId, 'fingerprint' => $retiredFingerprint,
                'severity' => 'info', 'status' => 'customized', 'setting' => $prefix . '_retired',
                'label' => 'Retired fixture setting',
                'effective' => 'configured', 'default' => 'configured', 'non_default' => true],
            $criticalId => ['id' => $criticalId, 'fingerprint' => hash('sha256', $prefix . ':critical-state'),
                'severity' => 'critical', 'status' => 'conflicting', 'setting' => $prefix . '_critical',
                'label' => 'Critical fixture setting', 'effective' => 'configured',
                'default' => 'configured', 'non_default' => true],
        ]];
        $payload = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $revision = hash('sha256', $payload);
        $pdo->beginTransaction();
        $pdo->exec('DELETE FROM configuration_audit_acknowledgements');
        $pdo->prepare('UPDATE configuration_audit_state SET generation=41,published_generation=41,
            last_attempt_at=NULL,last_success_at=?,last_duration_ms=3,outcome="succeeded",
            revision=?,total=3,non_default=3,issues=1,recommendations=0,critical=1,covered=1,payload=? WHERE id=1')
            ->execute([time(), $revision, $payload]);
        $pdo->commit();

        ConfigurationAuditCountingStatement::$executions = 0;
        \Gallery\Models\configuration_audit_model_settings();
        check(ConfigurationAuditCountingStatement::$executions === 1,
            'Configuration inputs must be fetched in one bounded bulk SELECT.');
        ConfigurationAuditCountingStatement::$executions = 0;

        $same = \Gallery\Services\configuration_audit_read($actorId, true);
        check(ConfigurationAuditCountingStatement::$executions === 1,
            'A detailed account projection must use one joined/correlated SQL statement.');
        check($same['revision'] === $revision && count($same['findings']) === 3
            && $same['counts']['total'] === 3,
            'Real detail projection must decode the current published snapshot.');
        $unchangedResult = \Gallery\Models\configuration_audit_model_transaction(
            static fn(): array => ['revision' => \Gallery\Services\configuration_audit_store($snapshot, $revision, time())],
        );
        $unchangedRevision = $unchangedResult['revision'];
        $unchanged = $pdo->query('SELECT revision,payload FROM configuration_audit_state WHERE id=1')
            ->fetch(\PDO::FETCH_ASSOC);
        check($unchangedRevision === $revision && $unchanged['revision'] === $revision
            && $unchanged['payload'] === $payload,
            'Equivalent evaluation must preserve its published revision and bytes.');

        $pdo->prepare('INSERT INTO configuration_audit_acknowledgements '
            . '(actor_id,finding_id,fingerprint,created_at,expires_at) VALUES (?,?,?,?,?)')
            ->execute([$actorId, $criticalId, hash('sha256', $prefix . ':critical-state'),
                time() - 10, time() - 1]);
        \Gallery\Models\configuration_audit_model_transaction(
            static fn(): array => ['revision' => \Gallery\Services\configuration_audit_store($snapshot, $revision, time())],
        );
        $expiredCount = $pdo->prepare('SELECT COUNT(*) FROM configuration_audit_acknowledgements '
            . 'WHERE actor_id=? AND finding_id=?');
        $expiredCount->execute([$actorId, $criticalId]);
        check((int) $expiredCount->fetchColumn() === 0,
            'Expired acknowledgements must be removed during a successful evaluation.');

        $noConsent = \Gallery\Services\configuration_audit_action(
            $actorId, 'ignore', $mainId, $mainFingerprint, false,
        );
        check($noConsent['outcome'] === 'invalid', 'Permanent ignore requires explicit confirmation.');
        $badScope = \Gallery\Services\configuration_audit_action(
            $actorId, 'ignore', $mainId, str_repeat('0', 64), true,
        );
        check($badScope['outcome'] === 'stale', 'A mismatched current fingerprint must not acknowledge.');
        $critical = \Gallery\Services\configuration_audit_action(
            $actorId, 'ignore', $criticalId, hash('sha256', $prefix . ':critical-state'), true,
        );
        check($critical['outcome'] === 'invalid', 'Critical findings cannot be permanently ignored.');
        $snoozed = \Gallery\Services\configuration_audit_action(
            $actorId, 'snooze', $mainId, $mainFingerprint, false,
        );
        check($snoozed['outcome'] === 'ok', 'Seven-day snooze must persist for the authorized account.');
        $expiry = $pdo->prepare('SELECT expires_at FROM configuration_audit_acknowledgements '
            . 'WHERE actor_id=? AND finding_id=?');
        $expiry->execute([$actorId, $mainId]);
        $expiresAt = (int) $expiry->fetchColumn();
        check($expiresAt >= time() + 604798 && $expiresAt <= time() + 604801,
            'Snooze expiry must be exactly seven server days.');
        $otherActorView = \Gallery\Services\configuration_audit_read($createdActorId, true);
        check($otherActorView['findings'][0]['ack'] === 'none',
            'Acknowledgements must be isolated by actor identity.');
        $otherRecall = \Gallery\Services\configuration_audit_action(
            $createdActorId, 'recall_all', '', '', false,
        );
        check($otherRecall['outcome'] === 'ok', 'RCL should complete for the selected actor.');
        $expiry->execute([$actorId, $mainId]);
        check((int) $expiry->fetchColumn() === $expiresAt,
            'RCL for another account must retain the original acknowledgement.');

        $ignored = \Gallery\Services\configuration_audit_action(
            $actorId, 'ignore', $retiredId, $retiredFingerprint, true,
        );
        check($ignored['outcome'] === 'ok', 'Confirmed noncritical ignore must be accepted.');
        $changed = ['coverage' => ['fixture_scope'], 'findings' => [
            $mainId => $snapshot['findings'][$mainId],
            $criticalId => $snapshot['findings'][$criticalId],
        ]];
        $changedResult = \Gallery\Models\configuration_audit_model_transaction(
            static fn(): array => ['revision' => \Gallery\Services\configuration_audit_store($changed, $revision, time())],
        );
        $changedRevision = $changedResult['revision'];
        $remaining = $pdo->prepare('SELECT COUNT(*) FROM configuration_audit_acknowledgements '
            . 'WHERE actor_id=? AND finding_id=?');
        $remaining->execute([$actorId, $retiredId]);
        check($changedRevision !== $revision && (int) $remaining->fetchColumn() === 0,
            'Publishing changed finding identities must retire obsolete acknowledgements.');

        $generationBeforeRollback = (int) $pdo->query(
            'SELECT generation FROM configuration_audit_state WHERE id=1',
        )->fetchColumn();
        $settingBeforeRollback = $pdo->prepare(
            'SELECT setting_value FROM app_settings WHERE setting_key=?',
        );
        $settingBeforeRollback->execute(['pagination_columns']);
        $paginationBeforeRollback = $settingBeforeRollback->fetchColumn();
        try {
            \Gallery\Models\configuration_audit_model_transaction(
                static function (): array {
                    \Gallery\Core\db()->prepare(
                        'UPDATE app_settings SET setting_value=? WHERE setting_key=?',
                    )->execute(['9', 'pagination_columns']);
                    \Gallery\Models\configuration_audit_model_mark_changed();
                    throw new \RuntimeException('Expected rollback probe.');
                },
            );
            throw new \RuntimeException('Expected audit transaction rollback was not raised.');
        } catch (\RuntimeException $exception) {
            check($exception->getMessage() === 'Expected rollback probe.',
                'The injected rollback probe must be the observed exception.');
        }
        check((int) $pdo->query('SELECT generation FROM configuration_audit_state WHERE id=1')->fetchColumn()
            === $generationBeforeRollback, 'Revision invalidation must roll back with its owning mutation.');
        $settingBeforeRollback->execute(['pagination_columns']);
        check($settingBeforeRollback->fetchColumn() === $paginationBeforeRollback,
            'A rolled-back configuration write and its audit invalidation must both preserve prior state.');

        $secret = 'configuration-audit-redaction-secret-' . bin2hex(random_bytes(8));
        $redacted = \Gallery\Services\configuration_audit_compare([
            'id' => 'site_name', 'key' => 'site_name', 'group' => 'general',
            'label' => 'Site name', 'label_key' => 'admin.settings.site_name',
            'status' => 'customized', 'severity' => 'info', 'source' => 'configured',
            'default' => '', 'current' => $secret, 'input_type' => 'text', 'validation' => [],
            'migration_required' => false, 'central_editable' => false,
        ], []);
        check(is_array($redacted) && !str_contains(json_encode($redacted, JSON_THROW_ON_ERROR), $secret),
            'Arbitrary text must be compared without persisting its literal value or digest.');
        $inheritedCount = \Gallery\Services\configuration_audit_compare([
            'id' => 'home_gallery_grid_columns', 'key' => 'home_gallery_grid_columns',
            'group' => 'appearance', 'label' => 'Home gallery columns', 'source' => 'configured',
            'default' => '1', 'current' => '2', 'input_type' => 'summary',
            'migration_required' => false, 'central_editable' => false,
        ], ['home_gallery_grid_columns' => '2']);
        check(($inheritedCount['value_format'] ?? '') === 'value'
            && ($inheritedCount['default'] ?? null) === '1',
            'An inherited numeric default of one must remain a quantity.');

        $origin = json_decode(
            (string) file_get_contents($directory . '/endpoint.json'), true, 512, JSON_THROW_ON_ERROR,
        )['url'];
        $anonymous = new \GalleryWorkflow\Http($origin);
        $denied = $anonymous->request('/index.php?page=admin_configuration_audit');
        check(in_array($denied['status'], [302, 401, 403], true),
            'Unauthenticated audit detail request must not expose findings.');
        $seed = json_decode((string) file_get_contents($directory . '/seed.json'), true,
            512, JSON_THROW_ON_ERROR);
        $admin = new \GalleryWorkflow\Http($origin);
        $csrf = $admin->login($seed);
        $mediaSettings = '/index.php?page=admin_settings&section=media';
        $disableNotice = ['settings' => [$noticeSetting => '0']];
        $anonymousChange = $anonymous->request($mediaSettings, [
            ...$disableNotice, 'csrf_token' => $csrf,
        ], true);
        $csrfDenied = $admin->request($mediaSettings, $disableNotice, true);
        $settingBeforeRollback->execute([$noticeSetting]);
        check(in_array($anonymousChange['status'], [302, 401, 403], true)
            && $csrfDenied['status'] === 400
            && $settingBeforeRollback->fetchColumn() === '1',
            'Anonymous and CSRF-less settings POSTs must preserve the re-enabled notice preference.');
        $detailResponse = $admin->request(
            '/index.php?page=admin_configuration_audit', null, true,
        );
        check($detailResponse['status'] === 200 && ($detailResponse['json']['ok'] ?? false) === true,
            'Authenticated detail endpoint must return the actual persisted finding.');
        $export = $admin->request('/index.php?page=admin_configuration_audit_export', null, true);
        $exportedToggle = $export['json']['findings'][0] ?? [];
        check($export['status'] === 200 && ($exportedToggle['effective'] ?? null) === true
            && ($exportedToggle['default'] ?? null) === false
            && ($exportedToggle['effective_text'] ?? '') === 'On'
            && ($exportedToggle['default_text'] ?? '') === 'Off'
            && str_contains((string) ($detailResponse['json']['html'] ?? ''), '>On</span><small>Default: Off</small>'),
            'Toggles must use localized labels on Dashboard and semantic booleans in JSON.');
        $withoutCsrf = $admin->request('/index.php?page=admin_configuration_audit', [
            'action' => 'recall_all',
        ], true);
        check($withoutCsrf['status'] === 400, 'Configuration Audit must reject POST without the session CSRF token.');
        $httpNoConsent = $admin->request('/index.php?page=admin_configuration_audit', [
            'csrf_token' => $csrf, 'action' => 'ignore', 'finding_id' => $mainId,
            'fingerprint' => $mainFingerprint,
        ], true);
        check($httpNoConsent['status'] === 422
            && ($httpNoConsent['json']['outcome'] ?? '') === 'invalid',
            'The real Admin action endpoint must enforce explicit permanent-ignore consent.');
        echo "PASS Configuration Audit real engine vectors, safe/stale restore, SQL budgets, MySQL revisions, actor scope, retention, rollback, redaction and HTTP boundaries\n";
    } finally {
        if (is_array($originalState) && $pdo instanceof \PDO) {
            if ($pdo->inTransaction()) { $pdo->rollBack(); }
            $pdo->beginTransaction();
            $pdo->exec('DELETE FROM configuration_audit_acknowledgements');
            if ($originalAcknowledgements !== []) {
                $insert = $pdo->prepare('INSERT INTO configuration_audit_acknowledgements '
                    . '(actor_id,finding_id,fingerprint,created_at,expires_at) VALUES (?,?,?,?,?)');
                foreach ($originalAcknowledgements as $ack) {
                    $insert->execute(array_values($ack));
                }
            }
            $pdo->prepare('UPDATE configuration_audit_state SET generation=?,published_generation=?,
                last_attempt_at=?,last_success_at=?,last_duration_ms=?,outcome=?,revision=?,total=?,
                non_default=?,issues=?,recommendations=?,critical=?,covered=?,payload=? WHERE id=1')
                ->execute(array_values(array_intersect_key($originalState, array_flip([
                    'generation','published_generation','last_attempt_at','last_success_at','last_duration_ms',
                    'outcome','revision','total','non_default','issues','recommendations','critical','covered','payload',
                ]))));
            $pdo->commit();
        }
        if ($engineSettingKeys !== [] && $pdo instanceof \PDO) {
            foreach ($engineSettingKeys as $settingKey) {
                if (isset($originalSettings[$settingKey])) {
                    $setting = $originalSettings[$settingKey];
                    $pdo->prepare(
                        'INSERT INTO app_settings (setting_key, setting_value, updated_at) VALUES (?, ?, ?) '
                        . 'ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value), updated_at=VALUES(updated_at)',
                    )->execute([$settingKey, $setting['setting_value'], $setting['updated_at']]);
                } else {
                    $pdo->prepare('DELETE FROM app_settings WHERE setting_key=?')->execute([$settingKey]);
                }
            }
        }
        if ($createdActorId !== null && $pdo instanceof \PDO) {
            $pdo->prepare('DELETE FROM users WHERE id=?')->execute([$createdActorId]);
        }
    }
}
