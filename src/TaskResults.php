<?php
namespace App;
final class TaskResults
{
    public function __construct(private Boards $boards, private Reminders $reminders) {}
    public function apply(array $delivery, string $result): ?array
    {
        if (!in_array($result, ['done','failed'], true)) { throw new Problem(422, 'Оберіть результат завдання.'); }
        $changed = null;
        $this->boards->mutate($delivery['board_id'], $delivery['user_id'], function ($db) use ($delivery, $result, &$changed) {
            $task = $this->boards->task($delivery['task_id'], $delivery['user_id']);
            $role = $db->fetchOne('SELECT system_key FROM board_column WHERE id = ?', [$task['column_id']]);
            if ($task['archived_at'] !== null || in_array($role, ['done','failed'], true) || (int) $task['reminder_revision'] !== (int) $delivery['reminder_revision']) { return; }
            $column = $db->fetchOne('SELECT id FROM board_column WHERE board_id = ? AND system_key = ?', [$task['board_id'], $result]);
            if (!$column) { return; }
            $position = (int) $db->fetchOne('SELECT COALESCE(MAX(position), -1) + 1 FROM task WHERE column_id = ? AND archived_at IS NULL', [$column]);
            $db->update('task', ['column_id' => $column, 'position' => $position, 'version' => (int) $task['version'] + 1], ['id' => $task['id']]);
            $this->reminders->schedule($task['id'], $delivery['user_id'], $task);
            $changed = $task;
        });
        return $changed;
    }
}
