<?php
namespace App;
final class Telegram
{
    public function __construct(private Database $database, private string $botToken, private string $botUsername, private string $appName) {}
    public function launchUrl(string $nonce): string
    {
        $this->configured();
        if (!preg_match('/^[A-Za-z0-9_]{5,32}$/', $this->botUsername) || ($this->appName !== '' && !preg_match('/^[A-Za-z0-9_]+$/', $this->appName))) { throw new Problem(503, 'Спочатку налаштуйте нового Telegram-бота.'); }
        // An empty app name uses the Main Mini App. Named apps remain supported.
        return 'https://t.me/'.$this->botUsername.($this->appName !== '' ? '/'.$this->appName : '').'?startapp=link_'.$nonce;
    }
    private function configured(): void
    {
        if ($this->botToken === '') { throw new Problem(503, 'Telegram ще не налаштовано. Вебпланер уже доступний.'); }
    }
    public function validate(string $initData, ?int $now = null): array
    {
        $this->configured();
        if (strlen($initData) > 16384) { throw new Problem(400, 'Завеликі дані Telegram.'); }
        // Do not use parse_str: it silently changes field names and accepts duplicate keys.
        $data = [];
        foreach (explode('&', $initData) as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) !== 2) { throw new Problem(401, 'Некоректні дані Telegram.'); }
            $key = urldecode($pair[0]);
            if (!preg_match('/^[a-z_]+$/', $key) || array_key_exists($key, $data)) { throw new Problem(401, 'Некоректні поля Telegram.'); }
            $data[$key] = urldecode($pair[1]);
        }
        $hash = $data['hash'] ?? '';
        unset($data['hash']);
        ksort($data, SORT_STRING);
        $check = implode("\n", array_map(fn ($k, $v) => $k.'='.$v, array_keys($data), $data));
        $secret = hash_hmac('sha256', $this->botToken, 'WebAppData', true);
        if (!preg_match('/^[a-f0-9]{64}$/', $hash) || !hash_equals(hash_hmac('sha256', $check, $secret), $hash)) { throw new Problem(401, 'Підпис Telegram не підтверджено.'); }
        $now ??= time();
        if (!ctype_digit($data['auth_date'] ?? '') || (int) $data['auth_date'] < $now - 300 || (int) $data['auth_date'] > $now + 30) { throw new Problem(401, 'Дані входу застаріли. Відкрийте Mini App знову.'); }
        try { $user = json_decode($data['user'] ?? '', true, 16, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new Problem(401, 'Не вдалося перевірити Telegram-акаунт.'); }
        if (!is_array($user) || !isset($user['id']) || !is_int($user['id']) || $user['id'] <= 0 || $user['id'] > 4503599627370495) { throw new Problem(401, 'Некоректний Telegram ID.'); }
        return ['id' => (string) $user['id'], 'name' => mb_substr((string) ($user['first_name'] ?? 'Telegram'), 0, 120), 'start_param' => $data['start_param'] ?? ''];
    }
    public function authenticate(array $telegram): array
    {
        $db = $this->database->db;
        $id = $db->fetchOne('SELECT user_id FROM external_identity WHERE provider = ? AND provider_user_id = ?', ['telegram', $telegram['id']]);
        if (!$id) { throw new Problem(403, 'Цей Telegram-акаунт ще не прив’язано. Почніть прив’язку в налаштуваннях вебпланера.', ['code' => 'telegram_unlinked']); }
        $token = Database::token();
        $db->insert('access_token', ['token_hash' => Database::hash($token), 'user_id' => $id, 'expires_at' => time() + 3600]);
        return ['token' => $token, 'expires_at' => time() + 3600, 'user' => $db->fetchAssociative('SELECT * FROM app_user WHERE id = ?', [$id])];
    }
}
