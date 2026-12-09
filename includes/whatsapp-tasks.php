<?php

declare(strict_types=1);

/** @return list<string> */
function akh_wa_task_statuses(): array
{
    return ['new', 'assigned', 'editing', 'review', 'preview_sent', 'reverted', 'delivered', 'closed', 'cancelled'];
}

function akh_wa_task_status_label(string $status): string
{
    $key = strtolower(trim($status));
    $map = [
        'new' => 'New',
        'assigned' => 'Assigned',
        'editing' => 'Editing',
        'review' => 'Review',
        'preview_sent' => 'Preview sent',
        'reverted' => 'Returned for revision',
        'delivered' => 'Delivered',
        'closed' => 'Closed',
        'cancelled' => 'Cancelled',
    ];

    return $map[$key] ?? ucfirst($key);
}

function akh_wa_task_normalize_status(string $status): ?string
{
    $key = strtolower(trim($status));
    if ($key === '') {
        return null;
    }

    return in_array($key, akh_wa_task_statuses(), true) ? $key : null;
}

/**
 * Format timestamps from the WhatsApp task source for display only.
 *
 * The source stores its MySQL-style timestamps in UTC without an offset.
 * Treating those values as IST would display them five and a half hours early.
 */
function akh_wa_task_format_datetime_ist(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }

    try {
        $ist = new DateTimeZone('Asia/Kolkata');
        if (ctype_digit($raw)) {
            $dt = new DateTimeImmutable('@' . $raw);
        } elseif (preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/i', $raw) === 1) {
            $dt = new DateTimeImmutable($raw);
        } else {
            $dt = new DateTimeImmutable($raw, new DateTimeZone('UTC'));
        }

        return $dt->setTimezone($ist)->format('M j, g:i A \\I\\S\\T');
    } catch (Throwable) {
        return $raw;
    }
}

function akh_wa_tasks_mysql_table_exists(): bool
{
    if (!function_exists('akh_db') || !akh_db_is_pdo()) {
        return false;
    }
    try {
        $st = akh_db()->query("SHOW TABLES LIKE 'whatsapp_tasks'");

        return $st !== false && $st->fetch(PDO::FETCH_NUM) !== false;
    } catch (Throwable) {
        return false;
    }
}

function akh_wa_tasks_table_exists(): bool
{
    if (akh_wa_tasks_mysql_table_exists()) {
        return true;
    }

    if (function_exists('akh_dashboard_data_bridge_reads') && akh_dashboard_data_bridge_reads()) {
        return akh_dashboard_data_whatsapp_tasks() !== [] || akh_dashboard_data_tasks_merged_for_board() !== [];
    }

    return false;
}

/** @return array<int, string> editor id => username */
function akh_wa_editors_for_select(): array
{
    if (function_exists('akh_dashboard_data_bridge_reads') && akh_dashboard_data_bridge_reads()) {
        $out = [];
        foreach (akh_dashboard_data_editors() as $ed) {
            if (!is_array($ed)) {
                continue;
            }
            $id = (int) ($ed['id'] ?? 0);
            $username = trim((string) ($ed['username'] ?? ''));
            if ($id > 0 && $username !== '') {
                $out[$id] = $username;
            }
        }

        return $out;
    }

    if (!function_exists('akh_db') || !akh_db_is_pdo()) {
        return [];
    }

    try {
        $st = akh_db()->prepare('SELECT id, username FROM users WHERE role = ? ORDER BY username');
        $st->execute(['editor']);
        $out = [];
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $id = (int) ($row['id'] ?? 0);
            if ($id > 0) {
                $out[$id] = (string) ($row['username'] ?? '');
            }
        }

        return $out;
    } catch (Throwable) {
        return [];
    }
}

/**
 * @param array{status?: string, q?: string, scope?: string} $filters scope: active (default), closed, cancelled, all
 * @return list<array<string, mixed>>
 */
function akh_wa_tasks_list(array $filters = []): array
{
    if (!akh_wa_tasks_mysql_table_exists()) {
        if (function_exists('akh_dashboard_data_bridge_reads') && akh_dashboard_data_bridge_reads()) {
            return akh_dashboard_data_whatsapp_tasks_filtered($filters);
        }

        throw new RuntimeException('Table whatsapp_tasks was not found. Import sql/migrations/004_whatsapp_tasks.sql.');
    }

    $where = ['1=1'];
    $params = [];

    $scope = strtolower(trim((string) ($filters['scope'] ?? 'active')));
    $status = isset($filters['status']) ? akh_wa_task_normalize_status((string) $filters['status']) : null;
    if ($scope === 'closed') {
        $where[] = 'LOWER(status) = ?';
        $params[] = 'closed';
    } elseif ($scope === 'cancelled') {
        $where[] = 'LOWER(status) = ?';
        $params[] = 'cancelled';
    } elseif ($status !== null) {
        $where[] = 'LOWER(status) = ?';
        $params[] = $status;
    } elseif ($scope !== 'all') {
        $where[] = 'LOWER(status) NOT IN (?, ?)';
        $params[] = 'closed';
        $params[] = 'cancelled';
    }

    $q = strtolower(trim((string) ($filters['q'] ?? '')));
    if ($q !== '') {
        $where[] = '(LOWER(task_code) LIKE ? OR LOWER(project_name) LIKE ? OR LOWER(customer_name) LIKE ?)';
        $like = '%' . $q . '%';
        array_push($params, $like, $like, $like);
    }

    $sql = 'SELECT * FROM whatsapp_tasks WHERE ' . implode(' AND ', $where) . ' ORDER BY updated_at DESC, id DESC';
    $st = akh_db()->prepare($sql);
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);

    return is_array($rows) ? $rows : [];
}

/**
 * Dashboard alerts that affect WA board ordering — stale tasks are highlight-only.
 *
 * @param ?array<string, mixed> $alert
 * @return ?array<string, mixed>
 */
function akh_wa_task_dashboard_sort_alert(?array $alert): ?array
{
    if (!is_array($alert)) {
        return null;
    }
    if ((string) ($alert['kind'] ?? '') === 'progress_stale') {
        return null;
    }

    return $alert;
}

/** @param array<string, mixed> $row */
function akh_wa_task_dashboard_sort_boost(array $row, ?array $alert): int
{
    $alert = akh_wa_task_dashboard_sort_alert($alert);
    $kind = is_array($alert) ? (string) ($alert['kind'] ?? '') : '';
    if ($kind === 'whatsapp_message') {
        return 1000;
    }
    if (in_array($kind, ['client_preview_approved', 'client_approved', 'preview_approved'], true)) {
        return 950;
    }
    $status = strtolower(trim((string) ($row['status'] ?? '')));
    if ($kind === 'studio_new' || $status === 'new') {
        return 900;
    }
    if (is_array($alert)) {
        return 100 + (int) ($alert['priority'] ?? akh_dashboard_alert_priority($kind));
    }

    return 0;
}

/**
 * @param array<string, array<string, mixed>> $alerts
 * @return ?array<string, mixed>
 */
function akh_wa_task_dashboard_alert_lookup(array $alerts, string $taskCode): ?array
{
    require_once __DIR__ . '/tasks.php';

    $code = akh_task_normalize_id($taskCode);
    if ($code === '') {
        return null;
    }
    $alert = $alerts[$code] ?? null;
    if (!is_array($alert)) {
        foreach ($alerts as $key => $candidate) {
            if (is_string($key) && akh_task_ids_match($key, $code) && is_array($candidate)) {
                $alert = $candidate;
                break;
            }
        }
    }

    return akh_wa_task_dashboard_sort_alert(is_array($alert) ? $alert : null);
}

/**
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function akh_wa_tasks_sort_with_alerts(array $rows): array
{
    require_once __DIR__ . '/dashboard-alerts.php';
    require_once __DIR__ . '/tasks.php';

    $alerts = akh_dashboard_alerts_grouped();
    usort($rows, static function (array $a, array $b) use ($alerts): int {
        $ca = akh_task_normalize_id((string) ($a['task_code'] ?? ''));
        $cb = akh_task_normalize_id((string) ($b['task_code'] ?? ''));
        $aa = akh_wa_task_dashboard_alert_lookup($alerts, $ca);
        $ab = akh_wa_task_dashboard_alert_lookup($alerts, $cb);
        $sa = akh_wa_task_dashboard_sort_boost($a, $aa);
        $sb = akh_wa_task_dashboard_sort_boost($b, $ab);
        if ($sa !== $sb) {
            return $sb <=> $sa;
        }
        $pa = is_array($aa) ? (int) ($aa['priority'] ?? 0) : 0;
        $pb = is_array($ab) ? (int) ($ab['priority'] ?? 0) : 0;
        if ($pa !== $pb) {
            return $pb <=> $pa;
        }
        $hasA = is_array($aa) ? 1 : 0;
        $hasB = is_array($ab) ? 1 : 0;
        if ($hasA !== $hasB) {
            return $hasB <=> $hasA;
        }
        if ($hasA > 0 && $hasB > 0) {
            $ta = (string) ($aa['created_at'] ?? '');
            $tb = (string) ($ab['created_at'] ?? '');
            $cmp = strcmp($tb, $ta);
            if ($cmp !== 0) {
                return $cmp;
            }
        }
        $createdCmp = strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? ''));
        if ($createdCmp !== 0) {
            return $createdCmp;
        }

        $updCmp = strcmp((string) ($b['updated_at'] ?? ''), (string) ($a['updated_at'] ?? ''));
        if ($updCmp !== 0) {
            return $updCmp;
        }

        return strcmp((string) ($a['task_code'] ?? ''), (string) ($b['task_code'] ?? ''));
    });

    return $rows;
}

/**
 * @param array{status?: string, q?: string} $filters
 * @return list<array<string, mixed>>
 */
function akh_wa_tasks_list_for_dashboard(array $filters = []): array
{
    return akh_wa_tasks_sort_with_alerts(akh_wa_tasks_list($filters));
}

/** @return array<string, int> */
function akh_wa_task_status_counts(): array
{
    $counts = array_fill_keys(akh_wa_task_statuses(), 0);
    if (!akh_wa_tasks_mysql_table_exists()) {
        return $counts;
    }

    try {
        $pdo = akh_db();
        if (!$pdo instanceof PDO) {
            require_once __DIR__ . '/whatsapp-preview-workflow.php';
            $pdo = akh_wa_workflow_pdo();
        }
        if (!$pdo instanceof PDO) {
            return $counts;
        }
        $st = $pdo->query('SELECT LOWER(status) AS status, COUNT(*) AS c FROM whatsapp_tasks GROUP BY LOWER(status)');
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            $key = akh_wa_task_normalize_status((string) ($row['status'] ?? ''));
            if ($key !== null) {
                $counts[$key] = (int) ($row['c'] ?? 0);
            }
        }
    } catch (Throwable) {
        // leave zeros
    }

    return $counts;
}

