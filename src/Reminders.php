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
        if (!$r['telegram'] && !$r['email']) { return ['remind_at' => null, 'reminder_telegram' => 0, 'reminder_email' => 0]; }
        if (!is_int($r['at']) || $r['at'] > 4102444799 || $r['at'] < 0) { throw new Problem(422, 'Вкажіть коректний час нагадування.'); }
        $fields = ['remind_at' => $r['at'], 'reminder_telegram' => (int) $r['telegram'], 'reminder_email' => (int) $r['email']];
        $changed = $current === null || array_filter($fields, fn ($v, $k) => $v !== ($current[$k] === null ? null : (int) $current[$k]), ARRAY_FILTER_USE_BOTH);
        if ($changed) {
            if ($r['at'] <= ($now ?? time())) { throw new Problem(422, 'Час нового нагадування має бути в майбутньому.'); }
            $p = $this->preferences($userId);
            if (($r['telegram'] && $p['telegramPaused']) || ($r['email'] && $p['emailPaused'])) { throw new Problem(422, 'Обраний канал призупинено в налаштуваннях акаунта.'); }
        }
        return $fields;
    }
    // Called inside the same transaction that writes a task. Existing delivered events stay final.
    public function schedule(string $taskId, string $userId, ?array $before = null, ?int $now = null): void
    {
        $now ??= time();
        $db = $this->database->db;
        $task = $db->fetchAssociative('SELECT * FROM task WHERE id = ?', [$taskId]);
        $changed = $before === null;
        foreach (['remind_at', 'reminder_telegram', 'reminder_email', 'archived_at'] as $key) {
            if ($before !== null && ($task[$key] === null ? null : (int) $task[$key]) !== ($before[$key] === null ? null : (int) $before[$key])) { $changed = true; }
        }
        if (!$changed) { return; }
        $db->executeStatement("UPDATE notification_delivery SET state = 'cancelled', last_error = 'task_changed', lease_token = NULL WHERE task_id = ? AND state IN ('pending','sending')", [$taskId]);
        $revision = (int) $task['reminder_revision'] + 1;
        $db->update('task', ['reminder_revision' => $revision], ['id' => $taskId]);
        if ($task['archived_at'] !== null || $task['remind_at'] === null || (int) $task['remind_at'] <= $now) { return; }
        $user = $db->fetchAssociative('SELECT * FROM app_user WHERE id = ?', [$userId]);
        $telegram = $db->fetchOne('SELECT provider_user_id FROM external_identity WHERE user_id = ? AND provider = ?', [$userId, 'telegram']);
        foreach (['telegram' => $telegram, 'email' => $user['email']] as $channel => $recipient) {
            if (!$task['reminder_'.$channel] || !$recipient) { continue; }
            $db->insert('notification_delivery', ['id' => Database::id(), 'user_id' => $userId, 'task_id' => $taskId, 'reminder_revision' => $revision, 'channel' => $channel, 'recipient' => $recipient, 'scheduled_at' => (int) $task['remind_at'], 'next_attempt_at' => (int) $task['remind_at'], 'created_at' => $now]);
        }
    }
    public function status(string $taskId): array
    {
        return $this->database->db->fetchAllAssociative('SELECT n.channel, n.state, n.attempts, n.next_attempt_at, n.delivered_at, n.last_error FROM notification_delivery n JOIN task t ON t.id = n.task_id AND t.reminder_revision = n.reminder_revision WHERE n.task_id = ? ORDER BY n.channel', [$taskId]);
    }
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
            if (!$db->executeStatement("UPDATE notification_delivery SET state = 'sending', attempts = attempts + 1, lease_until = ?, lease_token = ? WHERE id = ? AND state IN ('pending','sending') AND attempts = ? AND lease_until < ? AND next_attempt_at <= ?", [$now + 120, $lease, $delivery['id'], (int) $delivery['attempts'], $now, $now])) { continue; }
            $context = $db->fetchAssociative('SELECT t.*, b.title AS board_title, w.owner_id, u.email, u.email_verified_at, u.timezone FROM task t JOIN board b ON b.id = t.board_id JOIN workspace w ON w.id = b.workspace_id JOIN app_user u ON u.id = w.owner_id WHERE t.id = ?', [$delivery['task_id']]);
            $telegram = $db->fetchOne('SELECT provider_user_id FROM external_identity WHERE user_id = ? AND provider = ?', [$delivery['user_id'], 'telegram']);
            $p = $this->preferences($delivery['user_id']);
            $channel = $delivery['channel'];
            $recipient = $channel === 'telegram' ? $telegram : ($context['email'] ?? null);
            $valid = $context && $context['owner_id'] === $delivery['user_id'] && $context['email_verified_at'] !== null && $telegram && $context['archived_at'] === null && (int) $context['reminder_revision'] === (int) $delivery['reminder_revision'] && (int) $context['remind_at'] === (int) $delivery['scheduled_at'] && $context['reminder_'.$channel] && !$p[$channel.'Paused'] && (string) $recipient === $delivery['recipient'];
            $where = ['id' => $delivery['id'], 'lease_token' => $lease, 'state' => 'sending'];
            if (!$valid) {
                $db->update('notification_delivery', ['state' => 'cancelled', 'last_error' => 'inactive_or_paused', 'lease_until' => 0, 'lease_token' => null], $where);
                ++$report['cancelled']; continue;
            }
            try {
                $this->transport->send($delivery, $context);
                $db->update('notification_delivery', ['state' => 'sent', 'delivered_at' => $now, 'last_error' => null, 'lease_until' => 0, 'lease_token' => null], $where);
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
