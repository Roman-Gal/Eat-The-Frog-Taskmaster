<?php
namespace App;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\NativePasswordHasher;
final class Auth
{
    public function __construct(private Database $database, private string $secret) {}
    public function hasher(): NativePasswordHasher { return new NativePasswordHasher(); }
    public function csrf(Request $request): string
    {
        $session = $request->getSession();
        if (!$session->has('csrf')) { $session->set('csrf', Database::token()); }
        return $session->get('csrf');
    }
    public function guard(Request $request): void
    {
        // Bearer calls never consult or authenticate via cookies.
        if ($request->headers->has('Authorization')) { $this->user($request); return; }
        if (!hash_equals($this->csrf($request), $request->headers->get('X-CSRF-Token', ''))) {
            throw new Problem(403, 'Сесія форми застаріла. Оновіть сторінку.');
        }
    }
    public function user(Request $request): array
    {
        $db = $this->database->db;
        if ($request->headers->has('Authorization')) {
            $header = $request->headers->get('Authorization', '');
            $id = str_starts_with($header, 'Bearer ') ? $db->fetchOne('SELECT user_id FROM access_token WHERE token_hash = ? AND expires_at > ?', [Database::hash(substr($header, 7)), time()]) : false;
        } else {
            $session = $request->getSession();
            $id = $session->get('user_id');
            if ($id && (int) $session->get('authenticated_at', 0) < time() - 43200) { $session->invalidate(); $id = null; }
        }
        $user = $id ? $db->fetchAssociative('SELECT * FROM app_user WHERE id = ?', [$id]) : false;
        if (!$user) { throw new Problem(401, 'Увійдіть у свій акаунт.'); }
        if (!$request->headers->has('Authorization') && (int) $request->getSession()->get('credential_version', 0) !== (int) $user['credential_version']) {
            $request->getSession()->invalidate();
            throw new Problem(401, 'Пароль змінено. Увійдіть знову.');
        }
        return $user;
    }
    public function login(Request $request, string $id, int $credentialVersion): void
    {
        $request->getSession()->migrate(true);
        $request->getSession()->set('user_id', $id);
        $request->getSession()->set('authenticated_at', time());
        $request->getSession()->set('credential_version', $credentialVersion);
        $request->getSession()->set('csrf', Database::token());
    }
    public function publicUser(array $user): array
    {
        $linked = $this->database->db->fetchOne('SELECT provider_user_id FROM external_identity WHERE user_id = ? AND provider = ?', [$user['id'], 'telegram']);
        return ['id' => $user['id'], 'email' => $user['email'], 'timezone' => $user['timezone'], 'verified' => $user['email_verified_at'] !== null, 'telegramLinked' => (bool) $linked, 'telegramId' => $linked ?: null, 'ready' => $user['email_verified_at'] !== null && (bool) $linked];
    }
    public function boardUser(Request $request): array
    {
        $user = $this->user($request);
        if (!$this->publicUser($user)['ready']) { throw new Problem(403, 'Підтвердьте email і прив’яжіть Telegram на сайті, щоб відкрити дошки.', ['code' => 'onboarding_required']); }
        return $user;
    }
    public function rate(string $scope, string $identifier, int $max = 8, int $seconds = 900): void
    {
        $bucket = hash_hmac('sha256', $scope.':'.$identifier, $this->secret);
        $now = time();
        // A single atomic upsert also works when multiple workers see the first request.
        $this->database->db->executeStatement('INSERT INTO rate_limit (bucket, hits, resets_at) VALUES (?, 1, ?) ON CONFLICT (bucket) DO UPDATE SET hits = CASE WHEN rate_limit.resets_at <= ? THEN 1 ELSE rate_limit.hits + 1 END, resets_at = CASE WHEN rate_limit.resets_at <= ? THEN ? ELSE rate_limit.resets_at END', [$bucket, $now + $seconds, $now, $now, $now + $seconds]);
        if ((int) $this->database->db->fetchOne('SELECT hits FROM rate_limit WHERE bucket = ?', [$bucket]) > $max) { throw new Problem(429, 'Забагато спроб. Спробуйте пізніше.'); }
    }
    public static function body(Request $request): array
    {
        if (strlen($request->getContent()) > 65536) { throw new Problem(413, 'Завеликий запит.'); }
        try { $body = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR); }
        catch (\JsonException) { throw new Problem(400, 'Некоректний JSON.'); }
        if (!is_array($body) || array_is_list($body) && $body !== []) { throw new Problem(400, 'Очікується JSON-об’єкт.'); }
        return $body;
    }
    public static function text(array $data, string $key, int $max, bool $required = true): string
    {
        if (isset($data[$key]) && !is_string($data[$key])) { throw new Problem(422, 'Некоректне поле: '.$key); }
        $value = trim($data[$key] ?? '');
        if (($required && $value === '') || mb_strlen($value) > $max) { throw new Problem(422, 'Перевірте поле: '.$key); }
        return $value;
    }
    public static function passwordValue(array $data): string
    {
        $value = $data['password'] ?? null;
        if (!is_string($value) || $value === '' || strlen($value) > 1024) { throw new Problem(422, 'Перевірте пароль.'); }
        return $value;
    }
}
