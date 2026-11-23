<?php

declare(strict_types=1);

require_once __DIR__ . '/editor-dashboard-render.php';
require_once __DIR__ . '/whatsapp-messages.php';
require_once __DIR__ . '/site-datetime.php';
/**
 * @param list<array<string, mixed>> $tasks
 * @return list<array<string, mixed>>
 */
function akh_editor_desk_dedupe_tasks_by_id(array $tasks): array
{
    $out = [];
    $seen = [];
    foreach ($tasks as $t) {
        if (!is_array($t)) {
            continue;
        }
        $nid = akh_task_normalize_id((string) ($t['id'] ?? ''));
        if ($nid === '' || isset($seen[$nid])) {
            continue;
        }
        $seen[$nid] = true;
        $out[] = $t;
    }

    return $out;
}

/**
 * Build the same board slices as editor/dashboard.php for API + live sync.
 *
 * @return array{
 *   newTasks: list<array<string, mixed>>,
 *   mine: list<array<string, mixed>>,
 *   dashboardAlerts: array<string, array<string, mixed>>,
 *   seenNew: list<string>,
 *   editorReminderCodes: array<string, bool>,
 *   editorMeetingRows: list<array<string, mixed>>
 * }
 */
function akh_editor_desk_board_context(string $editorUsername): array
{
    require_once __DIR__ . '/dashboard-alerts.php';
    require_once __DIR__ . '/meeting-requests.php';
    require_once __DIR__ . '/whatsapp-tasks.php';

    $editorUsername = strtolower(trim($editorUsername));
    akh_wa_sync_whatsapp_pool_to_studio_board();
    if ($editorUsername !== '') {
        akh_wa_sync_for_editor($editorUsername);
    }

    $all = akh_tasks_all_sorted();
    $newTasks = array_values(array_filter($all, static function (array $t): bool {
        return akh_task_editor_pool_eligible($t);
    }));
    usort($newTasks, static function (array $a, array $b): int {
        $cmp = strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
        if ($cmp !== 0) {
            return $cmp;
        }
        $cmp = strcmp((string) ($b['updated_at'] ?? ''), (string) ($a['updated_at'] ?? ''));
        if ($cmp !== 0) {
            return $cmp;
        }

        return strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
    });
    $mine = array_values(array_filter($all, static function (array $t) use ($editorUsername): bool {
        return strtolower(trim((string) ($t['assigned_editor'] ?? ''))) === $editorUsername;
    }));
    $closed = array_values(array_filter($mine, static function (array $t): bool {
        return strtolower(trim((string) ($t['status'] ?? ''))) === 'closed';
    }));
    $cancelled = array_values(array_filter($mine, static function (array $t): bool {
        return strtolower(trim((string) ($t['status'] ?? ''))) === 'cancelled';
    }));
    $mine = array_values(array_filter($mine, static function (array $t): bool {
        return !akh_task_status_is_archive((string) ($t['status'] ?? ''));
    }));

    $dashboardAlerts = akh_dashboard_alerts_for_editor($editorUsername);
    $mineIds = [];
    $closedIds = [];
    $cancelledIds = [];
    foreach ($mine as $t) {
        $nid = akh_task_normalize_id((string) ($t['id'] ?? ''));
        if ($nid !== '') {
            $mineIds[$nid] = true;
        }
    }
    foreach ($closed as $t) {
        $nid = akh_task_normalize_id((string) ($t['id'] ?? ''));
        if ($nid !== '') {
            $closedIds[$nid] = true;
        }
    }
    foreach ($cancelled as $t) {
        $nid = akh_task_normalize_id((string) ($t['id'] ?? ''));
        if ($nid !== '') {
            $cancelledIds[$nid] = true;
        }
    }
    foreach (array_keys($dashboardAlerts) as $alertTaskId) {
        if (isset($mineIds[$alertTaskId]) || isset($closedIds[$alertTaskId]) || isset($cancelledIds[$alertTaskId])) {
            continue;
        }
        $extra = akh_task_notification_editor_board_row($alertTaskId, $editorUsername);
        if (!is_array($extra)) {
            continue;
        }
        $nid = akh_task_normalize_id((string) ($extra['id'] ?? ''));
        $extraSt = strtolower(trim((string) ($extra['status'] ?? '')));
        if ($extraSt === 'closed') {
            $closed[] = $extra;
            if ($nid !== '') {
                $closedIds[$nid] = true;
            }
        } elseif ($extraSt === 'cancelled') {
            $cancelled[] = $extra;
            if ($nid !== '') {
                $cancelledIds[$nid] = true;
            }
        } else {
            $mine[] = $extra;
            if ($nid !== '') {
                $mineIds[$nid] = true;
            }
        }
    }
    // Keep editor lists anchored to task creation time. updated_at changes for
    // routine syncs and message activity, which otherwise makes tasks jump on
    // every live refresh despite no change to the task's position.
    $stableTaskOrder = static function (array $a, array $b): int {
        $cmp = strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
        if ($cmp !== 0) {
            return $cmp;
        }
        $cmp = strcmp((string) ($b['updated_at'] ?? ''), (string) ($a['updated_at'] ?? ''));
        if ($cmp !== 0) {
            return $cmp;
        }

        return strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
    };
    usort($closed, $stableTaskOrder);
    usort($cancelled, $stableTaskOrder);
    usort($mine, static function (array $a, array $b) use ($dashboardAlerts): int {
        $aid = akh_task_normalize_id((string) ($a['id'] ?? ''));
        $bid = akh_task_normalize_id((string) ($b['id'] ?? ''));
        $aa = $dashboardAlerts[$aid] ?? null;
        $ab = $dashboardAlerts[$bid] ?? null;
        $pa = is_array($aa) ? (int) ($aa['priority'] ?? 0) : 0;
        $pb = is_array($ab) ? (int) ($ab['priority'] ?? 0) : 0;
        if ($pa !== $pb) {
            return $pb <=> $pa;
        }
        if ($pa > 0 && $pb > 0) {
            $ta = (string) ($aa['created_at'] ?? '');
            $tb = (string) ($ab['created_at'] ?? '');
            $cmp = strcmp($tb, $ta);
            if ($cmp !== 0) {
                return $cmp;
            }
        }
        // Keep the base ordering stable across polling. updated_at is mutable
        // when messages/syncs arrive, so use it only as a tie-breaker for
        // imported rows that have no creation timestamp.
        $createdA = trim((string) ($a['created_at'] ?? ''));
        $createdB = trim((string) ($b['created_at'] ?? ''));
        $cmp = strcmp($createdB, $createdA);
        if ($cmp === 0 && ($createdA === '' || $createdB === '')) {
            $cmp = strcmp((string) ($b['updated_at'] ?? ''), (string) ($a['updated_at'] ?? ''));
        }
        if ($cmp !== 0) {
            return $cmp;
        }

        return strcmp((string) ($a['id'] ?? ''), (string) ($b['id'] ?? ''));
    });

    $mine = akh_editor_desk_dedupe_tasks_by_id($mine);
    $closed = akh_editor_desk_dedupe_tasks_by_id($closed);
    $cancelled = akh_editor_desk_dedupe_tasks_by_id($cancelled);
    $newTasks = akh_editor_desk_dedupe_tasks_by_id($newTasks);

    $seenNew = akh_task_editor_seen_load()[$editorUsername] ?? [];
    $editorMeetingRows = akh_meeting_request_scheduled_for_editor($editorUsername);
    $editorReminderCodes = [];
    foreach (akh_meeting_request_upcoming_reminders_for_editor($editorUsername) as $r) {
        $c = akh_task_normalize_id((string) ($r['task_code'] ?? ''));
        if ($c !== '') {
            $editorReminderCodes[$c] = true;
        }
    }

    return [
        'newTasks' => $newTasks,
        'mine' => $mine,
        'closed' => $closed,
        'cancelled' => $cancelled,
        'dashboardAlerts' => $dashboardAlerts,
        'seenNew' => is_array($seenNew) ? $seenNew : [],
        'editorReminderCodes' => $editorReminderCodes,
        'editorMeetingRows' => $editorMeetingRows,
    ];
}

