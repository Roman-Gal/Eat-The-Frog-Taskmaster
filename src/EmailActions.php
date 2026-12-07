<?php
namespace App;
final class EmailActions
{
    public function __construct(private Database $database, private string $secret, private string $appUrl) {}
    public function link(array $delivery, string $action, ?int $now = null): string
    {
        $expires = ($now ?? time()) + 604800;
        $prefix = $delivery['id'].'.'.$expires.'.'.$action;
        return rtrim($this->appUrl, '/').'/#email-result='.$prefix.'.'.$this->signature($prefix, $delivery);
    }
    private function signature(string $prefix, array $delivery): string
    {
        return hash_hmac('sha256', 'email-task-result-v1|'.$prefix.'|'.$delivery['recipient'].'|'.$delivery['reminder_revision'], $this->secret);
    }
    public function inspect(string $token, ?int $now = null): array
    {
        if (!preg_match('/^([a-f0-9]{32})\.([0-9]{10})\.(done|failed)\.([a-f0-9]{64})$/D', $token, $m) || (int) $m[2] <= ($now ?? time())) { throw new Problem(410, 'Посилання застаріло. Відкрийте актуальне завдання на сайті.'); }
        $row = $this->database->db->fetchAssociative('SELECT n.*, t.board_id, t.title, t.archived_at, t.reminder_revision AS current_revision, c.system_key, u.email, u.email_verified_at FROM notification_delivery n JOIN task t ON t.id = n.task_id JOIN board_column c ON c.id = t.column_id JOIN app_user u ON u.id = n.user_id WHERE n.id = ? AND n.channel = ?', [$m[1], 'email']);
        $prefix = $m[1].'.'.$m[2].'.'.$m[3];
        if (!$row || !hash_equals($this->signature($prefix, $row), $m[4])) { throw new Problem(410, 'Посилання недійсне або застаріло.'); }
        if ($row['delivered_at'] === null || $row['email_verified_at'] === null || $row['recipient'] !== $row['email'] || $row['archived_at'] !== null || (int) $row['current_revision'] !== (int) $row['reminder_revision'] || in_array($row['system_key'], ['done','failed'], true)) { throw new Problem(410, 'Результат уже збережено або нагадування змінено. Відкрийте актуальне завдання.'); }
        $row['action'] = $m[3];
        return $row;
    }
}