function akh_wa_tasks_poll_signature(): string
{
    require_once __DIR__ . '/whatsapp-preview-workflow.php';
    akh_wa_preview_workflow_tick();

    if (!akh_wa_tasks_mysql_table_exists()) {
        return 'missing';
    }

    try {
        $pdo = akh_db();
        if (!$pdo instanceof PDO) {
            require_once __DIR__ . '/whatsapp-preview-workflow.php';
            $pdo = akh_wa_workflow_pdo();
        }
        if (!$pdo instanceof PDO) {
            return 'missing';
        }
        $row = $pdo->query('SELECT COUNT(*) AS c, COALESCE(MAX(updated_at), "") AS u FROM whatsapp_tasks')->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return 'empty';
        }

        $previewPending = 0;
        require_once __DIR__ . '/whatsapp-preview-workflow.php';
        $wfPdo = akh_wa_workflow_pdo();
        if ($wfPdo !== null && akh_wa_preview_messages_table_exists()) {
            $pst = $wfPdo->query(
                'SELECT COUNT(*) FROM whatsapp_preview_messages WHERE processed_at IS NULL'
            );
            if ($pst !== false) {
                $previewPending = (int) $pst->fetchColumn();
            }
        }

        return hash(
            'sha256',
            (string) ($row['c'] ?? '0')
            . '|' . (string) ($row['u'] ?? '')
            . '|preview:' . (string) $previewPending
        );
    } catch (Throwable) {
        return 'error';
    }
}

/** @return ?array<string, mixed> */
/** PDO lookup with AS#### / numeric variants (automation + n8n inserts). */
function akh_wa_task_by_code_pdo(string $taskCode): ?array
{
    require_once __DIR__ . '/tasks.php';

    $pdo = null;
    if (function_exists('akh_notify_db_is_available') && akh_notify_db_is_available()) {
        $pdo = akh_notify_db();
    } elseif (function_exists('akh_db_is_pdo') && akh_db_is_pdo()) {
        $main = akh_db();
        if ($main instanceof PDO) {
            $pdo = $main;
        }
    }
    if (!$pdo instanceof PDO) {
        return null;
    }
    try {
        $chk = $pdo->query("SHOW TABLES LIKE 'whatsapp_tasks'");
        if ($chk === false || $chk->fetch(PDO::FETCH_NUM) === false) {
            return null;
        }
    } catch (Throwable) {
        return null;
    }

    $variants = akh_task_id_match_variants($taskCode);
    if ($variants === []) {
        return null;
    }

    $placeholders = implode(', ', array_fill(0, count($variants), '?'));
    try {
        $st = $pdo->prepare('SELECT * FROM whatsapp_tasks WHERE task_code IN (' . $placeholders . ') LIMIT 1');
        $st->execute($variants);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    } catch (Throwable) {
        return null;
    }
}