/**
 * @param array<string, mixed> $vm
 * @return array<string, mixed>
 */
function akh_editor_desk_list_row_json(array $vm): array
{
    $t = $vm['task'];
    $alert = $vm['task_alert'];
    $priority = is_array($alert) ? (int) ($alert['priority'] ?? 0) : 0;

    $section = (string) $vm['section'];
    $listAt = $section === 'pool'
        ? (string) (($t['created_at'] ?? '') !== '' ? $t['created_at'] : ($t['updated_at'] ?? ''))
        : (string) (($t['updated_at'] ?? '') !== '' ? $t['updated_at'] : ($t['created_at'] ?? ''));
    if (is_array($alert) && trim((string) ($alert['created_at'] ?? '')) !== '') {
        $listAt = (string) $alert['created_at'];
    }

    $displayAtRaw = (string) (($t['updated_at'] ?? '') !== '' ? $t['updated_at'] : ($t['created_at'] ?? ''));

    return [
        'id' => (string) $vm['tid'],
        'section' => $section,
        'title' => (string) $vm['headline'],
        'type_label' => (string) ($vm['type_label'] ?? ''),
        'show_type' => (bool) ($vm['show_type'] ?? false),
        'list_unread' => (bool) ($vm['list_unread'] ?? false),
        'search' => strtolower(implode(' ', array_filter([
            (string) $vm['tid'],
            (string) $vm['headline'],
            (string) ($vm['type_label'] ?? ''),
            (string) ($vm['customer_label'] ?? ''),
            (string) ($t['client_username'] ?? ''),
            akh_task_status_label((string) $vm['status']),
        ], static fn (string $p): bool => trim($p) !== ''))),
        'client' => (string) ($vm['customer_label'] ?? akh_editor_task_customer_display_name($t)),
        'customer_tone' => (string) ($vm['customer_tone'] ?? 'unknown'),
        'status' => (string) $vm['status'],
        'status_label' => akh_task_status_label((string) $vm['status']),
        'status_slug' => (string) $vm['status_slug'],
        'updated_at' => akh_datetime_to_iso8601((string) ($t['updated_at'] ?? '')),
        'created_at' => akh_datetime_to_iso8601((string) ($t['created_at'] ?? '')),
        'display_at' => akh_datetime_to_iso8601($displayAtRaw),
        'list_at' => akh_datetime_to_iso8601($listAt),
        'notify' => (bool) $vm['notify'],
        'unseen_new' => (bool) $vm['unseen_new'],
        'has_reminder' => (bool) $vm['has_reminder'],
        'meeting_unread' => (bool) ($vm['meeting_unread'] ?? false),
        'preview_approved' => (bool) ($vm['preview_approved'] ?? false),
        'priority' => $priority,
        'ack_new' => (bool) $vm['ack_new'],
        'ack_editor' => (bool) $vm['ack_editor'],
        'ack_meeting' => (bool) ($vm['ack_meeting'] ?? false),
        'msg_count' => count(akh_task_merged_conversation_list($t)),
        'unread_msg_count' => akh_wa_message_unread_count_for_task((string) $vm['tid_norm']),
        'msg_sig' => akh_task_merged_conversation_sig($t),
        'from_whatsapp' => (string) ($t['edit_type'] ?? '') === 'studio_admin'
            || strtolower(trim((string) ($t['client_username'] ?? ''))) === 'whatsapp',
    ];
}

