<?php
namespace App;
final class TelegramTaskActions
{
    public function __construct(private Database $database, private TaskResults $results, private TelegramBot $bot, private string $appUrl) {}
    public function handle(array $callback, string $telegramId): array
    {
        $answer = ['method' => 'answerCallbackQuery', 'callback_query_id' => (string) ($callback['id'] ?? ''), 'text' => 'Ця кнопка вже неактивна. Відкрийте актуальне завдання.', 'show_alert' => true];
        if (!preg_match('/^frog:(done|failed):([a-f0-9]{32})$/D', $callback['data'] ?? '', $m)) { return $answer; }
        $db = $this->database->db;
        $delivery = $db->fetchAssociative('SELECT n.*, t.board_id FROM notification_delivery n JOIN task t ON t.id = n.task_id JOIN external_identity e ON e.user_id = n.user_id AND e.provider = ? JOIN app_user u ON u.id = n.user_id WHERE n.id = ? AND n.channel = ? AND n.recipient = ? AND e.provider_user_id = ? AND u.email_verified_at IS NOT NULL', ['telegram', $m[2], 'telegram', $telegramId, $telegramId]);
        if (!$delivery || $delivery['delivered_at'] === null) { return $answer; }
        $task = $this->results->apply($delivery, $m[1]);
        if (!$task) { return $answer; }
        $title = $task['title'];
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
