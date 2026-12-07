<?php
use App\{Boards, Database};
use Doctrine\DBAL\Connection;
return static function (Connection $db): void {
    foreach ($db->fetchFirstColumn('SELECT id FROM board ORDER BY id') as $boardId) {
        foreach (Boards::SYSTEM_COLUMNS as $key => $title) {
            if ($db->fetchOne('SELECT id FROM board_column WHERE board_id = ? AND system_key = ?', [$boardId, $key])) { continue; }
            // Reuse only unchanged legacy defaults. Renamed and additional columns keep their data and titles.
            $legacyTitle = ['new' => 'До роботи', 'done' => 'Готово'][$key] ?? null;
            $column = $legacyTitle === null ? false : $db->fetchOne('SELECT id FROM board_column WHERE board_id = ? AND title = ? AND system_key IS NULL ORDER BY position, id LIMIT 1', [$boardId, $legacyTitle]);
            if ($column) { $db->update('board_column', ['system_key' => $key, 'title' => $title], ['id' => $column]); }
            else {
                $position = (int) $db->fetchOne('SELECT COALESCE(MAX(position), -1) + 1 FROM board_column WHERE board_id = ?', [$boardId]);
                $db->insert('board_column', ['id' => Database::id(), 'board_id' => $boardId, 'system_key' => $key, 'title' => $title, 'position' => $position]);
            }
        }
        $db->executeStatement('UPDATE board SET revision = revision + 1 WHERE id = ?', [$boardId]);
    }
    $db->executeStatement("UPDATE notification_delivery SET state = 'cancelled', last_error = 'task_finished', lease_token = NULL, lease_until = 0 WHERE state IN ('pending','sending') AND task_id IN (SELECT t.id FROM task t JOIN board_column c ON c.id = t.column_id WHERE c.system_key IN ('done','failed'))");
};
