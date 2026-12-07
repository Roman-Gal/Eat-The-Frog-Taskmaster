<?php
namespace App\Controller;
use App\{Auth, Database, Problem, Telegram, TelegramChat};
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Routing\Attribute\Route;
final class TelegramController
{
    public function __construct(private Auth $auth, private Database $database, private Telegram $telegram, private TelegramChat $chat) {}
    #[Route('/api/telegram/auth', methods: ['POST'])]
    public function login(Request $request): JsonResponse
    {
        // No cookie authority here: only the verified signed payload grants access.
        $this->auth->rate('telegram-auth', $request->getClientIp() ?? '', 60, 300);
        $telegram = $this->telegram->validate(Auth::text(Auth::body($request), 'initData', 16384));
        $result = $this->telegram->authenticate($telegram);
        $result['user'] = $this->auth->publicUser($result['user']);
        return new JsonResponse($result);
    }
    #[Route('/api/telegram/link', methods: ['POST'])]
    public function start(Request $request): JsonResponse
    {
        $this->auth->guard($request);
        $user = $this->auth->user($request);
        if ($request->headers->has('Authorization')) { throw new Problem(403, 'Почніть прив’язку в браузері після входу за паролем.'); }
        $this->auth->rate('telegram-link', $user['id'], 5, 3600);
        if ($user['email_verified_at'] === null) { throw new Problem(403, 'Спочатку підтвердьте email.'); }
        if ($this->auth->publicUser($user)['telegramLinked']) { throw new Problem(409, 'Telegram уже прив’язано до цього акаунта.'); }
        $nonce = TelegramChat::nonce();
        $code = TelegramChat::code();
        $url = $this->chat->chatUrl('link', $nonce);
        $this->database->db->transactional(function ($db) use ($user, $nonce, $code) {
            $db->executeStatement('UPDATE telegram_link SET consumed_at = ? WHERE user_id = ? AND consumed_at IS NULL', [time(), $user['id']]);
            $db->insert('telegram_link', ['token_hash' => Database::hash($nonce), 'user_id' => $user['id'], 'browser_code' => $code, 'expires_at' => time() + 600]);
        });
        $request->getSession()->set('link_challenge', Database::hash($nonce));
        return new JsonResponse(['url' => $url, 'browserCode' => $code, 'expires_at' => time() + 600]);
    }
    #[Route('/api/telegram/link/claim', methods: ['POST'])]
    public function claim(Request $request): JsonResponse
    {
        $this->auth->rate('telegram-claim', $request->getClientIp() ?? '', 30, 600);
        $data = Auth::body($request);
        $telegram = $this->telegram->validate(Auth::text($data, 'initData', 16384));
        // The nonce must be in Telegram's signed start_param, not an arbitrary client field.
        if (!preg_match('/^link_([a-f0-9]{48}|[a-f0-9]{64})$/D', $telegram['start_param'], $matches)) { throw new Problem(422, 'Відкрийте посилання підключення з планера.'); }
        if ($this->database->db->fetchOne('SELECT id FROM external_identity WHERE provider = ? AND provider_user_id = ?', ['telegram', $telegram['id']])) { throw new Problem(409, 'Цей Telegram уже прив’язано.'); }
        $count = $this->database->db->executeStatement('UPDATE telegram_link SET telegram_id = ?, telegram_name = ?, approved_at = ? WHERE token_hash = ? AND telegram_id IS NULL AND consumed_at IS NULL AND expires_at > ?', [$telegram['id'], $telegram['name'], time(), Database::hash($matches[1]), time()]);
        if (!$count) { throw new Problem(410, 'Посилання вже використано або застаріло. Створіть нове в браузері.'); }
        return new JsonResponse(['message' => 'Поверніться до браузера та підтвердьте цей Telegram-акаунт.']);
    }
    #[Route('/api/telegram/link/status', methods: ['GET'])]
    public function status(Request $request): JsonResponse
    {
        $user = $this->auth->user($request);
        $link = $this->database->db->fetchAssociative('SELECT telegram_id, telegram_name, browser_code, approved_at, expires_at FROM telegram_link WHERE token_hash = ? AND user_id = ? AND consumed_at IS NULL AND expires_at > ?', [$request->getSession()->get('link_challenge', ''), $user['id'], time()]);
        return new JsonResponse(['pending' => $link ?: null]);
    }
    #[Route('/api/telegram/link/confirm', methods: ['POST'])]
    public function confirm(Request $request): JsonResponse
    {
        $this->auth->guard($request);
        $user = $this->auth->user($request);
        if ($request->headers->has('Authorization')) { throw new Problem(403, 'Підтвердьте прив’язку в початковому браузері.'); }
        $hash = $request->getSession()->get('link_challenge', '');
        try {
            $this->database->db->transactional(function ($db) use ($user, $hash) {
                $link = $db->fetchAssociative('SELECT * FROM telegram_link WHERE token_hash = ? AND user_id = ?', [$hash, $user['id']]);
                if (!$link || !$link['telegram_id'] || ($link['browser_code'] !== null && $link['approved_at'] === null) || !$db->executeStatement('UPDATE telegram_link SET consumed_at = ? WHERE token_hash = ? AND consumed_at IS NULL AND expires_at > ?', [time(), $hash, time()])) { throw new Problem(410, 'Спочатку підтвердьте підключення в чаті бота.'); }
                $db->insert('external_identity', ['id' => Database::id(), 'user_id' => $user['id'], 'provider' => 'telegram', 'provider_user_id' => $link['telegram_id']]);
            });
        } catch (UniqueConstraintViolationException) { throw new Problem(409, 'Telegram уже прив’язано до акаунта. Автоматичного об’єднання немає.'); }
        $request->getSession()->remove('link_challenge');
        return new JsonResponse(['ok' => true]);
    }
}
