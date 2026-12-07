<?php
namespace App;
final class TelegramChat
{
    public function __construct(private Database $database, private string $secret, private string $appUrl, private string $botUsername, private TelegramTaskActions $taskActions) {}
    public function webhookSecret(): string { return hash_hmac('sha256', 'telegram-webhook-v1', $this->secret); }
    public function chatUrl(string $purpose, string $nonce): string
    {
        if (!preg_match('/^[A-Za-z0-9_]{5,32}$/', $this->botUsername)) { throw new Problem(503, 'Підключення Telegram тимчасово недоступне.'); }
        return 'https://t.me/'.$this->botUsername.'?start='.$purpose.'_'.$nonce;
    }
    public static function nonce(): string { return bin2hex(random_bytes(24)); }
    public static function code(): string { return (string) random_int(1000, 9999); }
    public function handle(array $update): array
    {
        if (!is_int($update['update_id'] ?? null)) { throw new Problem(400, 'Некоректне оновлення Telegram.'); }
        $reply = $this->database->db->transactional(function ($db) use ($update) {
            if (!$db->executeStatement('INSERT INTO telegram_bot_update (update_id, created_at) VALUES (?, ?) ON CONFLICT (update_id) DO NOTHING', [$update['update_id'], time()])) { return ['ok' => true]; }
            $db->executeStatement('DELETE FROM telegram_bot_update WHERE created_at < ?', [time() - 604800]);
            $callback = $update['callback_query'] ?? null;
            $message = $callback['message'] ?? $update['message'] ?? null;
            $from = $callback['from'] ?? $message['from'] ?? null;
            $id = $from['id'] ?? null;
            if (!is_int($id) || $id <= 0 || $id > 4503599627370495 || ($from['is_bot'] ?? false) || ($message['chat']['type'] ?? '') !== 'private' || ($message['chat']['id'] ?? null) !== $id) { return ['ok' => true]; }
            if (is_array($callback)) { return is_string($callback['data'] ?? null) && str_starts_with($callback['data'], 'frog:') ? $this->taskActions->handle($callback, (string) $id) : $this->approve($callback, (string) $id); }
            if ((int) ($message['date'] ?? 0) < time() - 600) { return ['ok' => true]; }
            $text = $message['text'] ?? '';
            if (!is_string($text)) { return ['ok' => true]; }
            if (!preg_match('/^\/start(?:@[A-Za-z0-9_]+)?\s+(link|login)_([a-f0-9]{48})$/D', $text, $match)) {
                if (!preg_match('/^\/(start|help)(?:@[A-Za-z0-9_]+)?$/D', $text)) { return ['ok' => true]; }
                return $this->message((string) $id, "З’їжЖабу — ваші дошки й особисті нагадування.\n\nУперше тут? Створіть акаунт на сайті й натисніть «Підключити Telegram». Уже підключали? На сайті можна обрати «Увійти через Telegram».\n\nБот ніколи не просить пароль або код входу в Telegram.", [[['text' => 'Відкрити сайт', 'url' => $this->appUrl]]]);
            }
            [$all, $purpose, $nonce] = $match;
            $table = $purpose === 'link' ? 'telegram_link' : 'telegram_browser_login';
            $hash = Database::hash($nonce);
            $row = $db->fetchAssociative('SELECT * FROM '.$table.' WHERE token_hash = ? AND expires_at > ? AND consumed_at IS NULL', [$hash, time()]);
            if (!$row || ($row['telegram_id'] !== null && $row['telegram_id'] !== (string) $id)) { return $this->message((string) $id, 'Посилання вже використано або застаріло. Створіть нове на сайті.'); }
            if ($row['approved_at'] !== null) { return $this->message((string) $id, 'Запит уже підтверджено. Поверніться до початкового браузера.'); }
            $identity = $db->fetchAssociative('SELECT u.* FROM external_identity e JOIN app_user u ON u.id = e.user_id WHERE e.provider = ? AND e.provider_user_id = ?', ['telegram', (string) $id]);
            if ($purpose === 'link' && $identity) { return $this->message((string) $id, 'Цей Telegram уже підключено до акаунта. Для входу оберіть на сайті «Увійти через Telegram». Інші акаунти автоматично не об’єднуються.'); }
            if ($purpose === 'login' && (!$identity || $identity['email_verified_at'] === null)) {
                // Terminal, unauthenticated result for this browser challenge; never sign up implicitly.
                $db->executeStatement('UPDATE telegram_browser_login SET telegram_id = ?, consumed_at = ? WHERE token_hash = ? AND consumed_at IS NULL AND user_id IS NULL', [(string) $id, time(), $hash]);
                return $this->message((string) $id, 'Цей Telegram ще не підключено до акаунта планера. Поверніться на сайт — там відкриється форма створення акаунта. Якщо акаунт уже є, увійдіть за email. Потім підтвердьте пошту й натисніть «Підключити Telegram».', [[['text' => 'Створити акаунт на сайті', 'url' => rtrim($this->appUrl, '/').'/#register']], [['text' => 'Увійти за email', 'url' => rtrim($this->appUrl, '/').'/#login']]]);
            }
            if ($purpose === 'link') {
                $user = $db->fetchAssociative('SELECT * FROM app_user WHERE id = ?', [$row['user_id']]);
                if (!$user || $user['email_verified_at'] === null) { return $this->message((string) $id, 'Спочатку підтвердьте email на сайті.'); }
            } else { $user = $identity; }
            $fields = ['telegram_id' => (string) $id];
            if ($purpose === 'link') { $fields['telegram_name'] = mb_substr((string) ($from['first_name'] ?? 'Telegram'), 0, 120); }
            else { $fields += ['user_id' => $user['id'], 'credential_version' => (int) $user['credential_version']]; }
            if (!$db->update($table, $fields, ['token_hash' => $hash, 'telegram_id' => $row['telegram_id']])) { return ['ok' => true]; }
            $email = preg_replace('/^(.).+(@.+)$/u', '$1•••$2', $user['email']);
            $action = $purpose === 'link' ? 'Підключити цей Telegram до акаунта' : 'Увійти на сайт в акаунт';
            $text = $action.' '.$email."?\n\nКод на сайті: ".$row['browser_code']."\nПереконайтеся, що код збігається з кодом у вашому браузері. Підтверджуйте лише власний запит. Пароль Telegram вводити не потрібно.";
            return $this->message((string) $id, $text, [[['text' => $purpose === 'link' ? 'Так, підключити Telegram' : 'Так, увійти на сайт', 'callback_data' => ($purpose === 'link' ? 'link:' : 'login:').$nonce]], [['text' => 'Це не мій запит', 'callback_data' => 'deny:'.$nonce]]]);
        });
        return $this->taskActions->finish($reply);
    }
    private function approve(array $callback, string $telegramId): array
    {
        $reply = ['method' => 'answerCallbackQuery', 'callback_query_id' => (string) ($callback['id'] ?? ''), 'text' => 'Запит уже завершено або застарів. Створіть новий на сайті.', 'show_alert' => true];
        if (!is_string($callback['data'] ?? null) || !preg_match('/^(link|login|deny):([a-f0-9]{48})$/D', $callback['data'], $m)) { return $reply; }
        $db = $this->database->db; $hash = Database::hash($m[2]);
        foreach (['link' => 'telegram_link', 'login' => 'telegram_browser_login'] as $purpose => $table) {
            if ($m[1] !== 'deny' && $m[1] !== $purpose) { continue; }
            $row = $db->fetchAssociative('SELECT * FROM '.$table.' WHERE token_hash = ? AND telegram_id = ? AND expires_at > ? AND consumed_at IS NULL', [$hash, $telegramId, time()]);
            if (!$row) { continue; }
            if ($m[1] === 'deny') {
                $db->update($table, ['consumed_at' => time()], ['token_hash' => $hash, 'telegram_id' => $telegramId]);
                $reply['text'] = 'Запит відхилено. Вхід або підключення не виконано.';
            } else {
                $db->executeStatement('UPDATE '.$table.' SET approved_at = ? WHERE token_hash = ? AND telegram_id = ? AND approved_at IS NULL AND consumed_at IS NULL AND expires_at > ?', [time(), $hash, $telegramId, time()]);
                $reply['text'] = 'Підтверджено. Поверніться на сайт у той самий браузер — він завершить дію автоматично.';
            }
            return $reply;
        }
        return $reply;
    }
    private function message(string $id, string $text, array $keyboard = []): array
    {
        $reply = ['method' => 'sendMessage', 'chat_id' => $id, 'text' => $text];
        if ($keyboard) { $reply['reply_markup'] = ['inline_keyboard' => $keyboard]; }
        return $reply;
    }
}
