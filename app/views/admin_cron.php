<?php
/**
 * Project: PHP Gallery
 * Repository: https://github.com/klusik/PHP_gallery
 * File: app/views/admin_cron.php
 * Module Type: View
 * Purpose: Render a dense, accessible schedule table from prepared view data.
 * Responsibilities: Keep scheduler policy outside markup and retain native forms.
 * Author: Rudolf Klusal
 * License: MIT License (see LICENSE file in repository)
 */
declare(strict_types=1);
namespace Gallery\Views;
use function Gallery\Core\e;
use function Gallery\Core\render_header;
use function Gallery\Core\render_footer;
use function Gallery\Services\t;

/**
 * Render the compact schedule table and optional hosting-credential disclosure.
 * @param array{rows:list<array{id:string,name:string,cadence:string,cadence_seconds:int,next_at:?int,last_at:?int,state:string,state_label:string,can_run:bool,detail:string,next_label:string,last_label:string,settings_url:string,progress_from_at:?int,observed_at:int,progress_percent:?float}>,csrf:string,status_url:string,run_url:string,token_url:string,cron_url:string} $model Prepared rows, owner links and protected installation-specific endpoints.
 * @return void Emits the page without discovering policy or running tasks.
 */
function view_render_admin_cron(array $model): void
{
    $title = t('admin.cron.title', 'Cron Overview');
    render_header($title);
    echo '<section class="cron-overview ui-surface ui-surface--flat" data-cron-overview data-status-url="'
        . e($model['status_url']) . '" data-wait-progress-label="'
        . e(t('admin.cron.wait_progress', 'Elapsed time in this waiting window')) . '" data-unknown="'
        . e(t('admin.cron.unknown', 'Unknown')) . '" data-connection-error="'
        . e(t('admin.cron.connection_error', 'Refresh failed; showing last known state.'))
        . '"><header class="admin-workspace-header"><h1 id="cron-overview-title">' . e($title)
        . '</h1><button type="button" class="cron-icon cron-preview-toggle ui-button ui-button--icon" hidden'
        . ' data-cron-preview-toggle aria-pressed="false" data-pause-label="'
        . e(t('admin.cron.pause', 'Pause live preview')) . '" data-resume-label="'
        . e(t('admin.cron.resume', 'Resume live preview')) . '" title="'
        . e(t('admin.cron.pause', 'Pause live preview')) . '" aria-label="'
        . e(t('admin.cron.pause', 'Pause live preview')) . '">'
        . '<span data-cron-pause-icon>' . view_admin_menu_icon('pause')
        . '</span><span data-cron-resume-icon hidden>' . view_admin_menu_icon('play')
        . '</span></button></header><div class="cron-note">'
        . e(t('admin.cron.visitor_note', 'Jobs run when the next visitor opens the site. Hosting cron is optional.'))
        . ' <details class="cron-help ui-help"><summary class="ui-help__trigger" aria-controls="cron-timing-help" aria-label="'
        . e(t('admin.cron.timing_help',
            'Next eligible is a threshold, not an exact execution guarantee. With no visits, jobs wait.'))
        . '">?</summary><p class="ui-help__panel" id="cron-timing-help">' . e(t('admin.cron.timing_help',
            'Next eligible is a threshold, not an exact execution guarantee. With no visits, jobs wait.'))
        . '</p></details></div><div class="cron-table-scroll" tabindex="0" role="region" aria-labelledby="cron-overview-title"><table class="ui-table"><thead><tr class="ui-table__row">';
    foreach (['name' => 'Task', 'cadence_seconds' => 'Cadence',
        'next_at' => 'Next eligible', 'last_at' => 'Last run', 'state' => 'State'] as $key => $fallback) {
        echo '<th class="ui-table__heading" scope="col" aria-sort="' . ($key === 'next_at' ? 'ascending' : 'none')
            . '"><button type="button" class="ui-button ui-button--quiet" data-cron-sort="' . e($key) . '">'
            . e(t('admin.cron.column.' . $key, $fallback))
            . ' <span data-sort-glyph aria-hidden="true">'
            . ($key === 'next_at' ? '↑' : '↕') . '</span></button></th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($model['rows'] as $row) {
        echo '<tr class="ui-table__row" data-cron-task="' . e($row['id']) . '" data-state="'
            . e($row['state']) . '"><th class="ui-table__row-heading" scope="row"><div class="cron-task">'
            . '<form method="post" data-cron-run action="' . e($model['run_url']) . '">'
            . '<input type="hidden" name="csrf_token" value="' . e($model['csrf']) . '">'
            . '<input type="hidden" name="task" value="' . e($row['id']) . '">'
            . '<button type="submit" class="cron-icon cron-play ui-button ui-button--quiet ui-button--icon" title="'
            . e(t('admin.cron.run_now', 'Run now') . ': ' . $row['name'])
            . '" aria-label="' . e(t('admin.cron.run_now', 'Run now') . ': ' . $row['name'])
            . '"' . ($row['can_run'] ? '' : ' disabled') . '>'
            . view_admin_menu_icon('play') . '</button></form><a data-cell="name" href="'
            . e($row['settings_url']) . '" title="'
            . e(t('admin.cron.open_settings', 'Open task settings and controls')) . '">'
            . e($row['name']) . '</a></div></th><td class="ui-table__cell" data-cell="cadence">' . e($row['cadence'])
            . '</td><td class="ui-table__cell" data-cell="next_label"><span data-next-text>' . e($row['next_label']) . '</span>'
            . ($row['progress_percent'] !== null
                ? '<progress class="ui-progress__bar ui-progress__bar--thin cron-wait-progress" max="100" value="'
                    . e((string) $row['progress_percent']) . '" aria-label="'
                    . e(t('admin.cron.wait_progress', 'Elapsed time in this waiting window'))
                    . '" data-wait-from="' . (int) $row['progress_from_at'] . '" data-wait-until="'
                    . (int) $row['next_at'] . '" data-server-now="' . (int) $row['observed_at'] . '"></progress>' : '')
            . '</td><td class="ui-table__cell" data-cell="last_label">' . e($row['last_label'])
            . '</td><td class="ui-table__cell"><span class="ui-chip-badge" data-cell="state_label" data-ui-state="'
            . match ($row['state']) {
                'completed' => 'positive',
                'due', 'paused', 'unknown' => 'caution',
                'failed' => 'danger',
                default => 'neutral',
            } . '" aria-label="'
            . e($row['state_label'] . ': ' . $row['detail'])
            . '" title="' . e($row['detail']) . '">'
            . e($row['state_label']) . '</span><details class="ui-disclosure ui-disclosure--popover cron-row-detail">'
            . '<summary class="ui-disclosure__summary" aria-label="'
            . e(t('admin.cron.details', 'Show task details for {task}', ['task' => $row['name']]))
            . '" aria-controls="cron-task-detail-' . e($row['id']) . '">'
            . view_admin_menu_icon('more') . '</summary><div class="ui-disclosure__body" id="cron-task-detail-'
            . e($row['id']) . '"><p><strong>' . e($row['state_label']) . '</strong>: '
            . '<span data-cell="detail">' . e($row['detail']) . '</span></p></div></details></td></tr>';
    }
    echo '</tbody></table></div><p class="cron-feedback ui-feedback" data-ui-state="info" role="status" data-cron-feedback></p>'
        . '<p class="cron-connection ui-feedback" data-ui-state="uncertain" role="status" data-cron-connection></p>'
        . '<details class="cron-host ui-disclosure"><summary class="ui-disclosure__summary">'
        . e(t('admin.cron.hosting', 'Optional hosting cron')) . '</summary><div class="ui-disclosure__body"><p>'
        . e(t('admin.cron.hosting_help',
            'Optional: call this URL every 1–5 minutes. Task throttles and UTC windows still apply. Visitor scheduling always stays enabled.'))
        . '</p><p class="cron-host-safety">'
        . e(t('admin.cron.host_safety',
            'A secret 256-bit token, one accepted call per minute and shared task locks protect this URL from repeated HTTP triggers. Network-level flooding must be handled by the hosting provider.'))
        . '</p><div class="cron-host-controls"><label class="ui-field"><span class="ui-field__label">' . e(t('admin.cron.url', 'Protected URL'))
        . '</span><input class="ui-field__control" data-cron-url readonly type="text" autocomplete="off" value="'
        . e($model['cron_url']) . '"></label><button type="button" class="cron-icon ui-button ui-button--secondary ui-button--icon" data-cron-copy title="'
        . e(t('admin.cron.copy', 'Copy')) . '" aria-label="'
        . e(t('admin.cron.copy', 'Copy')) . '">' . view_admin_menu_icon('copy')
        . '</button><form method="post" data-cron-token action="' . e($model['token_url'])
        . '"><input type="hidden" name="csrf_token" value="' . e($model['csrf']) . '">'
        . '<button type="submit" class="cron-icon ui-button ui-button--secondary ui-button--icon" name="action" value="rotate" title="'
        . e(t('admin.cron.rotate', 'Create / regenerate URL')) . '" aria-label="'
        . e(t('admin.cron.rotate', 'Create / regenerate URL')) . '">'
        . view_admin_menu_icon('update') . '</button> '
        . '<button type="submit" class="cron-icon ui-button ui-button--danger ui-button--icon" name="action" value="revoke" title="'
        . e(t('admin.cron.revoke', 'Revoke URL')) . '" aria-label="'
        . e(t('admin.cron.revoke', 'Revoke URL')) . '">'
        . view_admin_menu_icon('trash') . '</button></form></div><pre data-cron-example>'
        . e($model['cron_url'] !== ''
            ? "curl -fsS '" . $model['cron_url'] . "' >/dev/null" : '')
        . '</pre></div></details>';
    echo '<script type="application/json" data-cron-initial>' . json_encode(
        $model['rows'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)
        . '</script></section>';
    render_footer();
}
