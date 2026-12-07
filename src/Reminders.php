<?php
namespace App;
final class Reminders
{
    public function __construct(private Database $database, private NotificationTransport $transport) {}
    public function preferences(string $userId): array
    {
        $row = $this->database->db->fetchAssociative('SELECT * FROM notification_preference WHERE user_id = ?', [$userId]);
        return ['telegramPaused' => (bool) ($row['telegram_paused'] ?? false), 'emailPaused' => (bool) ($row['email_paused'] ?? false)];
    }
    public function fields(array $data, string $userId, ?array $current = null, ?int $now = null): array
    {
        if (!array_key_exists('reminder', $data)) { return []; }
        $r = $data['reminder'];
        if (!is_array($r) || !array_key_exists('at', $r) || !is_bool($r['telegram'] ?? null) || !is_bool($r['email'] ?? null)) { throw new Problem(422, 'Оберіть час і канали нагадування.'); }
        $repeat = array_key_exists('repeat_minutes', $r) ? $r['repeat_minutes'] : (int) ($current['reminder_repeat_minutes'] ?? 0);
        if (!is_int($repeat) || !in_array($repeat, [0,5,15,30,60], true)) { throw new Problem(422, 'Оберіть повтор: без повтору або кожні 5, 15, 30 чи 60 хвилин.'); }
        if (!$r['telegram'] && !$r['email']) { return ['remind_at' => null, 'reminder_telegram' => 0, 'reminder_email' => 0, 'reminder_repeat_minutes' => 0]; }
        if (!is_int($r['at']) || $r['at'] > 4102444799 || $r['at'] < 0) { throw new Problem(422, 'Вкажіть коректний час нагадування.'); }
        $fields = ['remind_at' => $r['at'], 'reminder_telegram' => (int) $r['telegram'], 'reminder_email' => (int) $r['email'], 'reminder_repeat_minutes' => $repeat];
        $changed = $current === null || array_filter($fields, fn ($v, $k) => $v !== ($current[$k] === null ? null : (int) $current[$k]), ARRAY_FILTER_USE_BOTH);
        if ($changed) {
            if ($r['at'] <= ($now ?? time())) { throw new Problem(422, 'Час нового нагадування має бути в майбутньому.'); }
            $p = $this->preferences($userId);
            if (($r['telegram'] && $p['telegramPaused']) || ($r['email'] && $p['emailPaused'])) { throw new Problem(422, 'Обраний канал призупинено в налаштуваннях акаунта.'); }
        }
        return $fields;
    }
    // Called inside the task transaction. Text edits and moves between active columns preserve the schedule.
    public function schedule(string $taskId, string $userId, ?array $before = null, ?int $now = null, bool $calendarOccurrence = false): void
    {
        $now ??= time();
        $db = $this->database->db;
        $task = $db->fetchAssociative('SELECT * FROM task WHERE id = ?', [$taskId]);
        $changed = $before === null;
        foreach (['remind_at', 'reminder_telegram', 'reminder_email', 'reminder_repeat_minutes', 'archived_at'] as $key) {
            if ($before !== null && ($task[$key] === null ? null : (int) $task[$key]) !== ($before[$key] === null ? null : (int) $before[$key])) { $changed = true; }
        }
        $terminal = $this->terminal($task['column_id']);
        if ($before !== null && $task['column_id'] !== $before['column_id'] && ($terminal || $this->terminal($before['column_id']))) { $changed = true; }
        if (!$changed) { return; }
        $db->executeStatement("UPDATE notification_delivery SET state = 'cancelled', last_error = 'task_changed', lease_token = NULL WHERE task_id = ? AND state IN ('pending','sending')", [$taskId]);
        $revision = (int) $task['reminder_revision'] + 1;
        $db->update('task', ['reminder_revision' => $revision], ['id' => $taskId]);
        if ($terminal || $task['archived_at'] !== null || $task['remind_at'] === null) { return; }
        $at = (int) $task['remind_at'];
        if ($calendarOccurrence && $at < $now - 86400) { return; }
        if ($at <= $now) {
            if (!$calendarOccurrence) {
                if (!(int) $task['reminder_repeat_minutes']) { return; }
                $at = self::next($at, (int) $task['reminder_repeat_minutes'], $now);
            }
        }
        if ($at > 4102444799) { return; }
        $user = $db->fetchAssociative('SELECT * FROM app_user WHERE id = ?', [$userId]);
        $telegram = $db->fetchOne('SELECT provider_user_id FROM external_identity WHERE user_id = ? AND provider = ?', [$userId, 'telegram']);
        foreach (['telegram' => $telegram, 'email' => $user['email']] as $channel => $recipient) {
            if (!$task['reminder_'.$channel] || !$recipient) { continue; }
            $db->insert('notification_delivery', ['id' => Database::id(), 'user_id' => $userId, 'task_id' => $taskId, 'reminder_revision' => $revision, 'channel' => $channel, 'recipient' => $recipient, 'scheduled_at' => $at, 'next_attempt_at' => $at, 'created_at' => $now]);
        }
    }
    public function status(string $taskId): array
    {
        return $this->database->db->fetchAllAssociative('SELECT n.channel, n.state, n.attempts, n.scheduled_at, n.next_attempt_at, n.delivered_at, n.delivery_count, n.last_error FROM notification_delivery n JOIN task t ON t.id = n.task_id AND t.reminder_revision = n.reminder_revision WHERE n.task_id = ? ORDER BY n.channel', [$taskId]);
    }
    private function terminal(string $columnId): bool { return in_array($this->database->db->fetchOne('SELECT system_key FROM board_column WHERE id = ?', [$columnId]), ['done','failed'], true); }
    private static function next(int $at, int $minutes, int $now): int { $seconds = $minutes * 60; return $at + max(1, (int) floor(($now - $at) / $seconds) + 1) * $seconds; }
    public function deliver(int $limit = 20, ?int $now = null): array
    {
        $now ??= time();
        $db = $this->database->db;
        $db->executeStatement("UPDATE notification_delivery SET state = 'failed', last_error = 'attempts_exhausted', lease_token = NULL, lease_until = 0 WHERE state IN ('pending','sending') AND attempts >= 8 AND lease_until < ?", [$now]);
        $rows = $db->fetchAllAssociative("SELECT * FROM notification_delivery WHERE state IN ('pending','sending') AND next_attempt_at <= ? AND lease_until < ? AND attempts < 8 ORDER BY next_attempt_at, id LIMIT ".max(1, min(100, $limit)), [$now, $now]);
        $report = ['sent' => 0, 'failed' => 0, 'cancelled' => 0];
        $started = microtime(true);
        foreach ($rows as $delivery) {
            if (microtime(true) - $started > 40) { break; }
            $lease = Database::id();
            if (!$db->executeStatement("UPDATE notification_delivery SET state = 'sending', attempts = attempts + 1, lease_until = ?, lease_token = ? WHERE id = ? AND state IN ('pending','sending') AND attempts = ? AND scheduled_at = ? AND delivery_count = ? AND lease_until < ? AND next_attempt_at <= ?", [$now + 120, $lease, $delivery['id'], (int) $delivery['attempts'], (int) $delivery['scheduled_at'], (int) $delivery['delivery_count'], $now, $now])) { continue; }
            $context = $db->fetchAssociative('SELECT t.*, b.title AS board_title, w.owner_id, u.email, u.email_verified_at, u.timezone FROM task t JOIN board b ON b.id = t.board_id JOIN workspace w ON w.id = b.workspace_id JOIN app_user u ON u.id = w.owner_id WHERE t.id = ?', [$delivery['task_id']]);
            $telegram = $db->fetchOne('SELECT provider_user_id FROM external_identity WHERE user_id = ? AND provider = ?', [$delivery['user_id'], 'telegram']);
            $p = $this->preferences($delivery['user_id']);
            $channel = $delivery['channel'];
            $recipient = $channel === 'telegram' ? $telegram : ($context['email'] ?? null);
            $period = (int) ($context['reminder_repeat_minutes'] ?? 0) * 60;
            $offset = (int) $delivery['scheduled_at'] - (int) ($context['remind_at'] ?? 0);
            $occurrence = $context && $context['remind_at'] !== null && ($period ? $offset >= 0 && $offset % $period === 0 : $offset === 0);
            $valid = $context && $context['owner_id'] === $delivery['user_id'] && $context['email_verified_at'] !== null && $telegram && $context['archived_at'] === null && !$this->terminal($context['column_id']) && (int) $context['reminder_revision'] === (int) $delivery['reminder_revision'] && $occurrence && $context['reminder_'.$channel] && !$p[$channel.'Paused'] && (string) $recipient === $delivery['recipient'];
            $where = ['id' => $delivery['id'], 'lease_token' => $lease, 'state' => 'sending'];
            if (!$valid) {
                $db->update('notification_delivery', ['state' => 'cancelled', 'last_error' => 'inactive_or_paused', 'lease_until' => 0, 'lease_token' => null], $where);
                ++$report['cancelled']; continue;
            }
            try {
                $this->transport->send($delivery, $context);
                $next = $period ? self::next((int) $delivery['scheduled_at'], (int) $context['reminder_repeat_minutes'], $now) : null;
                $fields = ['state' => 'sent', 'delivered_at' => $now, 'delivery_count' => (int) $delivery['delivery_count'] + 1, 'last_error' => null, 'lease_until' => 0, 'lease_token' => null];
                if ($next !== null && $next <= 4102444799) { $fields += ['scheduled_at' => $next, 'next_attempt_at' => $next, 'attempts' => 0]; $fields['state'] = 'pending'; }
                // Finalize this occurrence and advance atomically, guarded by its lease.
                $db->update('notification_delivery', $fields, $where);
                ++$report['sent'];
            } catch (\Throwable $error) {
                $failure = $error instanceof DeliveryFailure ? $error : new DeliveryFailure('transport_unavailable');
                $attempts = (int) $delivery['attempts'] + 1;
                $terminal = $failure->permanent || $attempts >= 8;
                $db->update('notification_delivery', ['state' => $terminal ? 'failed' : 'pending', 'last_error' => $failure->reason, 'next_attempt_at' => $now + max($failure->retryAfter, min(3600, 30 * (2 ** ($attempts - 1)))), 'lease_until' => 0, 'lease_token' => null], $where);
                if ($channel === 'telegram' && $failure->reason === 'telegram_blocked') {
                    $db->executeStatement('INSERT INTO notification_preference (user_id, telegram_paused, email_paused) VALUES (?, 1, 0) ON CONFLICT (user_id) DO UPDATE SET telegram_paused = 1', [$delivery['user_id']]);
                }
                ++$report['failed'];
            }
        }
        return $report;
    }
}
