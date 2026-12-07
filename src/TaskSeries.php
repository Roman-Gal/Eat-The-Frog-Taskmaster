<?php
namespace App;
final class TaskSeries
{
    public function __construct(private Database $database, private Boards $boards, private Reminders $reminders) {}
    public static function occurrence(string $anchor, string $frequency, int $index, string $timezone): int
    {
        [$y,$m,$d,$h,$i] = array_map('intval', preg_split('/[-T:]/', $anchor));
        if (in_array($frequency, ['monthly','yearly'], true)) {
            $months = $y * 12 + $m - 1 + $index * ($frequency === 'yearly' ? 12 : 1);
            $y = intdiv($months, 12); $m = $months % 12 + 1;
            $d = min($d, (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m), new \DateTimeZone('UTC')))->format('t'));
            $date = sprintf('%04d-%02d-%02d', $y, $m, $d);
        } else {
            $date = (new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $m, $d), new \DateTimeZone('UTC')))->modify('+'.($index * ($frequency === 'weekly' ? 7 : 1)).' days')->format('Y-m-d');
        }
        $wall = $date.sprintf('T%02d:%02d', $h, $i); $tz = new \DateTimeZone($timezone);
        $utc = (new \DateTimeImmutable($wall, new \DateTimeZone('UTC')))->getTimestamp(); $candidates = [];
        foreach ($tz->getTransitions($utc - 86400, $utc + 86400) ?: [['offset' => $tz->getOffset(new \DateTimeImmutable('@'.$utc))]] as $transition) {
            $candidate = $utc - $transition['offset'];
            if ((new \DateTimeImmutable('@'.$candidate))->setTimezone($tz)->format('Y-m-d\TH:i') === $wall) { $candidates[] = $candidate; }
        }
        // Ambiguous wall time: first occurrence. Spring gap: move forward by the missing hour.
        return $candidates ? min($candidates) : (new \DateTimeImmutable($wall, $tz))->getTimestamp();
    }
    private function template(array $task): array
    {
        return ['title' => $task['title'], 'description' => $task['description'], 'priority' => $task['priority'], 'checklist' => array_map(fn ($item) => ['text' => $item['text'], 'checked' => false], json_decode($task['checklist'], true, 16, JSON_THROW_ON_ERROR)), 'reminder_offset' => $task['remind_at'] === null ? null : (int) $task['remind_at'] - (int) $task['due_at'], 'reminder_telegram' => (int) $task['reminder_telegram'], 'reminder_email' => (int) $task['reminder_email'], 'reminder_repeat_minutes' => (int) $task['reminder_repeat_minutes']];
    }
    // Called under the board's transaction after writing the current task.
    public function configure(string $taskId, string $userId, array $data, ?int $now = null): void
    {
        if (!array_key_exists('recurrence', $data)) { return; }
        $r = $data['recurrence']; $frequency = is_array($r) ? ($r['frequency'] ?? null) : null;
        if (!in_array($frequency, ['none','daily','weekly','monthly','yearly'], true) || !is_bool($r['update_template'] ?? false)) { throw new Problem(422, 'Оберіть повторення завдання.'); }
        $now ??= time(); $db = $this->database->db; $task = $this->boards->task($taskId, $userId);
        $series = $task['series_id'] ? $db->fetchAssociative('SELECT * FROM task_series WHERE id = ?', [$task['series_id']]) : false;
        if ($series && (!is_int($r['version'] ?? null) || (int) $series['version'] !== $r['version'])) { throw new Problem(409, 'Серію вже змінено. Відкрийте актуальну картку.'); }
        if ($frequency === 'none') {
            if ($series && $series['active']) { $db->update('task_series', ['active' => 0, 'version' => (int) $series['version'] + 1], ['id' => $series['id']]); }
            return;
        }
        if ($task['due_at'] === null) { throw new Problem(422, 'Для повторення завдання вкажіть дедлайн — дату першої картки.'); }
        if ($series && $series['active'] && $series['frequency'] === $frequency) {
            if (!($r['update_template'] ?? false)) { return; }
            $template = $this->template($task); $at = (int) $series['next_occurrence_at'];
            $db->update('task_series', ['template_json' => json_encode($template, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'next_generate_at' => min($at, $at + ($template['reminder_offset'] ?? 0)), 'version' => (int) $series['version'] + 1], ['id' => $series['id']]);
            return;
        }
        if ((int) $task['due_at'] <= $now) { throw new Problem(422, 'Для нової серії оберіть майбутній дедлайн.'); }
        if ($series && $series['active']) { $db->update('task_series', ['active' => 0, 'version' => (int) $series['version'] + 1], ['id' => $series['id']]); }
        $timezone = $db->fetchOne('SELECT timezone FROM app_user WHERE id = ?', [$userId]);
        $anchor = (new \DateTimeImmutable('@'.$task['due_at']))->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d\TH:i');
        $at = self::occurrence($anchor, $frequency, 1, $timezone); $template = $this->template($task); $id = Database::id();
        $db->insert('task_series', ['id' => $id, 'board_id' => $task['board_id'], 'frequency' => $frequency, 'anchor_local' => $anchor, 'timezone' => $timezone, 'template_json' => json_encode($template, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'next_index' => 1, 'next_occurrence_at' => $at, 'next_generate_at' => min($at, $at + ($template['reminder_offset'] ?? 0)), 'created_at' => $now]);
        $db->update('task', ['series_id' => $id, 'occurrence_at' => (int) $task['due_at']], ['id' => $taskId]);
    }
    public function generate(int $limit = 20, ?int $now = null): int
    {
        $now ??= time(); $db = $this->database->db; $created = 0; $started = microtime(true);
        // One occurrence at a time; the board lock serializes configuration, generation and results.
        for ($count = 0; $count < max(1, min(100, $limit)) && microtime(true) - $started < 15; ++$count) {
            $row = $db->fetchAssociative('SELECT s.*, w.owner_id FROM task_series s JOIN board b ON b.id = s.board_id JOIN workspace w ON w.id = b.workspace_id WHERE s.active = 1 AND s.next_generate_at <= ? ORDER BY s.next_generate_at, s.id LIMIT 1', [$now]);
            if (!$row) { break; }
            $this->boards->mutate($row['board_id'], $row['owner_id'], function ($db) use ($row, $now, &$created) {
                $s = $db->fetchAssociative('SELECT * FROM task_series WHERE id = ?', [$row['id']]);
                if (!$s['active'] || (int) $s['next_generate_at'] > $now) { return; }
                $at = (int) $s['next_occurrence_at']; $template = json_decode($s['template_json'], true, 32, JSON_THROW_ON_ERROR);
                if ($at > 4102444799) { $db->update('task_series', ['active' => 0], ['id' => $s['id']]); return; }
                if (!$db->fetchOne('SELECT id FROM task WHERE series_id = ? AND occurrence_at = ?', [$s['id'], $at])) {
                    $column = $db->fetchOne('SELECT id FROM board_column WHERE board_id = ? AND system_key = ?', [$s['board_id'], 'new']);
                    $position = (int) $db->fetchOne('SELECT COALESCE(MAX(position), -1) + 1 FROM task WHERE column_id = ? AND archived_at IS NULL', [$column]);
                    $id = Database::id(); $remindAt = $template['reminder_offset'] === null ? null : $at + $template['reminder_offset'];
                    $db->insert('task', ['id' => $id, 'board_id' => $s['board_id'], 'column_id' => $column, 'series_id' => $s['id'], 'occurrence_at' => $at, 'title' => $template['title'], 'description' => $template['description'], 'priority' => $template['priority'], 'checklist' => json_encode($template['checklist'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'due_at' => $at, 'position' => $position, 'created_at' => $now, 'remind_at' => $remindAt, 'reminder_telegram' => $template['reminder_telegram'], 'reminder_email' => $template['reminder_email'], 'reminder_repeat_minutes' => $template['reminder_repeat_minutes']]);
                    $this->reminders->schedule($id, $row['owner_id'], null, $now, true); ++$created;
                }
                $index = (int) $s['next_index'] + 1; $next = self::occurrence($s['anchor_local'], $s['frequency'], $index, $s['timezone']);
                $db->update('task_series', ['next_index' => $index, 'next_occurrence_at' => $next, 'next_generate_at' => min($next, $next + ($template['reminder_offset'] ?? 0))], ['id' => $s['id']]);
            });
        }
        return $created;
    }
}
