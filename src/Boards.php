<?php
namespace App;
final class Boards
{
    public const SYSTEM_COLUMNS = ['new' => 'Нова Жаба', 'done' => "Жабу З'їджено", 'failed' => 'Занадто Жирна Жаба'];
    public function __construct(private Database $database) {}
    public function owned(string $id, string $userId): array
    {
        $board = $this->database->db->fetchAssociative('SELECT b.* FROM board b JOIN workspace w ON w.id = b.workspace_id WHERE b.id = ? AND w.owner_id = ?', [$id, $userId]);
        if (!$board) { throw new Problem(404, 'Дошку не знайдено.'); }
        return $board;
    }
    public function snapshot(string $id, string $userId): array
    {
        $board = $this->owned($id, $userId);
        $board['revision'] = (int) $board['revision'];
        $board['columns'] = $this->database->db->fetchAllAssociative('SELECT id, title, position, system_key FROM board_column WHERE board_id = ? ORDER BY position, id', [$id]);
        $board['tasks'] = array_map($this->present(...), $this->database->db->fetchAllAssociative('SELECT * FROM task WHERE board_id = ? ORDER BY position, id', [$id]));
        return $board;
    }
    public function present(array $task): array
    {
        foreach (['version', 'position', 'created_at'] as $key) { $task[$key] = (int) $task[$key]; }
        foreach (['due_at', 'archived_at'] as $key) { $task[$key] = $task[$key] !== null ? (int) $task[$key] : null; }
        $task['checklist'] = json_decode($task['checklist'], true, 16, JSON_THROW_ON_ERROR);
        $task['reminder'] = ['at' => $task['remind_at'] !== null ? (int) $task['remind_at'] : null, 'telegram' => (bool) $task['reminder_telegram'], 'email' => (bool) $task['reminder_email']];
        $task['reminder']['repeat_minutes'] = (int) $task['reminder_repeat_minutes'];
        $series = $task['series_id'] ? $this->database->db->fetchAssociative('SELECT id, frequency, timezone, anchor_local, active, version, next_occurrence_at, next_generate_at FROM task_series WHERE id = ?', [$task['series_id']]) : false;
        $task['recurrence'] = $series ? ['id' => $series['id'], 'frequency' => $series['active'] ? $series['frequency'] : 'none', 'timezone' => $series['timezone'], 'anchor_local' => $series['anchor_local'], 'version' => (int) $series['version'], 'next_at' => $series['active'] ? (int) $series['next_occurrence_at'] : null, 'appears_at' => $series['active'] ? (int) $series['next_generate_at'] : null] : null;
        $task['occurrence_at'] = $task['occurrence_at'] === null ? null : (int) $task['occurrence_at'];
        unset($task['remind_at'], $task['reminder_telegram'], $task['reminder_email'], $task['reminder_revision'], $task['reminder_repeat_minutes']);
        return $task;
    }
    public function mutate(string $id, string $userId, callable $operation, ?int $revision = null): array
    {
        return $this->database->db->transactional(function ($db) use ($id, $userId, $operation, $revision) {
            // First statement acquires the board's write lock before reading any task versions.
            // All writers serialize on this row, including reorder and column creation.
            $sql = 'UPDATE board SET revision = revision + 1 WHERE id = ? AND workspace_id IN (SELECT id FROM workspace WHERE owner_id = ?)';
            $params = [$id, $userId];
            if ($revision !== null) { $sql .= ' AND revision = ?'; $params[] = $revision; }
            if (!$db->executeStatement($sql, $params)) {
                $current = $this->owned($id, $userId);
                throw new Problem(409, 'Дошку вже змінено. Оновіть її та повторіть дію.', ['current_revision' => (int) $current['revision']]);
            }
            $operation($db);
            return $this->snapshot($id, $userId);
        });
    }
    public static function revision(array $data): int
    {
        if (!is_int($data['revision'] ?? null) || $data['revision'] < 1) { throw new Problem(422, 'Оновіть дошку перед зміною колонок.'); }
        return $data['revision'];
    }
    public function orderColumns(string $boardId, array $ids): void
    {
        foreach ($ids as $position => $id) { $this->database->db->update('board_column', ['position' => $position], ['id' => $id, 'board_id' => $boardId]); }
    }
    public function task(string $id, string $userId): array
    {
        $task = $this->database->db->fetchAssociative('SELECT t.* FROM task t JOIN board b ON b.id = t.board_id JOIN workspace w ON w.id = b.workspace_id WHERE t.id = ? AND w.owner_id = ?', [$id, $userId]);
        if (!$task) { throw new Problem(404, 'Завдання не знайдено.'); }
        return $task;
    }
    public function checkVersion(array $task, array $data): void
    {
        if (!isset($data['version']) || !is_int($data['version'])) { throw new Problem(422, 'Потрібна версія завдання.'); }
        if ((int) $task['version'] !== $data['version']) { throw new Problem(409, 'Завдання вже змінено в іншому вікні. Перегляньте актуальні дані.', ['current' => $this->present($task)]); }
    }
    public function column(string $columnId, string $boardId): void
    {
        if (!$this->database->db->fetchOne('SELECT id FROM board_column WHERE id = ? AND board_id = ?', [$columnId, $boardId])) { throw new Problem(422, 'Колонка має належати цій дошці.'); }
    }
    public function fields(array $data): array
    {
        $fields = [];
        if (array_key_exists('title', $data)) { $fields['title'] = Auth::text($data, 'title', 240); }
        if (array_key_exists('description', $data)) { $fields['description'] = Auth::text($data, 'description', 10000, false); }
        if (array_key_exists('priority', $data)) {
            if (!in_array($data['priority'], ['low', 'normal', 'high'], true)) { throw new Problem(422, 'Некоректний пріоритет.'); }
            $fields['priority'] = $data['priority'];
        }
        if (array_key_exists('due_at', $data)) {
            if ($data['due_at'] !== null && (!is_int($data['due_at']) || $data['due_at'] < 0 || $data['due_at'] > 4102444799)) { throw new Problem(422, 'Дедлайн має бути UTC timestamp до 2100 року.'); }
            $fields['due_at'] = $data['due_at'];
        }
        if (array_key_exists('checklist', $data)) {
            if (!is_array($data['checklist']) || !array_is_list($data['checklist']) || count($data['checklist']) > 30) { throw new Problem(422, 'Максимум 30 пунктів чекліста.'); }
            $items = [];
            foreach ($data['checklist'] as $item) {
                if (!is_array($item) || !isset($item['checked']) || !is_bool($item['checked'])) { throw new Problem(422, 'Некоректний чекліст.'); }
                $items[] = ['text' => Auth::text($item, 'text', 240), 'checked' => $item['checked']];
            }
            $fields['checklist'] = json_encode($items, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        return $fields;
    }
    public function reorder(string $boardId, string $columnId, string $movingId, ?string $beforeId): void
    {
        $db = $this->database->db;
        $ids = $db->fetchFirstColumn('SELECT id FROM task WHERE board_id = ? AND column_id = ? AND archived_at IS NULL AND id <> ? ORDER BY position, id', [$boardId, $columnId, $movingId]);
        $index = $beforeId === null ? count($ids) : array_search($beforeId, $ids, true);
        if ($index === false) { throw new Problem(422, 'Позиція вже змінилася. Оновіть дошку.'); }
        array_splice($ids, $index, 0, [$movingId]);
        foreach ($ids as $position => $id) {
            $db->executeStatement('UPDATE task SET position = ?, version = version + 1 WHERE id = ? AND position <> ?', [$position, $id, $position]);
        }
    }
}