function akh_wa_task_by_code(string $taskCode): ?array
{
    require_once __DIR__ . '/tasks.php';

    $pdoRow = akh_wa_task_by_code_pdo($taskCode);
    if ($pdoRow !== null) {
        return $pdoRow;
    }

    if (function_exists('akh_dashboard_data_bridge_reads') && akh_dashboard_data_bridge_reads()) {
        $code = akh_task_normalize_id($taskCode);
        if ($code === '') {
            return null;
        }
        foreach (akh_dashboard_data_whatsapp_tasks() as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (akh_task_ids_match((string) ($row['task_code'] ?? ''), $code)) {
                return $row;
            }
        }

        return null;
    }

    if (!akh_wa_tasks_table_exists()) {
        return null;
    }

    $code = akh_task_normalize_id($taskCode);
    if ($code === '') {
        return null;
    }

    $st = akh_db()->prepare('SELECT * FROM whatsapp_tasks WHERE task_code = ? LIMIT 1');
    $st->execute([$code]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (is_array($row)) {
        return $row;
    }

    if ($code !== $taskCode) {
        $st->execute([trim($taskCode)]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    return null;
}

/**
 * @return ?array<string, mixed>
 */
function akh_wa_task_by_id(int $id): ?array
{
    if ($id <= 0 || !akh_wa_tasks_table_exists()) {
        return null;
    }

    $st = akh_db()->prepare('SELECT * FROM whatsapp_tasks WHERE id = ? LIMIT 1');
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : null;
}

/**
 * @param array<string, mixed> $fields
 * @return array{ok: bool, error?: string, task?: array<string, mixed>}
 */
function akh_wa_task_update(int $id, array $fields): array
{
    if ($id <= 0) {
        return ['ok' => false, 'error' => 'Invalid task id.'];
    }

    if (!akh_wa_tasks_table_exists()) {
        return ['ok' => false, 'error' => 'Table whatsapp_tasks was not found.'];
    }

    $existing = akh_wa_task_by_id($id);
    if ($existing === null) {
        return ['ok' => false, 'error' => 'Task not found.'];
    }

    $allowed = [
        'task_code', 'customer_id', 'phone', 'project_name', 'task_type',
        'instructions', 'delivery_type', 'drive_link', 'reference_link',
        'comments', 'status', 'assigned_editor', 'customer_name',
    ];

    $set = [];
    $params = [];

    foreach ($allowed as $col) {
        if (!array_key_exists($col, $fields)) {
            continue;
        }

        if ($col === 'status') {
            $norm = akh_wa_task_normalize_status((string) $fields[$col]);
            if ($norm === null) {
                return ['ok' => false, 'error' => 'Invalid status.'];
            }
            $set[] = 'status = ?';
            $params[] = $norm;
            continue;
        }

        if ($col === 'customer_id' || $col === 'assigned_editor') {
            $raw = trim((string) $fields[$col]);
            if ($raw === '') {
                $set[] = $col . ' = NULL';
            } else {
                if (!ctype_digit($raw)) {
                    return ['ok' => false, 'error' => 'Invalid ' . $col . '.'];
                }
                $set[] = $col . ' = ?';
                $params[] = (int) $raw;
            }
            continue;
        }

        if ($col === 'task_code') {
            require_once __DIR__ . '/tasks.php';
            $code = akh_task_normalize_id(trim((string) $fields[$col]));
            if ($code === '') {
                return ['ok' => false, 'error' => 'Task code is required.'];
            }
            $set[] = 'task_code = ?';
            $params[] = $code;
            continue;
        }

        $val = trim((string) $fields[$col]);
        if ($val === '' && in_array($col, ['phone', 'project_name', 'task_type', 'delivery_type', 'customer_name'], true)) {
            $set[] = $col . ' = NULL';
        } else {
            $set[] = $col . ' = ?';
            $params[] = $val;
        }
    }

    if ($set === []) {
        return ['ok' => false, 'error' => 'No fields to update.'];
    }

    $prevWaStatus = strtolower(trim((string) ($existing['status'] ?? '')));
    $statusWillChange = false;
    if (array_key_exists('status', $fields)) {
        $normNext = akh_wa_task_normalize_status((string) $fields['status']);
        $statusWillChange = $normNext !== null && $normNext !== $prevWaStatus;
    }

    if (isset($fields['task_code'])) {
        $dup = akh_db()->prepare('SELECT id FROM whatsapp_tasks WHERE task_code = ? AND id <> ? LIMIT 1');
        $dup->execute([(string) $fields['task_code'], $id]);
        if ($dup->fetch(PDO::FETCH_ASSOC) !== false) {
            return ['ok' => false, 'error' => 'Task code already in use.'];
        }
    }

    $set[] = 'updated_at = CURRENT_TIMESTAMP';
    $params[] = $id;
    $sql = 'UPDATE whatsapp_tasks SET ' . implode(', ', $set) . ' WHERE id = ?';
    akh_db()->prepare($sql)->execute($params);

    $task = akh_wa_task_by_id($id);
    if ($task === null) {
        return ['ok' => false, 'error' => 'Update failed.'];
    }

    if (array_key_exists('status', $fields)) {
        $nextWaStatus = strtolower(trim((string) ($task['status'] ?? '')));
        if ($prevWaStatus === 'preview_sent' && $nextWaStatus !== 'preview_sent') {
            require_once __DIR__ . '/task-notification-events.php';
            akh_task_notification_clear_preview_approvals_if_status_changed(
                (string) ($task['task_code'] ?? ''),
                'preview_sent',
                $nextWaStatus
            );
        }
        if ($statusWillChange) {
            akh_wa_task_status_log_transition(
                (string) ($task['task_code'] ?? ''),
                $prevWaStatus,
                $nextWaStatus,
                akh_wa_dashboard_operator_label(),
                'Status updated from WhatsApp dashboard.'
            );
            akh_wa_log_dashboard_status_change($task);
            $studioErr = akh_wa_sync_status_to_studio_board((string) ($task['task_code'] ?? ''), $nextWaStatus);
            if ($studioErr !== null) {
                return [
                    'ok' => true,
                    'task' => $task,
                    'sync_warning' => 'Saved on WhatsApp board. Editor board sync: ' . $studioErr,
                ];
            }
        }
    }

    $syncErr = akh_wa_sync_to_studio($task);
    if ($syncErr !== null && akh_wa_task_has_assigned_editor($task)) {
        return ['ok' => false, 'error' => 'Saved in WhatsApp tasks, but editor board sync failed: ' . $syncErr, 'task' => $task];
    }

    return ['ok' => true, 'task' => $task, 'sync_warning' => $syncErr];
}

function akh_wa_task_has_assigned_editor(array $row): bool
{
    return isset($row['assigned_editor']) && $row['assigned_editor'] !== null && (string) $row['assigned_editor'] !== '';
}

/**
 * Log a WhatsApp queue status change into task_status_changes (studio status codes).
 */
/**
 * Log when whatsapp_tasks.status was updated outside akh_wa_task_update / editor sync.
 */
function akh_wa_log_whatsapp_row_status_change(
    string $taskCode,
    string $prevWaStatus,
    string $nextWaStatus,
    string $changedBy = 'WhatsApp sync',
    string $comment = 'WhatsApp queue status aligned with editor board.'
): void {
    akh_wa_task_status_log_transition($taskCode, $prevWaStatus, $nextWaStatus, $changedBy, $comment);
}

function akh_wa_task_status_log_transition(
    string $taskCode,
    string $prevWaStatus,
    string $nextWaStatus,
    string $changedBy = '',
    string $comment = ''
): void {
    require_once __DIR__ . '/tasks.php';
    require_once __DIR__ . '/task-status-log.php';

    $taskCode = akh_task_normalize_id(trim($taskCode));
    $prevWa = akh_wa_task_normalize_status($prevWaStatus) ?? 'new';
    $nextWa = akh_wa_task_normalize_status($nextWaStatus) ?? '';
    if ($taskCode === '' || $nextWa === '' || $prevWa === $nextWa) {
        return;
    }

    $fromStudio = akh_wa_map_status_to_studio($prevWa);
    $toStudio = akh_wa_map_status_to_studio($nextWa);
    if ($fromStudio === $toStudio) {
        return;
    }

    akh_task_status_log_record(
        $taskCode,
        $fromStudio,
        $toStudio,
        'whatsapp',
        $changedBy !== '' ? $changedBy : 'WhatsApp dashboard',
        $comment !== '' ? $comment : 'Status updated on WhatsApp dashboard.'
    );
}

function akh_wa_dashboard_operator_label(): string
{
    $operator = 'WhatsApp dashboard';
    if (function_exists('akh_wa_dashboard_current')) {
        $name = trim((string) (akh_wa_dashboard_current() ?? ''));
        if ($name !== '') {
            $operator = $name;
        }
    }

    return $operator;
}

function akh_wa_task_status_is_terminal(string $status): bool
{
    return in_array(strtolower(trim($status)), ['cancelled', 'closed'], true);
}

function akh_wa_map_status_to_studio(string $waStatus): string
{
    $key = strtolower(trim($waStatus));
    $map = [
        'new' => 'new',
        'assigned' => 'assigned',
        'editing' => 'in_progress',
        'review' => 'review',
        'preview_sent' => 'preview_sent',
        'reverted' => 'reverted',
        'delivered' => 'delivered',
        'closed' => 'closed',
        'cancelled' => 'cancelled',
    ];

    return $map[$key] ?? 'new';
}

/**
 * Mirror WhatsApp task status onto the studio board (app_kv tasks).
 */
function akh_wa_sync_status_to_studio_board(string $taskCode, string $waStatus): ?string
{
    require_once __DIR__ . '/tasks.php';

    $taskCode = akh_task_normalize_id(trim($taskCode));
    if ($taskCode === '') {
        return 'Missing task code.';
    }
    $norm = akh_wa_task_normalize_status($waStatus);
    if ($norm === null) {
        return 'Invalid WhatsApp status.';
    }
    $studioStatus = akh_wa_map_status_to_studio($norm);

    return akh_task_admin_set_status($taskCode, $studioStatus, 'whatsapp');
}

/**
 * @param array<string, mixed> $waRow
 */
function akh_wa_log_dashboard_status_change(array $waRow): void
{
    require_once __DIR__ . '/whatsapp-task-sync.php';

    if (!akh_wa_task_updates_table_exists()) {
        return;
    }
    $taskCode = akh_task_normalize_id((string) ($waRow['task_code'] ?? ''));
    if ($taskCode === '') {
        return;
    }
    $waStatus = akh_wa_task_normalize_status((string) ($waRow['status'] ?? '')) ?? 'new';
    $label = akh_wa_task_status_label($waStatus);
    $operator = akh_wa_dashboard_operator_label();
    try {
        akh_db()->prepare(
            'INSERT INTO task_updates (task_id, status, comment, updated_by) VALUES (?, ?, ?, ?)'
        )->execute([$taskCode, $label, 'Status updated from WhatsApp dashboard.', $operator]);
    } catch (Throwable $e) {
        error_log('akh_wa_log_dashboard_status_change: ' . $e->getMessage());
    }
}

function akh_wa_map_status_from_studio(string $studioStatus): ?string
{
    $key = strtolower(trim($studioStatus));
    $map = [
        'assigned' => 'assigned',
        'in_progress' => 'editing',
        'review' => 'review',
        'preview_sent' => 'preview_sent',
        'delivered' => 'delivered',
        'reverted' => 'reverted',
        'closed' => 'closed',
        'cancelled' => 'cancelled',
    ];
    $wa = $map[$key] ?? null;
    if ($wa === null) {
        return null;
    }

    return in_array($wa, akh_wa_task_statuses(), true) ? $wa : null;
}

function akh_wa_resolve_client_username(array $waRow): string
{
    $cid = isset($waRow['customer_id']) ? (int) $waRow['customer_id'] : 0;
    if ($cid > 0) {
        $st = akh_db()->prepare('SELECT username FROM users WHERE id = ? AND role = ? LIMIT 1');
        $st->execute([$cid, 'customer']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $u = strtolower(trim((string) ($row['username'] ?? '')));
            if ($u !== '') {
                return $u;
            }
        }
    }

    return 'whatsapp';
}

function akh_wa_build_studio_description(array $waRow): string
{
    $instructions = trim((string) ($waRow['instructions'] ?? ''));
    $parts = ['WhatsApp task: ' . (string) ($waRow['task_code'] ?? '')];
    $taskType = trim((string) ($waRow['task_type'] ?? ''));
    if ($taskType !== '') {
        $parts[] = 'Type: ' . $taskType;
    }
    $deliveryType = trim((string) ($waRow['delivery_type'] ?? ''));
    if ($deliveryType !== '') {
        $parts[] = 'Delivery: ' . $deliveryType;
    }
    if ($instructions !== '') {
        $parts[] = '';
        $parts[] = 'Instructions:';
        $parts[] = $instructions;
    }
    $comments = trim((string) ($waRow['comments'] ?? ''));
    if ($comments !== '') {
        $parts[] = '';
        $parts[] = 'Comments:';
        $parts[] = $comments;
    }
    $desc = trim(implode("\n", $parts));

    return $desc !== '' ? $desc : '(WhatsApp task — no notes.)';
}

/** Remove repeated generated task headers from legacy editor-saved instructions. */
function akh_wa_normalize_editor_instructions(
    string $value,
    string $taskCode,
    string $comments = '',
    bool $fromGeneratedSummary = false
): string {
    $value = trim($value);
    $taskCode = trim($taskCode);
    if ($value === '' || $taskCode === '') {
        return $value;
    }

    $header = 'WhatsApp task: ' . preg_quote($taskCode, '/');
    $pattern = '/^' . $header . '(?:\R(?:Type:|Delivery:)[^\r\n]*)*\R*Instructions:\s*/i';
    while (preg_match($pattern, $value) === 1) {
        $next = preg_replace($pattern, '', $value, 1);
        if (!is_string($next) || $next === $value) {
            break;
        }
        $value = trim($next);
    }

    $metadataPattern = '/^WhatsApp task:\s*' . preg_quote($taskCode, '/')
        . '(?:\R(?:Type:|Delivery:)[^\r\n]*)*\R*/i';
    if (preg_match($metadataPattern, $value) === 1 && stripos($value, 'Instructions:') === false) {
        $next = preg_replace($metadataPattern, '', $value, 1);
        if (is_string($next)) {
            $value = trim($next);
        }
    }

    $comments = trim($comments);
    if ($comments !== '') {
        $commentBlock = "\n\nComments:\n" . $comments;
        if (str_ends_with($value, $commentBlock)) {
            $value = trim(substr($value, 0, -strlen($commentBlock)));
        }
    }

    if ($fromGeneratedSummary) {
        $value = preg_replace('/(?:\R{2,})(?:Comments:|Reference link:|Drive link:)\s*.*$/is', '', $value) ?? $value;
        $value = trim($value);
    }

    return $value;
}

/** @return array{0: string, 1: string} */
function akh_wa_resolve_delivery_mode(array $waRow): array
{
    $driveRaw = trim((string) ($waRow['drive_link'] ?? ''));
    $links = akh_wa_split_http_urls($driveRaw);
    if ($links !== []) {
        return ['google_drive', implode(' ', $links)];
    }

    $dtype = strtolower(trim((string) ($waRow['delivery_type'] ?? '')));
    if (str_contains($dtype, 'nas') || str_contains($dtype, 'nextcloud')) {
        return ['nas_storage', ''];
    }
    if (str_contains($dtype, 'courier') || str_contains($dtype, 'hdd')) {
        return ['courier_hdd', ''];
    }

    return ['nas_storage', ''];
}

function akh_wa_normalize_http_url(string $url): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $url)) {
        return $url;
    }
    if (preg_match('#^(www\.|drive\.google\.|[a-z0-9-]+\.)#i', $url)) {
        return 'https://' . ltrim($url, '/');
    }

    return $url;
}

/**
 * Split a field that may contain multiple http(s) URLs separated by whitespace.
 *
 * @return list<string>
 */
function akh_wa_split_http_urls(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return [];
    }

    $parts = preg_split('/\s+/u', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $links = [];
    foreach ($parts as $part) {
        $url = akh_wa_normalize_http_url($part);
        if ($url !== '' && preg_match('#^https?://#i', $url)) {
            $links[] = $url;
        }
    }

    return $links;
}

/**
 * Sanitize WhatsApp row for editor-board task creation (relaxed vs client form).
 *
 * @return array{
 *   title: string,
 *   description: string,
 *   delivery_mode: string,
 *   drive_link: string,
 *   reference_link: string,
 *   client_username: string
 * }
 */
function akh_wa_prepare_studio_task_inputs(array $waRow): array
{
    require_once __DIR__ . '/tasks.php';

    $title = trim((string) ($waRow['project_name'] ?? ''));
    if ($title === '') {
        $title = trim((string) ($waRow['customer_name'] ?? ''));
    }
    if ($title === '') {
        $title = trim((string) ($waRow['task_code'] ?? 'WhatsApp task'));
    }
    if (mb_strlen($title) > 200) {
        $title = mb_substr($title, 0, 197) . '…';
    }

    $description = akh_wa_build_studio_description($waRow);
    $driveRaw = trim((string) ($waRow['drive_link'] ?? ''));
    $refRaw = trim((string) ($waRow['reference_link'] ?? ''));
    $drive = akh_wa_normalize_http_url($driveRaw);
    $ref = akh_wa_normalize_http_url($refRaw);

    if ($ref !== '' && !akh_task_is_valid_reference_link($ref)) {
        $description .= ($description !== '' ? "\n\n" : '') . 'Reference link: ' . $refRaw;
        $ref = '';
    }

    [$deliveryMode, $driveLink] = akh_wa_resolve_delivery_mode($waRow);
    if ($driveRaw !== '' && $deliveryMode !== 'google_drive') {
        $description .= ($description !== '' ? "\n\n" : '') . 'Drive link: ' . $driveRaw;
    }

    $description = trim($description);
    if ($description === '') {
        $description = '(WhatsApp task — no notes.)';
    }
    if (mb_strlen($description) > 7200) {
        $description = mb_substr($description, 0, 7197) . '…';
    }

    return [
        'title' => $title,
        'description' => $description,
        'delivery_mode' => $deliveryMode,
        'drive_link' => $driveLink,
        'reference_link' => $ref,
        'client_username' => akh_wa_resolve_client_username($waRow),
        'task_type' => trim((string) ($waRow['task_type'] ?? '')),
    ];
}

