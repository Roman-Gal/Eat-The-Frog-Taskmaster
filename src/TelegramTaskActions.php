<?php
namespace App;
final class TelegramTaskActions
{
    public function __construct(private Database $database, private Boards $boards, private Reminders $reminders, private TelegramBot $bot, private string $appUrl) {}
    public function handle(array $callback, string $telegramId): array
    {
        $answer = ['method' => 'answerCallbackQuery', 'callback_query_id' => (string) ($callback['id'] ?? ''), 'text' => 'Ця кнопка вже неактивна. Відкрийте актуальне завдання.', 'show_alert' => true];
        if (!preg_match('/^frog:(done|failed):([a-f0-9]{32})$/D', $callback['data'] ?? '', $m)) { return $answer; }
        $db = $this->database->db;
        $delivery = $db->fetchAssociative('SELECT n.*, t.board_id FROM notification_delivery n JOIN task t ON t.id = n.task_id JOIN external_identity e ON e.user_id = n.user_id AND e.provider = ? JOIN app_user u ON u.id = n.user_id WHERE n.id = ? AND n.channel = ? AND n.recipient = ? AND e.provider_user_id = ? AND u.email_verified_at IS NOT NULL', ['telegram', $m[2], 'telegram', $telegramId, $telegramId]);
        if (!$delivery || $delivery['delivered_at'] === null) { return $answer; }
        $title = null;
        $this->boards->mutate($delivery['board_id'], $delivery['user_id'], function ($db) use ($delivery, $m, &$title) {
            $task = $this->boards->task($delivery['task_id'], $delivery['user_id']);
            $role = $db->fetchOne('SELECT system_key FROM board_column WHERE id = ?', [$task['column_id']]);
            if ($task['archived_at'] !== null || in_array($role, ['done','failed'], true) || (int) $task['reminder_revision'] !== (int) $delivery['reminder_revision']) { return; }
            $column = $db->fetchOne('SELECT id FROM board_column WHERE board_id = ? AND system_key = ?', [$task['board_id'], $m[1]]);
            if (!$column) { return; }
            $position = (int) $db->fetchOne('SELECT COALESCE(MAX(position), -1) + 1 FROM task WHERE column_id = ? AND archived_at IS NULL', [$column]);
            $db->update('task', ['column_id' => $column, 'position' => $position, 'version' => (int) $task['version'] + 1], ['id' => $task['id']]);
            $this->reminders->schedule($task['id'], $delivery['user_id'], $task);
            $title = $task['title'];
        });
        if ($title === null) { return $answer; }
        $label = Boards::SYSTEM_COLUMNS[$m[1]];
        $text = $label."\n\n".$title."\n\nНагадування зупинено. Результат збережено на дошці.";
        $reply = ['method' => 'sendMessage', 'chat_id' => $telegramId, 'text' => $text];
        if ($m[1] === 'failed') { $reply = ['method' => 'sendPhoto', 'chat_id' => $telegramId, 'photo' => rtrim($this->appUrl, '/').'/assets/fat-frog.png', 'caption' => $text."\nМожна видихнути й повернутися до справи з меншим першим кроком."]; }
        $reply['reply_markup'] = ['inline_keyboard' => [[['text' => 'Відкрити завдання', 'url' => rtrim($this->appUrl, '/').'/#task='.$delivery['task_id']]]]];
        $reply['_answer_callback'] = ['callback_query_id' => $answer['callback_query_id'], 'text' => $label.' · збережено'];
        return $reply;
    }
    public function finish(array $reply): array
    {
        if (isset($reply['_answer_callback'])) { $answer = $reply['_answer_callback']; unset($reply['_answer_callback']); $this->bot->answer($answer); }
        return $reply;
    }
}
