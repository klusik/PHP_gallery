<?php

/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/controllers/admin_configuration_audit.php
 * Module Type: Controller
 * Purpose: Serve the authenticated Configuration Audit panel, actions and explicit JSON export.
 * Responsibilities: Enforce Admin, CSRF and support-access policy; prepare safe view models and JSON responses.
 * Author: Rudolf Klusal
 * Contact: https://github.com/klusik
 * License: MIT License (see LICENSE file in repository)
 */

declare(strict_types=1);

namespace Gallery\Controllers;

use Throwable;
use function Gallery\Core\current_user;
use function Gallery\Core\cms_current_version;
use function Gallery\Core\cms_runtime_kernel;
use function Gallery\Core\request_method;
use function Gallery\Core\require_admin;
use function Gallery\Core\verify_csrf;
use function Gallery\Core\url_for;
use function Gallery\Services\configuration_audit_read;
use function Gallery\Services\configuration_audit_action;
use function Gallery\Services\t;
use function Gallery\Views\view_configuration_audit_value_text;
use function Gallery\Views\view_render_admin_configuration_audit_detail;

/**
 * Render the lazy audit panel or execute one explicitly requested audit action.
 * @return void Emits a bounded JSON envelope for dashboard fragment transport.
 */
function cms_admin_configuration_audit(): void
{
    require_admin();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    if (request_method() === 'GET') {
        $user = current_user();
        $supportAccess = is_array($user) && !empty($user['support_access']);
        $actorId = is_array($user) ? (int) ($user['id'] ?? 0) : 0;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        $bufferLevel = ob_get_level();
        try {
            $audit = configuration_audit_read(!$supportAccess && $actorId > 0 ? $actorId : null, true);
            ob_start();
            view_render_admin_configuration_audit_detail($audit, $supportAccess);
            echo json_encode(
                ['ok' => true, 'html' => (string) ob_get_clean(), 'audit' => configuration_audit_safe_summary($audit)],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            );
        } catch (Throwable) {
            while (ob_get_level() > $bufferLevel) {
                ob_end_clean();
            }
            http_response_code(503);
            echo json_encode(['ok' => false, 'error' => t('admin.configuration_audit.load_failed', 'Could not load the configuration audit. Try again.')], JSON_UNESCAPED_UNICODE);
        }
        return;
    }
    if (request_method() !== 'POST') {
        header('Allow: GET, POST');
        http_response_code(405);
        echo json_encode(['ok' => false]);
        return;
    }
    verify_csrf();
    $user = current_user();
    if (!is_array($user) || !empty($user['support_access'])) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => t('admin.configuration_audit.action_denied', 'This action is unavailable for this account.')], JSON_UNESCAPED_UNICODE);
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $action = $_POST['action'] ?? '';
    $findingId = $_POST['finding_id'] ?? '';
    $fingerprint = $_POST['fingerprint'] ?? '';
    $confirmed = ($_POST['confirmed'] ?? '') === '1';
    if (!is_string($action) || !is_string($findingId) || !is_string($fingerprint)) {
        http_response_code(422);
        echo json_encode(['ok' => false, 'outcome' => 'invalid'], JSON_UNESCAPED_UNICODE);
        return;
    }
    try {
        cms_runtime_kernel()->load('configuration-audit-work');
        $result = configuration_audit_action(
            (int) ($user['id'] ?? 0), $action, $findingId, $fingerprint, $confirmed,
        );
        $ok = ($result['outcome'] ?? '') === 'ok';
        if (!$ok) {
            http_response_code(($result['outcome'] ?? '') === 'stale' ? 409 : 422);
        }
        echo json_encode(
            ['ok' => $ok, 'outcome' => (string) ($result['outcome'] ?? 'unavailable'), 'audit' => configuration_audit_safe_summary((array) ($result['audit'] ?? []))],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
    } catch (Throwable) {
        http_response_code(503);
        echo json_encode(['ok' => false, 'outcome' => 'unavailable'], JSON_UNESCAPED_UNICODE);
    }
}

/**
 * Return a sanitized JSON export only after an explicit authorized request.
 * @return void Emits JSON with no fingerprints, routes, parameters, or actor data.
 */