/**
 * @return array{pool: list<array<string, mixed>>, mine: list<array<string, mixed>>, meetings: list<array<string, string>>}
 */
function akh_editor_desk_lists_json(string $editorUsername): array
{
    $ctx = akh_editor_desk_board_context($editorUsername);
    $pool = [];
    foreach ($ctx['newTasks'] as $t) {
        $vm = akh_editor_task_view_model(
            $t,
            $editorUsername,
            $ctx['dashboardAlerts'],
            $ctx['editorReminderCodes'],
            $ctx['seenNew'],
            'pool'
        );
        $pool[] = akh_editor_desk_list_row_json($vm);
    }
    $mine = [];
    foreach ($ctx['mine'] as $t) {
        $vm = akh_editor_task_view_model(
            $t,
            $editorUsername,
            $ctx['dashboardAlerts'],
            $ctx['editorReminderCodes'],
            $ctx['seenNew'],
            'mine'
        );
        $mine[] = akh_editor_desk_list_row_json($vm);
    }
    $closed = [];
    foreach ($ctx['closed'] as $t) {
        $vm = akh_editor_task_view_model(
            $t,
            $editorUsername,
            $ctx['dashboardAlerts'],
            $ctx['editorReminderCodes'],
            $ctx['seenNew'],
            'closed'
        );
        $closed[] = akh_editor_desk_list_row_json($vm);
    }
    $cancelled = [];
    foreach ($ctx['cancelled'] as $t) {
        $vm = akh_editor_task_view_model(
            $t,
            $editorUsername,
            $ctx['dashboardAlerts'],
            $ctx['editorReminderCodes'],
            $ctx['seenNew'],
            'cancelled'
        );
        $cancelled[] = akh_editor_desk_list_row_json($vm);
    }
    $meetings = [];
    foreach ($ctx['editorMeetingRows'] as $desk) {
        if (!is_array($desk) || (string) ($desk['task_code'] ?? '') === '') {
            continue;
        }
        $meetings[] = $desk;
    }

    return ['pool' => $pool, 'mine' => $mine, 'closed' => $closed, 'cancelled' => $cancelled, 'meetings' => $meetings];
}