function akh_wa_studio_create_error_message(array $inputs): string
{
    require_once __DIR__ . '/tasks.php';

    if (trim((string) ($inputs['client_username'] ?? '')) === '') {
        return 'Missing client username.';
    }
    if (trim((string) ($inputs['title'] ?? '')) === '') {
        return 'Missing project/title.';
    }
    if (trim((string) ($inputs['description'] ?? '')) === '') {
        return 'Missing task notes.';
    }
    $mode = (string) ($inputs['delivery_mode'] ?? '');
    if (!in_array($mode, akh_task_valid_delivery_modes(), true)) {
        return 'Invalid delivery mode.';
    }
    $drive = trim((string) ($inputs['drive_link'] ?? ''));
    if ($mode === 'google_drive' && ($drive === '' || !preg_match('#^https?://#i', $drive))) {
        return 'Drive link must be a valid http(s) URL.';
    }
    $ref = trim((string) ($inputs['reference_link'] ?? ''));
    if ($ref !== '' && !akh_task_is_valid_reference_link($ref)) {
        return 'Reference link must be a valid http(s) URL.';
    }

    return 'Could not save task to the editor board (database).';
}

/**
 * Create editor-board task using whatsapp_tasks.task_code as the sole task id.
 *
 * @param array{title: string, description: string, delivery_mode: string, drive_link: string, reference_link: string, client_username: string} $inputs
 * @return ?array<string, mixed>
 */
function akh_wa_insert_studio_task_direct(array $inputs, string $taskCode): ?array
{
    require_once __DIR__ . '/tasks.php';

    $now = gmdate('c');
    $couple = trim((string) $inputs['title']);
    $projectDetails = trim((string) $inputs['description']);
    $referenceLink = trim((string) $inputs['reference_link']);
    $deliveryMode = (string) $inputs['delivery_mode'];
    $driveLink = trim((string) $inputs['drive_link']);
    [$builtDescription, $descOk] = akh_task_build_description(
        $couple,
        'studio_admin',
        $projectDetails,
        $referenceLink,
        $deliveryMode,
        $deliveryMode === 'google_drive' ? $driveLink : ''
    );
    if (!$descOk) {
        $builtDescription = "WhatsApp task: {$taskCode}\n\n{$projectDetails}";
        if (mb_strlen($builtDescription) > 8000) {
            $builtDescription = mb_substr($builtDescription, 0, 7997) . '…';
        }
    }

    $taskCode = akh_task_normalize_id($taskCode);
    if ($taskCode === '' || akh_task_by_id($taskCode) !== null) {
        return null;
    }

    $task = [
        'id' => $taskCode,
        'client_username' => strtolower(trim((string) $inputs['client_username'])),
        'title' => akh_task_build_title($couple, 'studio_admin'),
        'description' => $builtDescription,
        'couple_name' => $couple,
        'edit_type' => 'studio_admin',
        'whatsapp_task_type' => trim((string) ($inputs['task_type'] ?? '')),
        'project_details' => $projectDetails,
        'reference_link' => $referenceLink,
        'delivery_mode' => $deliveryMode,
        'drive_link' => $deliveryMode === 'google_drive' ? $driveLink : '',
        'deliverable_output' => '',
        'client_feedback' => '',
        'client_meeting_date' => '',
        'client_meeting_link' => '',
        'created_at' => $now,
        'updated_at' => $now,
        'status' => 'new',
        'assigned_editor' => null,
        'editor_feedback_notify' => false,
        'client_editor_notify' => false,
        'conversation' => [],
    ];

    $list = akh_tasks_load();
    $list[] = $task;
    if (!akh_tasks_save_locked($list)) {
        return null;
    }

    return $task;
}

function akh_wa_editor_username_by_id(int $editorId): ?string
{
    if ($editorId <= 0) {
        return null;
    }

    if (function_exists('akh_dashboard_data_bridge_reads') && akh_dashboard_data_bridge_reads()) {
        $map = akh_dashboard_data_editor_id_map();

        return $map[$editorId] ?? null;
    }

    $st = akh_db()->prepare('SELECT username FROM users WHERE id = ? AND role = ? LIMIT 1');
    $st->execute([$editorId, 'editor']);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) {
        return null;
    }
    $u = strtolower(trim((string) ($row['username'] ?? '')));

    return $u !== '' ? $u : null;
}

/**
 * Mirror studio-board assignment onto whatsapp_tasks without re-running full board sync.
 */
function akh_wa_push_studio_assignment_to_whatsapp(string $taskCode, ?string $editorUsername = null): void
{
    if (!akh_wa_tasks_table_exists()) {
        return;
    }

    require_once __DIR__ . '/tasks.php';

    $taskCode = akh_task_normalize_id(trim($taskCode));
    if ($taskCode === '') {
        return;
    }

    if ($editorUsername === null) {
        $studio = akh_task_by_id($taskCode);
        if ($studio === null) {
            foreach (akh_tasks_load() as $t) {
                if (akh_task_ids_match((string) ($t['id'] ?? ''), $taskCode)) {
                    $studio = $t;
                    break;
                }
            }
        }
        $editorUsername = is_array($studio)
            ? strtolower(trim((string) ($studio['assigned_editor'] ?? '')))
            : '';
    } else {
        $editorUsername = strtolower(trim($editorUsername));
    }

    $waRow = akh_wa_task_by_code($taskCode);
    if ($waRow === null) {
        return;
    }

    $waId = (int) ($waRow['id'] ?? 0);
    if ($waId <= 0) {
        return;
    }

    $editorId = null;
    if ($editorUsername !== '') {
        $st = akh_db()->prepare('SELECT id FROM users WHERE role = ? AND LOWER(TRIM(username)) = ? LIMIT 1');
        $st->execute(['editor', $editorUsername]);
        $id = (int) $st->fetchColumn();
        if ($id > 0) {
            $editorId = $id;
        }
    }

    try {
        $curWaStatus = akh_wa_task_normalize_status((string) ($waRow['status'] ?? 'new')) ?? 'new';
        $curWaEditor = (int) ($waRow['assigned_editor'] ?? 0);
        if ($editorId === null) {
            if ($curWaEditor === 0 && $curWaStatus === 'new') {
                return;
            }
            akh_db()->prepare(
                'UPDATE whatsapp_tasks SET assigned_editor = NULL, status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
            )->execute(['new', $waId]);
        } else {
            if ($curWaEditor === $editorId && $curWaStatus !== 'new') {
                return;
            }
            $nextStatus = $curWaStatus === 'new' ? 'assigned' : $curWaStatus;
            akh_db()->prepare(
                'UPDATE whatsapp_tasks SET assigned_editor = ?, status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
            )->execute([$editorId, $nextStatus, $waId]);
        }
    } catch (Throwable $e) {
        error_log('akh_wa_push_studio_assignment_to_whatsapp: ' . $e->getMessage());
    }
}

function akh_wa_find_studio_task_id(int $waId, string $taskCode): string
{
    require_once __DIR__ . '/tasks.php';

    $code = akh_task_normalize_id($taskCode);
    $existing = $code !== '' ? akh_task_by_id($code) : null;
    if ($existing !== null) {
        return (string) ($existing['id'] ?? $code);
    }

    foreach (akh_tasks_load() as $t) {
        if (!is_array($t)) {
            continue;
        }
        if ($waId > 0 && (int) ($t['whatsapp_task_id'] ?? 0) === $waId) {
            return trim((string) ($t['id'] ?? ''));
        }
        $legacyCode = trim((string) ($t['whatsapp_task_code'] ?? ''));
        if ($legacyCode !== '' && akh_task_ids_match($legacyCode, $code)) {
            return trim((string) ($t['id'] ?? ''));
        }
    }

    return '';
}