function cms_admin_configuration_audit_export(): void
{
    require_admin();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    if (request_method() !== 'GET') {
        header('Allow: GET');
        http_response_code(405);
        echo json_encode(['ok' => false]);
        return;
    }
    $user = current_user();
    if (!is_array($user) || !empty($user['support_access'])) {
        http_response_code(403);
        echo json_encode(['ok' => false]);
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    try {
        $audit = configuration_audit_read((int) ($user['id'] ?? 0), true);
    } catch (Throwable) {
        http_response_code(503);
        echo json_encode(['ok' => false, 'error' => t('admin.configuration_audit.load_failed', 'Could not load the configuration audit. Try again.')], JSON_UNESCAPED_UNICODE);
        return;
    }
    $findings = [];
    foreach ((array) ($audit['findings'] ?? []) as $finding) {
        if (!is_array($finding)) {
            continue;
        }
        $valueFormat = (string) ($finding['value_format'] ?? 'value');
        $reason = (string) ($finding['reason'] ?? 'unavailable');
        $status = (string) ($finding['status'] ?? 'unknown');
        $setting = (string) ($finding['setting'] ?? '');
        $group = (string) ($finding['group'] ?? 'unknown');
        $label = (string) ($finding['label'] ?? '');
        $effective = $finding['effective'] ?? null;
        $default = $finding['default'] ?? null;
        $recommended = $finding['recommended'] ?? null;
        $toggle = $valueFormat === 'toggle';
        $source = (string) ($finding['source'] ?? 'unavailable');
        $severity = (string) ($finding['severity'] ?? 'info');
        $labelKey = (string) ($finding['label_key'] ?? 'admin.configuration_audit.setting.' . $setting);
        $findings[] = [
            'setting' => $setting,
            'group' => $group,
            'group_text' => t('admin.configuration_audit.group.' . $group, ucfirst($group)),
            'label' => t($labelKey, $label !== '' ? $label : $setting),
            'effective' => $toggle && $effective !== null ? $effective === '1' : $effective,
            'effective_text' => view_configuration_audit_value_text($effective, $valueFormat),
            'default' => $toggle && $default !== null ? $default === '1' : $default,
            'default_text' => view_configuration_audit_value_text($default, $valueFormat),
            'recommended' => $toggle && $recommended !== null ? $recommended === '1' : $recommended,
            'recommended_text' => view_configuration_audit_value_text($recommended, $valueFormat),
            'value_format' => $valueFormat,
            'status' => $status,
            'status_text' => t('admin.configuration_audit.status.' . $status, ucfirst(str_replace('_', ' ', $status))),
            'severity' => $severity,
            'severity_text' => t('admin.configuration_audit.severity.' . $severity, ucfirst($severity)),
            'source' => $source,
            'source_text' => t('admin.configuration_audit.source.' . $source, ucfirst($source)),
            'reason' => $reason,
            'reason_text' => t('admin.configuration_audit.reason.' . $reason, ucfirst(str_replace('_', ' ', $reason))),
            'ack' => (string) ($finding['ack'] ?? 'none'),
            'expires_at' => isset($finding['expires_at']) ? (int) $finding['expires_at'] : null,
        ];
    }
    header('Content-Disposition: attachment; filename="configuration-audit.json"');
    echo json_encode([
        'generated_at' => gmdate(DATE_ATOM),
        'app_version' => cms_current_version(),
        'last_success_at' => isset($audit['last_success_at'])
            ? gmdate(DATE_ATOM, (int) $audit['last_success_at']) : null,
        'coverage' => array_values(array_filter(
            array_map('strval', (array) ($audit['coverage'] ?? [])),
            static fn(string $setting): bool => $setting !== '',
        )),
        'freshness' => (string) ($audit['freshness'] ?? 'unavailable'),
        'counts' => (array) ($audit['counts'] ?? []),
        'limits' => t('admin.configuration_audit.export_limits', 'Status-only values describe whether a secret or optional value is present; they do not contain the underlying value.'),
        'findings' => $findings,
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/**
 * Keep action responses independent from finding identifiers and transport metadata.
 * @param array<string,mixed> $audit Service result.
 * @return array<string,mixed> Safe current summary values.
 */
function configuration_audit_safe_summary(array $audit): array
{
    return [
        'freshness' => (string) ($audit['freshness'] ?? 'unavailable'),
        'last_success_at' => isset($audit['last_success_at']) ? (int) $audit['last_success_at'] : null,
        'revision' => isset($audit['revision']) ? (string) $audit['revision'] : null,
        'counts' => (array) ($audit['counts'] ?? []),
    ];
}