/**
 * @param array<string, mixed> $t
 */
function akh_editor_desk_task_section(array $t, string $editorUsername): string
{
    $editorUsername = strtolower(trim($editorUsername));
    $assigned = strtolower(trim((string) ($t['assigned_editor'] ?? '')));
    if ($assigned !== '' && $assigned === $editorUsername) {
        $st = strtolower(trim((string) ($t['status'] ?? '')));
        if ($st === 'closed') {
            return 'closed';
        }
        if ($st === 'cancelled') {
            return 'cancelled';
        }

        return 'mine';
    }
    if (akh_task_editor_pool_eligible($t)) {
        return 'pool';
    }

    return 'mine';
}

/**
 * @param array{
 *   newTasks: list<array<string, mixed>>,
 *   mine: list<array<string, mixed>>,
 *   dashboardAlerts: array<string, array<string, mixed>>,
 *   seenNew: list<string>,
 *   editorReminderCodes: array<string, bool>
 * } $ctx
 * @return array{task: array<string, mixed>, section: string}|null
 */
function akh_editor_desk_find_task_in_ctx(array $ctx, string $editorUsername, string $taskId): ?array
{
    $taskId = trim($taskId);
    if ($taskId === '') {
        return null;
    }

    foreach ($ctx['mine'] as $t) {
        if (akh_task_ids_match((string) ($t['id'] ?? ''), $taskId)) {
            return [
                'task' => $t,
                'section' => akh_editor_desk_task_section($t, $editorUsername),
            ];
        }
    }
    foreach ($ctx['newTasks'] as $t) {
        if (akh_task_ids_match((string) ($t['id'] ?? ''), $taskId)) {
            return [
                'task' => $t,
                'section' => akh_editor_desk_task_section($t, $editorUsername),
            ];
        }
    }
    foreach ($ctx['closed'] as $t) {
        if (akh_task_ids_match((string) ($t['id'] ?? ''), $taskId)) {
            return ['task' => $t, 'section' => 'closed'];
        }
    }
    foreach ($ctx['cancelled'] as $t) {
        if (akh_task_ids_match((string) ($t['id'] ?? ''), $taskId)) {
            return ['task' => $t, 'section' => 'cancelled'];
        }
    }

    return null;
}