function akh_wa_editor_id_by_username(string $username): ?int
{
    $username = strtolower(trim($username));
    if ($username === '' || !function_exists('akh_db')) {
        return null;
    }

    try {
        $st = akh_db()->prepare('SELECT id FROM users WHERE LOWER(username) = ? AND role = ? LIMIT 1');
        $st->execute([$username, 'editor']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $id = (int) ($row['id'] ?? 0);

        return $id > 0 ? $id : null;
    } catch (Throwable) {
        return null;
    }
}

/** @return list<array<string, mixed>> */
function akh_wa_tasks_assigned_to_editor(int $editorId): array
{
    if ($editorId <= 0 || !akh_wa_tasks_table_exists()) {
        return [];
    }

    try {
        $st = akh_db()->prepare('SELECT * FROM whatsapp_tasks WHERE assigned_editor = ? ORDER BY updated_at DESC');
        $st->execute([$editorId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    } catch (Throwable) {
        return [];
    }
}

function akh_wa_row_notify_fingerprint(array $waRow): string
{
    return hash('sha256', implode("\n", [
        (string) ($waRow['updated_at'] ?? ''),
        strtolower(trim((string) ($waRow['comments'] ?? ''))),
        strtolower(trim((string) ($waRow['instructions'] ?? ''))),
        strtolower(trim((string) ($waRow['task_type'] ?? ''))),
        strtolower(trim((string) ($waRow['status'] ?? ''))),
    ]));
}

function akh_wa_row_is_meeting_request(array $waRow): bool
{
    foreach (['task_type', 'comments', 'instructions', 'status'] as $field) {
        $v = strtolower(trim((string) ($waRow[$field] ?? '')));
        if ($v === '') {
            continue;
        }
        if (str_contains($v, 'meeting') || str_contains($v, 'meet request') || str_contains($v, 'google meet')) {
            return true;
        }
    }
    foreach (['comments', 'instructions', 'drive_link', 'reference_link'] as $field) {
        if (str_contains(strtolower((string) ($waRow[$field] ?? '')), 'meet.google.com')) {
            return true;
        }
    }

    return false;
}

/** @return array{meeting_date: string, meeting_link: string, feedback: string} */
function akh_wa_extract_meeting_from_row(array $waRow): array
{
    $blob = trim((string) ($waRow['comments'] ?? ''));
    $instructions = trim((string) ($waRow['instructions'] ?? ''));
    if ($instructions !== '') {
        $blob .= ($blob !== '' ? "\n" : '') . $instructions;
    }

    $meetingDate = '';
    $meetingLink = '';
    if (preg_match('#https://meet\.google\.com/[\w-]+#i', $blob, $m)) {
        $meetingLink = $m[0];
    }
    if (preg_match('#\b(20\d{2}-\d{2}-\d{2})\b#', $blob, $m)) {
        $meetingDate = $m[1];
    }

    return [
        'meeting_date' => $meetingDate,
        'meeting_link' => $meetingLink,
        'feedback' => trim((string) ($waRow['comments'] ?? '')),
    ];
}

function akh_wa_build_editor_notify_detail(array $waRow): string
{
    $meeting = akh_wa_extract_meeting_from_row($waRow);
    $parts = [];
    if (akh_wa_row_is_meeting_request($waRow)) {
        $parts[] = 'WhatsApp meeting request';
    }
    if ($meeting['meeting_date'] !== '') {
        $parts[] = 'Meet: ' . $meeting['meeting_date'];
    }
    if ($meeting['feedback'] !== '') {
        $snippet = mb_strlen($meeting['feedback']) > 100 ? mb_substr($meeting['feedback'], 0, 99) . '…' : $meeting['feedback'];
        $parts[] = $snippet;
    }
    if ($parts === []) {
        $taskType = trim((string) ($waRow['task_type'] ?? ''));
        $parts[] = $taskType !== '' ? 'WhatsApp update: ' . $taskType : 'WhatsApp task updated.';
    }
    $detail = implode(' · ', $parts);
    if (mb_strlen($detail) > 220) {
        $detail = mb_substr($detail, 0, 219) . '…';
    }

    return $detail;
}

function akh_wa_apply_meeting_notify_to_studio(array $waRow, string $studioId, ?string $editorUsername): void
{
    if ($studioId === '' || $editorUsername === null || trim($editorUsername) === '') {
        return;
    }

    require_once __DIR__ . '/tasks.php';

    $fp = akh_wa_row_notify_fingerprint($waRow);
    $list = akh_tasks_load();
    foreach ($list as $i => $t) {
        if ((string) ($t['id'] ?? '') !== $studioId) {
            continue;
        }
        if (strtolower(trim((string) ($t['assigned_editor'] ?? ''))) !== strtolower(trim($editorUsername))) {
            return;
        }

        $prevFp = (string) ($t['whatsapp_sync_hash'] ?? '');
        $prevUpdatedAt = (string) ($t['whatsapp_updated_at'] ?? '');
        $nextUpdatedAt = (string) ($waRow['updated_at'] ?? '');

        if ($prevFp === $fp && $prevUpdatedAt === $nextUpdatedAt) {
            return;
        }

        $list[$i]['whatsapp_sync_hash'] = $fp;
        $list[$i]['whatsapp_updated_at'] = $nextUpdatedAt;

        if ($prevFp === $fp || !akh_wa_row_is_meeting_request($waRow)) {
            akh_tasks_save_locked($list);

            return;
        }

        $meeting = akh_wa_extract_meeting_from_row($waRow);
        if ($meeting['feedback'] !== '') {
            $list[$i]['client_feedback'] = $meeting['feedback'];
        }
        if ($meeting['meeting_date'] !== '') {
            $list[$i]['client_meeting_date'] = $meeting['meeting_date'];
        }
        if ($meeting['meeting_link'] !== '') {
            $list[$i]['client_meeting_link'] = $meeting['meeting_link'];
        }
        $list[$i]['editor_feedback_notify'] = true;
        $list[$i]['editor_notify_detail'] = akh_wa_build_editor_notify_detail($waRow);
        $st = (string) ($t['status'] ?? '');
        if (in_array($st, ['delivered', 'review', 'preview_sent'], true)) {
            $list[$i]['status'] = 'reverted';
        }
        $list[$i]['updated_at'] = gmdate('c');
        if (!akh_tasks_save_locked($list)) {
            return;
        }

        foreach ($list as $row) {
            if ((string) ($row['id'] ?? '') !== $studioId) {
                continue;
            }
            akh_task_write_editor_feedback_notification($row);

            return;
        }

        return;
    }
}

/** Sync WhatsApp rows assigned to this editor into the studio task board (incl. meeting alerts). */
function akh_wa_sync_for_editor(string $editorUsername): void
{
    $editorUsername = strtolower(trim($editorUsername));
    if ($editorUsername === '' || !akh_wa_tasks_table_exists()) {
        return;
    }

    $editorId = akh_wa_editor_id_by_username($editorUsername);
    if ($editorId === null) {
        return;
    }

    foreach (akh_wa_tasks_assigned_to_editor($editorId) as $waRow) {
        akh_wa_sync_to_studio($waRow);
    }
}

/**
 * Editor-board task id for a WhatsApp row (same value as task_code).
 */
function akh_wa_studio_task_id_for_row(array $waRow): string
{
    require_once __DIR__ . '/tasks.php';

    return akh_task_normalize_id((string) ($waRow['task_code'] ?? ''));
}

/**
 * Push WhatsApp task assignment/details to the editor task board (app_kv tasks).
 *
 * @return string|null error message, or null on success / nothing to sync
 */
function akh_wa_sync_to_studio(array $waRow): ?string
{
    require_once __DIR__ . '/tasks.php';

    $waId = (int) ($waRow['id'] ?? 0);
    if ($waId <= 0) {
        return 'Invalid WhatsApp task.';
    }

    $taskCode = akh_task_normalize_id((string) ($waRow['task_code'] ?? ''));
    if ($taskCode === '') {
        return 'WhatsApp task is missing task_code.';
    }

    $studioId = akh_wa_find_studio_task_id($waId, $taskCode);
    if ($studioId === '') {
        $studioId = $taskCode;
    }

    $editorId = isset($waRow['assigned_editor']) ? (int) $waRow['assigned_editor'] : 0;
    $editorUsername = $editorId > 0 ? akh_wa_editor_username_by_id($editorId) : null;
    if ($editorId > 0 && $editorUsername === null) {
        return 'Assigned editor was not found.';
    }

    $waStatus = akh_wa_task_normalize_status((string) ($waRow['status'] ?? 'new')) ?? 'new';
    $studioStatus = akh_wa_map_status_to_studio($waStatus);

    $studioBefore = akh_task_by_id($studioId);
    $studioStBefore = is_array($studioBefore)
        ? strtolower(trim((string) ($studioBefore['status'] ?? '')))
        : '';

    if (akh_wa_task_status_is_terminal($waStatus)) {
        if ($studioStBefore !== $studioStatus) {
            $statusErr = akh_wa_sync_status_to_studio_board($taskCode, $waStatus);
            if ($statusErr !== null) {
                return $statusErr;
            }
        }

        return null;
    }

    if ($studioStBefore !== '' && akh_task_status_is_archive($studioStBefore)) {
        $waTarget = akh_wa_map_status_from_studio($studioStBefore);
        if ($waTarget !== null && $waStatus !== $waTarget && $waId > 0 && akh_wa_tasks_table_exists()) {
            try {
                akh_db()->prepare('UPDATE whatsapp_tasks SET status = ? WHERE id = ?')
                    ->execute([$waTarget, $waId]);
            } catch (Throwable $e) {
                error_log('akh_wa_sync_to_studio: align WA to archived studio status: ' . $e->getMessage());
            }
        }

        return null;
    }

    $inputs = akh_wa_prepare_studio_task_inputs($waRow);
    $title = $inputs['title'];
    $description = $inputs['description'];
    $deliveryMode = $inputs['delivery_mode'];
    $driveLink = $inputs['drive_link'];
    $referenceLink = $inputs['reference_link'];

    $studioBefore = akh_task_by_id($studioId);
    $editorDescriptionOverride = trim((string) ($studioBefore['editor_description_override'] ?? ''));
    if ($editorDescriptionOverride !== '') {
        $description = $editorDescriptionOverride;
    }
    if (akh_task_by_id($studioId) === null) {
        $created = akh_wa_insert_studio_task_direct($inputs, $taskCode);
        if ($created === null) {
            return akh_wa_studio_create_error_message($inputs);
        }
        $studioId = (string) ($created['id'] ?? $taskCode);
        if ($studioId === '') {
            return akh_wa_studio_create_error_message($inputs);
        }
    } else {
        $list = akh_tasks_load();
        $updated = false;
        foreach ($list as $i => $t) {
            if (!akh_task_ids_match((string) ($t['id'] ?? ''), $studioId)) {
                continue;
            }
            $newTitle = mb_strlen($title) > 200 ? mb_substr($title, 0, 197) . '…' : $title;
            $newDescription = mb_strlen($description) > 8000 ? mb_substr($description, 0, 7997) . '…' : $description;
            $newDrive = $deliveryMode === 'google_drive' ? $driveLink : '';
            $newWaType = trim((string) ($waRow['task_type'] ?? ''));
            $changed = (string) ($list[$i]['title'] ?? '') !== $newTitle
                || (string) ($list[$i]['description'] ?? '') !== $newDescription
                || (string) ($list[$i]['reference_link'] ?? '') !== $referenceLink
                || (string) ($list[$i]['delivery_mode'] ?? '') !== $deliveryMode
                || (string) ($list[$i]['drive_link'] ?? '') !== $newDrive
                || (string) ($list[$i]['whatsapp_task_type'] ?? '') !== $newWaType;
            if (!$changed) {
                break;
            }
            $list[$i]['title'] = $newTitle;
            $list[$i]['description'] = $newDescription;
            $list[$i]['reference_link'] = $referenceLink;
            $list[$i]['delivery_mode'] = $deliveryMode;
            $list[$i]['drive_link'] = $newDrive;
            $list[$i]['whatsapp_task_type'] = $newWaType;
            if (!akh_task_status_is_archive((string) ($list[$i]['status'] ?? ''))) {
                $list[$i]['updated_at'] = gmdate('c');
            }
            $updated = true;
            break;
        }
        if ($updated && !akh_tasks_save_locked($list)) {
            return 'Could not update editor-board task.';
        }
    }

    if ($editorUsername !== null) {
        $studioEditorNow = is_array($studioBefore)
            ? strtolower(trim((string) ($studioBefore['assigned_editor'] ?? '')))
            : '';
        if ($studioEditorNow !== strtolower($editorUsername)) {
            $assignErr = akh_task_admin_assign($studioId, $editorUsername, false);
            if ($assignErr !== null) {
                return $assignErr;
            }
        }
        $studioAfterAssign = akh_task_by_id($studioId);
        if (!in_array($studioStatus, ['new', 'assigned'], true)) {
            $statusErr = akh_task_admin_set_status($studioId, $studioStatus, 'whatsapp');
            if ($statusErr !== null) {
                return $statusErr;
            }
        }
    } else {
        $studio = akh_task_by_id($studioId);
        if ($studio === null) {
            foreach (akh_tasks_load() as $t) {
                if (akh_task_ids_match((string) ($t['id'] ?? ''), $studioId)) {
                    $studio = $t;
                    break;
                }
            }
        }
        $studioEditor = is_array($studio)
            ? strtolower(trim((string) ($studio['assigned_editor'] ?? '')))
            : '';
        if ($studioEditor !== '') {
            akh_wa_push_studio_assignment_to_whatsapp($taskCode, $studioEditor);

            return null;
        }

        $assignErr = akh_task_admin_assign($studioId, null, false);
        if ($assignErr !== null) {
            return $assignErr;
        }
        if ($waStatus === 'new') {
            $studio = akh_task_by_id($studioId);
            if (is_array($studio) && (string) ($studio['status'] ?? '') !== 'new') {
                $statusErr = akh_task_admin_set_status($studioId, 'new', 'whatsapp');
                if ($statusErr !== null) {
                    return $statusErr;
                }
            }
        }
    }

    $studio = akh_task_by_id($studioId);
    if ($studio === null) {
        foreach (akh_tasks_load() as $t) {
            if (akh_task_ids_match((string) ($t['id'] ?? ''), $studioId)) {
                $studio = $t;
                break;
            }
        }
    }
    $expectedStudioStatus = ($editorUsername !== null && $studioStatus === 'new')
        ? 'assigned'
        : $studioStatus;
    if (is_array($studio) && strtolower(trim((string) ($studio['status'] ?? ''))) !== $expectedStudioStatus) {
        $studioPrev = strtolower(trim((string) ($studio['status'] ?? 'new')));
        require_once __DIR__ . '/task-status-log.php';
        akh_task_status_log_record(
            $taskCode,
            $studioPrev,
            $expectedStudioStatus,
            'whatsapp',
            'WhatsApp sync',
            'Editor board synced from WhatsApp queue.'
        );
        $targetWaStatus = ($editorUsername !== null && $waStatus === 'new') ? 'assigned' : $waStatus;
        $statusErr = akh_wa_sync_status_to_studio_board($taskCode, $targetWaStatus);
        if ($statusErr !== null) {
            return $statusErr;
        }
    }

    akh_wa_apply_meeting_notify_to_studio($waRow, $studioId, $editorUsername);

    return null;
}

/**
 * Mirror unassigned WhatsApp queue rows onto the editor pool (app_kv tasks).
 */
function akh_wa_sync_whatsapp_pool_to_studio_board(): int
{
    if (function_exists('akh_dashboard_data_bridge_reads') && akh_dashboard_data_bridge_reads()) {
        return 0;
    }

    if (!akh_wa_tasks_table_exists() || !function_exists('akh_db')) {
        return 0;
    }

    try {
        $st = akh_db()->query(
            "SELECT * FROM whatsapp_tasks
             WHERE assigned_editor IS NULL
               AND TRIM(task_code) <> ''
               AND LOWER(TRIM(status)) IN ('new', '')
             ORDER BY id ASC"
        );
        if ($st === false) {
            return 0;
        }
        $synced = 0;
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($row)) {
                continue;
            }
            $code = akh_task_normalize_id((string) ($row['task_code'] ?? ''));
            if ($code !== '') {
                $studio = akh_task_by_id($code);
                if (
                    is_array($studio)
                    && ($studio['assigned_editor'] ?? null) !== null
                    && trim((string) $studio['assigned_editor']) !== ''
                ) {
                    akh_wa_push_studio_assignment_to_whatsapp($code);
                    continue;
                }
            }
            if (akh_wa_sync_to_studio($row) === null) {
                ++$synced;
            }
        }

        return $synced;
    } catch (Throwable $e) {
        error_log('akh_wa_sync_whatsapp_pool_to_studio_board: ' . $e->getMessage());

        return 0;
    }
}

/** @param array<string, mixed> $row */
function akh_wa_task_can_chat(array $row): bool
{
    require_once __DIR__ . '/tasks.php';
    require_once __DIR__ . '/whatsapp-messages.php';

    $code = akh_task_normalize_id((string) ($row['task_code'] ?? ''));
    if ($code === '') {
        return false;
    }
    if (trim((string) ($row['phone'] ?? '')) !== '') {
        return true;
    }
    if (!akh_wa_messages_table_exists()) {
        return false;
    }
    if (akh_wa_message_unread_count_for_task($code) > 0) {
        return true;
    }

    return akh_wa_messages_list_for_task($code, 1) !== [];
}

/** @return array<string, mixed> */
function akh_wa_task_row_for_json(array $row, array $editors): array
{
    require_once __DIR__ . '/tasks.php';
    require_once __DIR__ . '/whatsapp-task-sync.php';

    $editorId = isset($row['assigned_editor']) && $row['assigned_editor'] !== null && $row['assigned_editor'] !== ''
        ? (int) $row['assigned_editor']
        : null;
    $editorName = ($editorId !== null && isset($editors[$editorId])) ? $editors[$editorId] : '';

    $status = (string) ($row['status'] ?? 'new');
    $taskCode = akh_task_normalize_id((string) ($row['task_code'] ?? ''));
    $messageCount = 0;
    $unreadMessages = 0;
    if ($taskCode !== '' && akh_wa_messages_table_exists()) {
        $messageCount = count(akh_wa_messages_list_for_task($taskCode, 300));
        $unreadMessages = akh_wa_message_unread_count_for_task($taskCode);
    }

    $progressMeta = akh_task_progress_update_meta($row);
    $recentUpdates = akh_task_status_updates_for_display($taskCode, 2);
    $lastProgressAt = (string) ($progressMeta['last_at'] ?? '');

    $updatedRaw = (string) ($row['updated_at'] ?? '');
    if (strtolower($status) === 'cancelled' && $taskCode !== '') {
        require_once __DIR__ . '/task-status-log.php';
        $cancelMap = akh_task_status_log_first_cancelled_at_map();
        $cancelHit = $cancelMap[$taskCode] ?? null;
        if ($cancelHit === null) {
            foreach ($cancelMap as $key => $dt) {
                if (akh_task_ids_match((string) $key, $taskCode)) {
                    $cancelHit = $dt;
                    break;
                }
            }
        }
        if ($cancelHit instanceof DateTimeImmutable) {
            $updatedRaw = $cancelHit->format('Y-m-d H:i:s');
        }
    }

    return [
        'id' => (int) ($row['id'] ?? 0),
        'task_code' => (string) ($row['task_code'] ?? ''),
        'customer_id' => $row['customer_id'] !== null ? (int) $row['customer_id'] : null,
        'project_name' => (string) ($row['project_name'] ?? ''),
        'task_type' => (string) ($row['task_type'] ?? ''),
        'instructions' => (string) ($row['instructions'] ?? ''),
        'delivery_type' => (string) ($row['delivery_type'] ?? ''),
        'drive_link' => (string) ($row['drive_link'] ?? ''),
        'reference_link' => (string) ($row['reference_link'] ?? ''),
        'comments' => (string) ($row['comments'] ?? ''),
        'status' => $status,
        'status_label' => akh_wa_task_status_label($status),
        'assigned_editor' => $editorId,
        'assigned_editor_name' => $editorName,
        'customer_name' => (string) ($row['customer_name'] ?? ''),
        'phone' => (string) ($row['phone'] ?? ''),
        'message_count' => $messageCount,
        'unread_messages' => $unreadMessages,
        'can_chat' => akh_wa_task_can_chat($row),
        'created_at' => (string) ($row['created_at'] ?? ''),
        'created_at_label' => akh_wa_task_format_datetime_ist((string) ($row['created_at'] ?? '')),
        'updated_at' => $updatedRaw,
        'updated_at_label' => akh_wa_task_format_datetime_ist($updatedRaw),
        'recent_updates' => $recentUpdates,
        'progress_stale' => (bool) ($progressMeta['stale'] ?? false),
        'progress_stale_label' => (string) ($progressMeta['label'] ?? ''),
        'last_progress_at' => $lastProgressAt,
        'last_progress_label' => $lastProgressAt !== '' ? akh_format_relative_time_site($lastProgressAt) : '',
    ];
}

/**
 * Normalize a phone number to digits, plus extract the 10-digit Indian core when applicable.
 *
 * @return array{digits: string, core10: string}
 */
function akh_wa_normalize_phone_parts(string $phone): array
{
    $digits = preg_replace('/\D+/', '', trim($phone)) ?? '';
    $core10 = '';
    if (strlen($digits) === 10) {
        $core10 = $digits;
    } elseif (strlen($digits) === 12 && str_starts_with($digits, '91')) {
        $core10 = substr($digits, 2);
    } elseif (strlen($digits) === 11 && str_starts_with($digits, '0')) {
        $core10 = substr($digits, 1);
    } elseif (strlen($digits) > 10) {
        $core10 = substr($digits, -10);
    }

    return [
        'digits' => $digits,
        'core10' => $core10,
    ];
}

/**
 * Build candidate phone strings for matching whatsapp_tasks.phone.
 *
 * @return list<string>
 */
function akh_wa_phone_match_variants(string $phone): array
{
    $raw = trim($phone);
    $parts = akh_wa_normalize_phone_parts($raw);
    $digits = $parts['digits'];
    $core10 = $parts['core10'];

    $out = [];
    $add = static function (string $v) use (&$out): void {
        $v = trim($v);
        if ($v !== '' && !in_array($v, $out, true)) {
            $out[] = $v;
        }
    };

    $add($raw);
    $add($digits);
    if ($digits !== '') {
        $add('+' . $digits);
    }
    if ($core10 !== '') {
        $add($core10);
        $add('0' . $core10);
        $add('91' . $core10);
        $add('+91' . $core10);
    }

    return $out;
}

/**
 * Look up a registered WhatsApp client by phone number from whatsapp_tasks (or whatsapp_contacts).
 *
 * @return array{phone: string, customer_name: string, customer_id: ?int, task_count: int}|null
 */
function akh_wa_find_registered_client_by_phone(string $phone): ?array
{
    $variants = akh_wa_phone_match_variants($phone);
    $parts = akh_wa_normalize_phone_parts($phone);
    if ($variants === [] || strlen($parts['digits']) < 7) {
        return null;
    }

    if (function_exists('akh_dashboard_data_bridge_reads') && akh_dashboard_data_bridge_reads()) {
        $matched = [];
        foreach (akh_dashboard_data_whatsapp_tasks() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowParts = akh_wa_normalize_phone_parts((string) ($row['phone'] ?? ''));
            if (
                ($parts['core10'] !== '' && $rowParts['core10'] === $parts['core10'])
                || ($parts['digits'] !== '' && $rowParts['digits'] === $parts['digits'])
            ) {
                $matched[] = $row;
            }
        }
        if ($matched === []) {
            return null;
        }
        $first = $matched[0];

        return [
            'phone' => trim((string) ($first['phone'] ?? $phone)),
            'customer_name' => trim((string) ($first['customer_name'] ?? '')),
            'customer_id' => isset($first['customer_id']) && $first['customer_id'] !== null ? (int) $first['customer_id'] : null,
            'task_count' => count($matched),
        ];
    }

    if (!akh_wa_tasks_mysql_table_exists() || !akh_db_is_pdo()) {
        return null;
    }

    $placeholders = implode(', ', array_fill(0, count($variants), '?'));
    $where = "TRIM(COALESCE(phone, '')) IN ({$placeholders})";
    $params = $variants;

    if ($parts['core10'] !== '') {
        $where = "({$where} OR RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), 10) = ?)";
        $params[] = $parts['core10'];
    }

    try {
        $sql = "SELECT phone, customer_name, customer_id, COUNT(*) AS task_count
                FROM whatsapp_tasks
                WHERE {$where}
                GROUP BY phone, customer_name, customer_id
                ORDER BY MAX(updated_at) DESC, MAX(id) DESC
                LIMIT 1";
        $st = akh_db()->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return [
                'phone' => trim((string) ($row['phone'] ?? $phone)),
                'customer_name' => trim((string) ($row['customer_name'] ?? '')),
                'customer_id' => isset($row['customer_id']) && $row['customer_id'] !== null ? (int) $row['customer_id'] : null,
                'task_count' => (int) ($row['task_count'] ?? 1),
            ];
        }
    } catch (Throwable $e) {
        error_log('akh_wa_find_registered_client_by_phone: ' . $e->getMessage());
    }

    return null;
}

