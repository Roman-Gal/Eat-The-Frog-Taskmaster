<?php
namespace App\Controller;
use App\{Auth, Boards, Database, Problem, Reminders, TaskSeries};
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Routing\Attribute\Route;
final class BoardController
{
    public function __construct(private Auth $auth, private Database $database, private Boards $boards, private Reminders $reminders, private TaskSeries $series) {}
    #[Route('/api/boards', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $user = $this->auth->boardUser($request);
        return new JsonResponse(['boards' => $this->database->db->fetchAllAssociative('SELECT b.id, b.title, b.revision FROM board b JOIN workspace w ON w.id = b.workspace_id WHERE w.owner_id = ? ORDER BY b.created_at, b.id', [$user['id']])]);
    }
    #[Route('/api/boards', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $this->auth->guard($request);
        $user = $this->auth->boardUser($request);
        $this->auth->rate('create-board', $user['id'], 30, 3600);
        $title = Auth::text(Auth::body($request), 'title', 120);
        $id = Database::id();
        $this->database->db->transactional(function ($db) use ($user, $title, $id) {
            $workspace = $db->fetchOne('SELECT id FROM workspace WHERE owner_id = ?', [$user['id']]);
            $db->insert('board', ['id' => $id, 'workspace_id' => $workspace, 'title' => $title, 'created_at' => time()]);
            foreach (Boards::SYSTEM_COLUMNS as $key => $name) { $db->insert('board_column', ['id' => Database::id(), 'board_id' => $id, 'title' => $name, 'system_key' => $key, 'position' => array_search($key, array_keys(Boards::SYSTEM_COLUMNS), true)]); }
        });
        return new JsonResponse($this->boards->snapshot($id, $user['id']), 201);
    }
    #[Route('/api/boards/{id}', methods: ['GET'])]
    public function get(Request $request, string $id): JsonResponse { return new JsonResponse($this->boards->snapshot($id, $this->auth->boardUser($request)['id'])); }
    #[Route('/api/boards/{id}', methods: ['PATCH'])]
    public function rename(Request $request, string $id): JsonResponse
    {
        $this->auth->guard($request);
        $title = Auth::text(Auth::body($request), 'title', 120);
        return new JsonResponse($this->boards->mutate($id, $this->auth->boardUser($request)['id'], fn ($db) => $db->update('board', ['title' => $title], ['id' => $id])));
    }
    #[Route('/api/boards/{id}/columns', methods: ['POST'])]
    public function column(Request $request, string $id): JsonResponse
    {
        $this->auth->guard($request);
        $title = Auth::text(Auth::body($request), 'title', 80);
        return new JsonResponse($this->boards->mutate($id, $this->auth->boardUser($request)['id'], function ($db) use ($id, $title) {
            $count = (int) $db->fetchOne('SELECT COUNT(*) FROM board_column WHERE board_id = ?', [$id]);
            if ($count >= 20) { throw new Problem(422, 'Максимум 20 колонок на дошці.'); }
            $db->insert('board_column', ['id' => Database::id(), 'board_id' => $id, 'title' => $title, 'position' => $count]);
        }), 201);
    }
    #[Route('/api/boards/{id}/columns/{columnId}', methods: ['PATCH'])]
    public function renameColumn(Request $request, string $id, string $columnId): JsonResponse
    {
        $this->auth->guard($request);
        $title = Auth::text(Auth::body($request), 'title', 80);
        return new JsonResponse($this->boards->mutate($id, $this->auth->boardUser($request)['id'], function ($db) use ($id, $columnId, $title) {
            $this->boards->column($columnId, $id);
            $db->update('board_column', ['title' => $title], ['id' => $columnId]);
        }));
    }
    #[Route('/api/boards/{id}/columns/{columnId}/move', methods: ['POST'])]
    public function moveColumn(Request $request, string $id, string $columnId): JsonResponse
    {
        $this->auth->guard($request);
        $user = $this->auth->boardUser($request);
        $data = Auth::body($request);
        $revision = Boards::revision($data);
        $beforeId = isset($data['before_id']) ? Auth::text($data, 'before_id', 32) : null;
        return new JsonResponse($this->boards->mutate($id, $user['id'], function ($db) use ($id, $columnId, $beforeId) {
            $this->boards->column($columnId, $id);
            if ($beforeId === $columnId) { throw new Problem(422, 'Оберіть іншу позицію колонки.'); }
            $ids = $db->fetchFirstColumn('SELECT id FROM board_column WHERE board_id = ? AND id <> ? ORDER BY position, id', [$id, $columnId]);
            $index = $beforeId === null ? count($ids) : array_search($beforeId, $ids, true);
            if ($index === false) { throw new Problem(422, 'Цільова колонка має належати цій дошці.'); }
            array_splice($ids, $index, 0, [$columnId]);
            $this->boards->orderColumns($id, $ids);
        }, $revision));
    }
    #[Route('/api/boards/{id}/columns/{columnId}', methods: ['DELETE'])]
    public function deleteColumn(Request $request, string $id, string $columnId): JsonResponse
    {
        $this->auth->guard($request);
        $user = $this->auth->boardUser($request);
        $data = Auth::body($request);
        $revision = Boards::revision($data);
        $targetId = isset($data['target_column_id']) ? Auth::text($data, 'target_column_id', 32) : null;
        return new JsonResponse($this->boards->mutate($id, $user['id'], function ($db) use ($id, $user, $columnId, $targetId) {
            $this->boards->column($columnId, $id);
            if ($db->fetchOne('SELECT system_key FROM board_column WHERE id = ?', [$columnId]) !== null) { throw new Problem(422, 'Це системна колонка. Її не можна видалити.'); }
            $ids = $db->fetchFirstColumn('SELECT id FROM board_column WHERE board_id = ? AND id <> ? ORDER BY position, id', [$id, $columnId]);
            if (!$ids) { throw new Problem(422, 'На дошці має залишитися хоча б одна колонка.'); }
            if ($targetId !== null) {
                if ($targetId === $columnId) { throw new Problem(422, 'Перенесіть завдання до іншої колонки.'); }
                $this->boards->column($targetId, $id);
            }
            // Include archived tasks: their column reference must remain valid on restore.
            $tasks = $db->fetchAllAssociative('SELECT * FROM task WHERE board_id = ? AND column_id = ? ORDER BY CASE WHEN archived_at IS NULL THEN 0 ELSE 1 END, position, id', [$id, $columnId]);
            if ($tasks && $targetId === null) { throw new Problem(422, 'Оберіть колонку для перенесення всіх завдань, включно з архівними.'); }
            if ($tasks) {
                $position = (int) $db->fetchOne('SELECT COALESCE(MAX(position), -1) + 1 FROM task WHERE board_id = ? AND column_id = ?', [$id, $targetId]);
                foreach ($tasks as $before) {
                    $db->executeStatement('UPDATE task SET column_id = ?, position = ?, version = version + 1 WHERE id = ? AND board_id = ?', [$targetId, $position++, $before['id'], $id]);
                    $this->reminders->schedule($before['id'], $user['id'], $before);
                }
            }
            $db->delete('board_column', ['id' => $columnId, 'board_id' => $id]);
            $this->boards->orderColumns($id, $ids);
        }, $revision));
    }
    #[Route('/api/boards/{id}/tasks', methods: ['POST'])]
    public function createTask(Request $request, string $id): JsonResponse
    {
        $this->auth->guard($request);
        $user = $this->auth->boardUser($request);
        $this->auth->rate('create-task', $user['id'], 120, 600);
        $data = Auth::body($request);
        $columnId = Auth::text($data, 'column_id', 32);
        $fields = $this->boards->fields($data) + $this->reminders->fields($data, $user['id']);
        $fields['title'] = Auth::text($data, 'title', 240);
        return new JsonResponse($this->boards->mutate($id, $user['id'], function ($db) use ($id, $user, $columnId, $fields, $data) {
            $this->boards->column($columnId, $id);
            $position = (int) $db->fetchOne('SELECT COALESCE(MAX(position), -1) + 1 FROM task WHERE board_id = ? AND column_id = ? AND archived_at IS NULL', [$id, $columnId]);
            $taskId = Database::id();
            $db->insert('task', $fields + ['id' => $taskId, 'board_id' => $id, 'column_id' => $columnId, 'description' => '', 'priority' => 'normal', 'checklist' => '[]', 'position' => $position, 'created_at' => time()]);
            $this->reminders->schedule($taskId, $user['id']);
            $this->series->configure($taskId, $user['id'], $data);
        }), 201);
    }
    #[Route('/api/tasks/{id}', methods: ['PATCH'])]
    public function editTask(Request $request, string $id): JsonResponse
    {
        $this->auth->guard($request);
        $user = $this->auth->boardUser($request);
        $data = Auth::body($request);
        $task = $this->boards->task($id, $user['id']);
        $fields = $this->boards->fields($data);
        if (array_key_exists('archived', $data)) {
            if (!is_bool($data['archived'])) { throw new Problem(422, 'Некоректний стан архіву.'); }
            $fields['archived_at'] = $data['archived'] ? time() : null;
        }
        $columnId = isset($data['column_id']) ? Auth::text($data, 'column_id', 32) : null;
        $beforeId = isset($data['before_id']) ? Auth::text($data, 'before_id', 32) : null;
        return new JsonResponse($this->boards->mutate($task['board_id'], $user['id'], function ($db) use ($id, $user, $data, $fields, $columnId, $beforeId) {
            $current = $this->boards->task($id, $user['id']);
            $this->boards->checkVersion($current, $data);
            $fields += $this->reminders->fields($data, $user['id'], $current);
            if ($columnId !== null) {
                if ($current['archived_at'] !== null || isset($fields['archived_at'])) { throw new Problem(422, 'Архівне завдання не можна переміщувати.'); }
                $this->boards->column($columnId, $current['board_id']);
                $fields['column_id'] = $columnId;
                $fields['position'] = -1;
            }
            $db->update('task', $fields + ['version' => (int) $current['version'] + 1], ['id' => $id]);
            $this->reminders->schedule($id, $user['id'], $current);
            if ($columnId !== null) { $this->boards->reorder($current['board_id'], $columnId, $id, $beforeId); }
            $this->series->configure($id, $user['id'], $data);
        }));
    }
    #[Route('/api/tasks/{id}/move', methods: ['POST'])]
    public function move(Request $request, string $id): JsonResponse
    {
        $this->auth->guard($request);
        $user = $this->auth->boardUser($request);
        $data = Auth::body($request);
        $task = $this->boards->task($id, $user['id']);
        $columnId = Auth::text($data, 'column_id', 32);
        $beforeId = isset($data['before_id']) ? Auth::text($data, 'before_id', 32) : null;
        return new JsonResponse($this->boards->mutate($task['board_id'], $user['id'], function ($db) use ($id, $user, $data, $task, $columnId, $beforeId) {
            $current = $this->boards->task($id, $user['id']);
            $this->boards->checkVersion($current, $data);
            if ($current['archived_at'] !== null) { throw new Problem(422, 'Спочатку відновіть завдання з архіву.'); }
            $this->boards->column($columnId, $task['board_id']);
            $db->update('task', ['column_id' => $columnId, 'position' => -1, 'version' => (int) $current['version'] + 1], ['id' => $id]);
            $this->boards->reorder($task['board_id'], $columnId, $id, $beforeId);
            $this->reminders->schedule($id, $user['id'], $current);
        }));
    }
}