/**
 * @return array{task: array<string, mixed>, section: string}|null
 */
function akh_editor_desk_find_task(string $editorUsername, string $taskId): ?array
{
    $ctx = akh_editor_desk_board_context($editorUsername);

    return akh_editor_desk_find_task_in_ctx($ctx, $editorUsername, $taskId);
}

function akh_editor_desk_panel_html(string $editorUsername, string $taskId, string $csrf): string
{
    $taskId = trim($taskId);
    if ($taskId === '') {
        return '';
    }

    $ctx = akh_editor_desk_board_context($editorUsername);
    $found = akh_editor_desk_find_task_in_ctx($ctx, $editorUsername, $taskId);
    if ($found === null) {
        return '';
    }

    $vm = akh_editor_task_view_model(
        $found['task'],
        $editorUsername,
        $ctx['dashboardAlerts'],
        $ctx['editorReminderCodes'],
        $ctx['seenNew'],
        $found['section']
    );
    ob_start();
    akh_editor_render_detail_panel($vm, $csrf);
    $html = ob_get_clean();

    return is_string($html) ? $html : '';
}

/**
 * Customer activity hint HTML for a task (editor desk compose area).
 */
function akh_editor_desk_customer_activity_html(array $task): string
{
    try {
        require_once __DIR__ . '/whatsapp-customer-activity.php';
        $tid = akh_task_normalize_id((string) ($task['id'] ?? ''));
        if ($tid === '') {
            return '';
        }
        ob_start();
        akh_render_editor_customer_activity_hint(
            akh_wa_customer_activity_editor_status_for_task($task),
            $tid
        );

        return (string) ob_get_clean();
    } catch (\Throwable) {
        return '';
    }
}

/**
 * @return array{ok: bool, task_id?: string, msg_sig?: string, html?: string, error?: string}
 */
function akh_editor_desk_thread_poll(string $editorUsername, string $taskId): array
{
    $taskId = trim($taskId);
    if ($taskId === '') {
        return ['ok' => false, 'error' => 'bad_task'];
    }

    $found = akh_editor_desk_find_task($editorUsername, $taskId);
    if ($found === null) {
        return ['ok' => false, 'error' => 'not_found'];
    }

    $t = $found['task'];
    if (strtolower(trim((string) ($t['assigned_editor'] ?? ''))) !== strtolower(trim($editorUsername))) {
        return ['ok' => false, 'error' => 'not_yours'];
    }

    $canonicalId = (string) ($t['id'] ?? $taskId);

    $activity = [];
    $activityHtml = '';
    try {
        require_once __DIR__ . '/whatsapp-customer-activity.php';
        $activity = akh_wa_customer_activity_editor_status_for_task($t);
        $activityHtml = akh_editor_desk_customer_activity_html($t);
    } catch (\Throwable) {
        $activity = ['enabled' => false, 'state' => 'unknown', 'message' => '', 'detail' => '', 'last_at_iso' => '', 'last_at_label' => ''];
    }

    return [
        'ok' => true,
        'task_id' => $canonicalId,
        'msg_sig' => akh_task_merged_conversation_sig($t),
        'html' => akh_render_task_thread_scroll_html($t, 'editor'),
        'customer_activity' => $activity,
        'customer_activity_html' => $activityHtml,
    ];
}

/**
 * @return array<string, mixed>
 */
function akh_editor_desk_poll_bundle(string $editorUsername): array
{
    $lists = akh_editor_desk_lists_json($editorUsername);

    return [
        'pool' => $lists['pool'],
        'mine' => $lists['mine'],
        'closed' => $lists['closed'],
        'cancelled' => $lists['cancelled'],
        'meetings' => $lists['meetings'],
        'pool_count' => count($lists['pool']),
        'mine_count' => count($lists['mine']),
        'closed_count' => count($lists['closed']),
        'cancelled_count' => count($lists['cancelled']),
    ];
}