/**
 * Fetch all whatsapp_tasks rows for a client by their registered phone number (and optional customer_id).
 *
 * @return list<array<string, mixed>>
 */
function akh_wa_tasks_for_client_phone(string $phone, ?int $customerId = null): array
{
    $variants = akh_wa_phone_match_variants($phone);
    $parts = akh_wa_normalize_phone_parts($phone);

    if (function_exists('akh_dashboard_data_bridge_reads') && akh_dashboard_data_bridge_reads()) {
        $out = [];
        foreach (akh_dashboard_data_whatsapp_tasks() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowParts = akh_wa_normalize_phone_parts((string) ($row['phone'] ?? ''));
            $phoneMatch = ($parts['core10'] !== '' && $rowParts['core10'] === $parts['core10'])
                || ($parts['digits'] !== '' && $rowParts['digits'] === $parts['digits']);
            $cidMatch = $customerId !== null && $customerId > 0 && (int) ($row['customer_id'] ?? 0) === $customerId;
            if ($phoneMatch || $cidMatch) {
                $out[] = $row;
            }
        }
        usort($out, static function (array $a, array $b): int {
            $cmp = strcmp((string) ($b['updated_at'] ?? ''), (string) ($a['updated_at'] ?? ''));

            return $cmp !== 0 ? $cmp : ((int) ($b['id'] ?? 0)) <=> ((int) ($a['id'] ?? 0));
        });

        return $out;
    }

    if (!akh_wa_tasks_mysql_table_exists() || !akh_db_is_pdo()) {
        return [];
    }

    $clauses = [];
    $params = [];

    if ($variants !== []) {
        $placeholders = implode(', ', array_fill(0, count($variants), '?'));
        $phoneClause = "TRIM(COALESCE(phone, '')) IN ({$placeholders})";
        foreach ($variants as $v) {
            $params[] = $v;
        }
        if ($parts['core10'] !== '') {
            $phoneClause = "({$phoneClause} OR RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), 10) = ?)";
            $params[] = $parts['core10'];
        }
        $clauses[] = $phoneClause;
    }

    if ($customerId !== null && $customerId > 0) {
        $clauses[] = 'customer_id = ?';
        $params[] = $customerId;
    }

    if ($clauses === []) {
        return [];
    }

    try {
        $sql = 'SELECT * FROM whatsapp_tasks WHERE (' . implode(' OR ', $clauses) . ') ORDER BY updated_at DESC, id DESC';
        $st = akh_db()->prepare($sql);
        $st->execute($params);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    } catch (Throwable $e) {
        error_log('akh_wa_tasks_for_client_phone: ' . $e->getMessage());

        return [];
    }
}

/**
 * Fetch all whatsapp_tasks rows linked to a users.id (customer_id).
 *
 * @return list<array<string, mixed>>
 */
function akh_wa_tasks_for_customer_id(int $customerId): array
{
    if ($customerId <= 0) {
        return [];
    }

    if (function_exists('akh_dashboard_data_bridge_reads') && akh_dashboard_data_bridge_reads()) {
        $out = [];
        foreach (akh_dashboard_data_whatsapp_tasks() as $row) {
            if (is_array($row) && (int) ($row['customer_id'] ?? 0) === $customerId) {
                $out[] = $row;
            }
        }

        return $out;
    }

    if (!akh_wa_tasks_mysql_table_exists() || !akh_db_is_pdo()) {
        return [];
    }

    try {
        $st = akh_db()->prepare('SELECT * FROM whatsapp_tasks WHERE customer_id = ? ORDER BY updated_at DESC, id DESC');
        $st->execute([$customerId]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);

        return is_array($rows) ? $rows : [];
    } catch (Throwable $e) {
        error_log('akh_wa_tasks_for_customer_id: ' . $e->getMessage());

        return [];
    }
}

/**
 * Verify a client's registered WhatsApp phone number against any task_code belonging to them.
 *
 * @return array{phone: string, customer_name: string, customer_id: ?int, task_code: string}|null
 */
function akh_wa_verify_client_phone_and_task_code(string $phone, string $taskCode): ?array
{
    require_once __DIR__ . '/tasks.php';

    $variants = akh_wa_phone_match_variants($phone);
    $parts = akh_wa_normalize_phone_parts($phone);
    $taskVariants = array_values(array_unique(array_filter(array_map(
        static fn (string $v): string => strtoupper(trim($v)),
        akh_task_id_match_variants($taskCode)
    ), static fn (string $v): bool => $v !== '')));

    if ($variants === [] || strlen($parts['digits']) < 7 || $taskVariants === []) {
        return null;
    }

    if (function_exists('akh_dashboard_data_bridge_reads') && akh_dashboard_data_bridge_reads()) {
        foreach (akh_dashboard_data_whatsapp_tasks() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowParts = akh_wa_normalize_phone_parts((string) ($row['phone'] ?? ''));
            $phoneMatch = ($parts['core10'] !== '' && $rowParts['core10'] === $parts['core10'])
                || ($parts['digits'] !== '' && $rowParts['digits'] === $parts['digits']);
            if ($phoneMatch && akh_task_ids_match((string) ($row['task_code'] ?? ''), $taskCode)) {
                return [
                    'phone' => trim((string) ($row['phone'] ?? $phone)),
                    'customer_name' => trim((string) ($row['customer_name'] ?? '')),
                    'customer_id' => isset($row['customer_id']) && $row['customer_id'] !== null ? (int) $row['customer_id'] : null,
                    'task_code' => trim((string) ($row['task_code'] ?? $taskCode)),
                ];
            }
        }

        return null;
    }

    if (!akh_wa_tasks_mysql_table_exists() || !akh_db_is_pdo()) {
        return null;
    }

    $phonePlaceholders = implode(', ', array_fill(0, count($variants), '?'));
    $phoneWhere = "TRIM(COALESCE(phone, '')) IN ({$phonePlaceholders})";
    $params = $variants;

    if ($parts['core10'] !== '') {
        $phoneWhere = "({$phoneWhere} OR RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(phone, ''), '+', ''), ' ', ''), '-', ''), '(', ''), ')', ''), 10) = ?)";
        $params[] = $parts['core10'];
    }

    $taskPlaceholders = implode(', ', array_fill(0, count($taskVariants), '?'));
    $taskWhere = "UPPER(TRIM(COALESCE(task_code, ''))) IN ({$taskPlaceholders})";
    foreach ($taskVariants as $tv) {
        $params[] = $tv;
    }

    try {
        $sql = "SELECT phone, customer_name, customer_id, task_code
                FROM whatsapp_tasks
                WHERE {$phoneWhere} AND {$taskWhere}
                ORDER BY updated_at DESC, id DESC
                LIMIT 1";
        $st = akh_db()->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return [
                'phone' => trim((string) ($row['phone'] ?? $phone)),
                'customer_name' => trim((string) ($row['customer_name'] ?? '')),
                'customer_id' => isset($row['customer_id']) && $row['customer_id'] !== null ? (int) $row['customer_id'] : null,
                'task_code' => trim((string) ($row['task_code'] ?? $taskCode)),
            ];
        }
    } catch (Throwable $e) {
        error_log('akh_wa_verify_client_phone_and_task_code: ' . $e->getMessage());
    }

    return null;
}

function akh_wa_links_pdo(): ?PDO
{
    if (function_exists('akh_notify_db_is_available') && akh_notify_db_is_available()) {
        $pdo = akh_notify_db();
        if ($pdo instanceof PDO) {
            return $pdo;
        }
    }
    if (function_exists('akh_db_is_pdo') && akh_db_is_pdo()) {
        $main = akh_db();
        if ($main instanceof PDO) {
            return $main;
        }
    }

    return null;
}

function akh_wa_extract_url_from_payload(?string $payload): string
{
    $raw = trim((string) $payload);
    if ($raw === '') {
        return '';
    }

    if (preg_match('#^https?://\S+$#i', $raw) === 1) {
        return rtrim($raw, '.,);');
    }

    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $queue = [$decoded];
        while ($queue !== []) {
            $cur = array_shift($queue);
            if (!is_array($cur)) {
                continue;
            }
            foreach (['preview_link', 'preview_url', 'final_link', 'final_url', 'link', 'url', 'drive_link', 'file_url', 'video_url', 'media_url'] as $k) {
                if (isset($cur[$k]) && is_string($cur[$k])) {
                    $candidate = trim(str_replace('\\/', '/', $cur[$k]));
                    if (preg_match('#^https?://#i', $candidate) === 1) {
                        return rtrim($candidate, '.,);');
                    }
                }
            }
            foreach (['drive_file_id', 'file_id'] as $k) {
                if (isset($cur[$k]) && is_string($cur[$k]) && trim($cur[$k]) !== '') {
                    return 'https://drive.google.com/file/d/' . rawurlencode(trim($cur[$k])) . '/view';
                }
            }
            if (isset($cur['folder_id']) && is_string($cur['folder_id']) && trim($cur['folder_id']) !== '') {
                return 'https://drive.google.com/drive/folders/' . rawurlencode(trim($cur['folder_id']));
            }
            foreach ($cur as $v) {
                if (is_array($v)) {
                    $queue[] = $v;
                } elseif (is_string($v)) {
                    $vNorm = str_replace('\\/', '/', $v);
                    if (preg_match('#https?://[^\s"\'<>]+#i', $vNorm, $m) === 1) {
                        return rtrim($m[0], '.,);');
                    }
                }
            }
        }
    }

    $unescaped = str_replace('\\/', '/', $raw);
    if (preg_match('#https?://[^\s"\'<>\\\\]+#i', $unescaped, $m) === 1) {
        return rtrim($m[0], '.,);');
    }

    return '';
}

/**
 * Fetch preview links from whatsapp_preview_messages keyed by canonical task_code.
 *
 * @param list<string> $taskCodes
 * @param array<string, string> $extraKeysToCanonical e.g. numeric whatsapp_tasks.id => canonical task_code
 * @return array<string, list<array{url: string, label: string, created_at: string}>>
 */
function akh_wa_preview_links_for_task_codes(array $taskCodes, array $extraKeysToCanonical = []): array
{
    require_once __DIR__ . '/tasks.php';

    $pdo = akh_wa_links_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }

    try {
        $chk = $pdo->query("SHOW TABLES LIKE 'whatsapp_preview_messages'");
        if ($chk === false || $chk->fetch(PDO::FETCH_NUM) === false) {
            return [];
        }
    } catch (Throwable) {
        return [];
    }

    $variantToCanonical = [];
    foreach ($taskCodes as $rawCode) {
        $canonical = akh_task_normalize_id((string) $rawCode);
        if ($canonical === '') {
            continue;
        }
        foreach (akh_task_id_match_variants((string) $rawCode) as $variant) {
            $key = strtoupper(trim($variant));
            if ($key !== '') {
                $variantToCanonical[$key] = $canonical;
            }
        }
    }
    foreach ($extraKeysToCanonical as $k => $canonical) {
        $key = strtoupper(trim((string) $k));
        $normCanon = akh_task_normalize_id((string) $canonical);
        if ($key !== '' && $normCanon !== '') {
            $variantToCanonical[$key] = $normCanon;
        }
    }

    if ($variantToCanonical === []) {
        return [];
    }

    $hasTaskId = false;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM whatsapp_preview_messages LIKE 'task_id'");
        $hasTaskId = $col !== false && $col->fetch(PDO::FETCH_NUM) !== false;
    } catch (Throwable) {
        $hasTaskId = false;
    }

    $variants = array_keys($variantToCanonical);
    $placeholders = implode(', ', array_fill(0, count($variants), '?'));
    $params = $variants;
    $where = "UPPER(TRIM(COALESCE(task_code, ''))) IN ({$placeholders})";
    if ($hasTaskId) {
        $where = "({$where} OR UPPER(TRIM(COALESCE(task_id, ''))) IN ({$placeholders}))";
        foreach ($variants as $v) {
            $params[] = $v;
        }
    }

    $out = [];
    $seenUrls = [];
    try {
        $sql = "SELECT * FROM whatsapp_preview_messages WHERE {$where} ORDER BY id DESC";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($row)) {
                continue;
            }
            $canonical = '';
            foreach (['task_code', 'task_id'] as $colName) {
                $v = strtoupper(trim((string) ($row[$colName] ?? '')));
                if ($v !== '' && isset($variantToCanonical[$v])) {
                    $canonical = $variantToCanonical[$v];
                    break;
                }
            }
            if ($canonical === '') {
                continue;
            }

            $url = '';
            foreach (['preview_link', 'preview_url', 'link', 'url', 'drive_link', 'file_url', 'video_url', 'media_url', 'payload', 'message', 'body', 'text'] as $colName) {
                if (!isset($row[$colName]) || !is_string($row[$colName])) {
                    continue;
                }
                $url = akh_wa_extract_url_from_payload($row[$colName]);
                if ($url !== '') {
                    break;
                }
            }
            if ($url === '') {
                foreach (['drive_file_id', 'file_id'] as $colName) {
                    $fid = trim((string) ($row[$colName] ?? ''));
                    if ($fid !== '') {
                        $url = 'https://drive.google.com/file/d/' . rawurlencode($fid) . '/view';
                        break;
                    }
                }
            }
            if ($url === '' && trim((string) ($row['folder_id'] ?? '')) !== '') {
                $url = 'https://drive.google.com/drive/folders/' . rawurlencode(trim((string) $row['folder_id']));
            }
            if ($url === '') {
                continue;
            }
            if (isset($seenUrls[$canonical][$url])) {
                continue;
            }
            $seenUrls[$canonical][$url] = true;
            $out[$canonical][] = [
                'url' => $url,
                'label' => 'Preview link',
                'created_at' => (string) ($row['created_at'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        error_log('akh_wa_preview_links_for_task_codes: ' . $e->getMessage());
    }

    return $out;
}

/**
 * Fetch final deliverable links from whatsapp_final_links keyed by canonical task_code.
 *
 * @param list<string> $taskCodes
 * @return array<string, list<array{url: string, label: string, created_at: string}>>
 */
function akh_wa_final_links_for_task_codes(array $taskCodes): array
{
    require_once __DIR__ . '/tasks.php';

    $pdo = akh_wa_links_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }

    try {
        $chk = $pdo->query("SHOW TABLES LIKE 'whatsapp_final_links'");
        if ($chk === false || $chk->fetch(PDO::FETCH_NUM) === false) {
            return [];
        }
    } catch (Throwable) {
        return [];
    }

    $variantToCanonical = [];
    foreach ($taskCodes as $rawCode) {
        $canonical = akh_task_normalize_id((string) $rawCode);
        if ($canonical === '') {
            continue;
        }
        foreach (akh_task_id_match_variants((string) $rawCode) as $variant) {
            $key = strtoupper(trim($variant));
            if ($key !== '') {
                $variantToCanonical[$key] = $canonical;
            }
        }
    }

    if ($variantToCanonical === []) {
        return [];
    }

    $variants = array_keys($variantToCanonical);
    $placeholders = implode(', ', array_fill(0, count($variants), '?'));
    $out = [];
    $seenUrls = [];

    try {
        $sql = "SELECT id, task_code, file_name, final_link, drive_file_id, folder_id, created_at
                FROM whatsapp_final_links
                WHERE UPPER(TRIM(COALESCE(task_code, ''))) IN ({$placeholders})
                ORDER BY id DESC";
        $st = $pdo->prepare($sql);
        $st->execute($variants);
        while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
            if (!is_array($row)) {
                continue;
            }
            $v = strtoupper(trim((string) ($row['task_code'] ?? '')));
            $canonical = $variantToCanonical[$v] ?? '';
            if ($canonical === '') {
                continue;
            }
            $url = trim((string) ($row['final_link'] ?? ''));
            if ($url === '' || preg_match('#^https?://#i', $url) !== 1) {
                $driveFileId = trim((string) ($row['drive_file_id'] ?? ''));
                $folderId = trim((string) ($row['folder_id'] ?? ''));
                if ($driveFileId !== '') {
                    $url = 'https://drive.google.com/file/d/' . rawurlencode($driveFileId) . '/view';
                } elseif ($folderId !== '') {
                    $url = 'https://drive.google.com/drive/folders/' . rawurlencode($folderId);
                } else {
                    $url = akh_wa_extract_url_from_payload($url);
                }
            }
            if ($url === '') {
                continue;
            }
            if (isset($seenUrls[$canonical][$url])) {
                continue;
            }
            $seenUrls[$canonical][$url] = true;
            $label = trim((string) ($row['file_name'] ?? ''));
            $out[$canonical][] = [
                'url' => $url,
                'label' => $label !== '' ? $label : 'Final deliverable',
                'created_at' => (string) ($row['created_at'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        error_log('akh_wa_final_links_for_task_codes: ' . $e->getMessage());
    }

    return $out;
}

/**
 * Attach preview_links (from whatsapp_preview_messages) and final_links (from whatsapp_final_links)
 * onto whatsapp_tasks rows for client display.
 *
 * @param list<array<string, mixed>> $rows
 * @return list<array<string, mixed>>
 */
function akh_wa_attach_task_links(array $rows): array
{
    require_once __DIR__ . '/tasks.php';

    if ($rows === []) {
        return [];
    }

    $codes = [];
    $extraKeys = [];
    foreach ($rows as $row) {
        $c = trim((string) ($row['task_code'] ?? ''));
        if ($c !== '') {
            $codes[] = $c;
            $pk = (int) ($row['id'] ?? 0);
            if ($pk > 0) {
                $extraKeys[(string) $pk] = $c;
            }
        }
    }

    $previewsByCode = akh_wa_preview_links_for_task_codes($codes, $extraKeys);
    $finalsByCode = akh_wa_final_links_for_task_codes($codes);

    foreach ($rows as $i => $row) {
        $canonical = akh_task_normalize_id((string) ($row['task_code'] ?? ''));
        $previewList = $canonical !== '' ? ($previewsByCode[$canonical] ?? []) : [];
        $finalList = $canonical !== '' ? ($finalsByCode[$canonical] ?? []) : [];

        $inlinePreview = trim((string) ($row['preview_link'] ?? ''));
        if ($inlinePreview !== '' && preg_match('#^https?://#i', $inlinePreview) === 1) {
            $exists = false;
            foreach ($previewList as $item) {
                if ($item['url'] === $inlinePreview) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                array_unshift($previewList, [
                    'url' => $inlinePreview,
                    'label' => 'Preview link',
                    'created_at' => (string) ($row['updated_at'] ?? ''),
                ]);
            }
        }

        $inlineFinal = trim((string) ($row['final_link'] ?? ''));
        if ($inlineFinal !== '' && preg_match('#^https?://#i', $inlineFinal) === 1) {
            $exists = false;
            foreach ($finalList as $item) {
                if ($item['url'] === $inlineFinal) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) {
                array_unshift($finalList, [
                    'url' => $inlineFinal,
                    'label' => 'Final deliverable',
                    'created_at' => (string) ($row['updated_at'] ?? ''),
                ]);
            }
        }

        $rows[$i]['preview_links'] = $previewList;
        $rows[$i]['preview_link'] = $previewList[0]['url'] ?? $inlinePreview;
        $rows[$i]['final_links'] = $finalList;
        $rows[$i]['final_link'] = $finalList[0]['url'] ?? $inlineFinal;
    }

    return $rows;
}


