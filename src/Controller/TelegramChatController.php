<?php
namespace App\Controller;
use App\{Auth, Database, Problem, TelegramChat};
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Routing\Attribute\Route;
final class TelegramChatController
{
    public function __construct(private Auth $auth, private Database $database, private TelegramChat $chat) {}
    #[Route('/api/telegram/webhook', methods: ['POST'])]
    public function webhook(Request $request): JsonResponse
    {
        if (!hash_equals($this->chat->webhookSecret(), $request->headers->get('X-Telegram-Bot-Api-Secret-Token', ''))) { throw new Problem(403, 'Недійсний запит Telegram.'); }
        return new JsonResponse($this->chat->handle(Auth::body($request)));
    }
    #[Route('/api/telegram/browser-login', methods: ['POST'])]
    public function begin(Request $request): JsonResponse
    {
        $this->auth->guard($request);
        if ($request->headers->has('Authorization')) { throw new Problem(403, 'Відкрийте вхід на сайті у браузері.'); }
        if ($request->getSession()->has('user_id')) { throw new Problem(409, 'Ви вже увійшли. Для іншого акаунта спочатку вийдіть.'); }
        $this->auth->rate('browser-telegram-login', $request->getClientIp() ?? '', 20, 900);
        $nonce = TelegramChat::nonce(); $code = TelegramChat::code(); $hash = Database::hash($nonce);
        $url = $this->chat->chatUrl('login', $nonce);
        $this->database->db->transactional(function ($db) use ($request, $hash, $code) {
            $db->update('telegram_browser_login', ['consumed_at' => time()], ['token_hash' => $request->getSession()->get('telegram_login_challenge', '')]);
            $db->insert('telegram_browser_login', ['token_hash' => $hash, 'browser_code' => $code, 'expires_at' => time() + 600]);
        });
        $request->getSession()->set('telegram_login_challenge', $hash);
        return new JsonResponse(['url' => $url, 'browserCode' => $code, 'challengeId' => $hash]);
    }
    #[Route('/api/telegram/browser-login/status', methods: ['GET'])]
    public function status(Request $request): JsonResponse
    {
        $row = $this->database->db->fetchAssociative('SELECT approved_at, consumed_at, expires_at, telegram_id, user_id FROM telegram_browser_login WHERE token_hash = ?', [$request->getSession()->get('telegram_login_challenge', '')]);
        $state = !$row || (int) $row['expires_at'] <= time() ? 'expired' : ($row['consumed_at'] !== null ? ($row['telegram_id'] !== null && $row['user_id'] === null ? 'unlinked' : 'cancelled') : ($row['approved_at'] !== null ? 'approved' : 'pending'));
        return new JsonResponse(['state' => $state]);
    }
    #[Route('/api/telegram/browser-login/finish', methods: ['POST'])]
    public function finish(Request $request): JsonResponse
    {
        $this->auth->guard($request);
        if ($request->headers->has('Authorization') || $request->getSession()->has('user_id')) { throw new Problem(403, 'Почніть вхід у початковому браузері.'); }
        $hash = $request->getSession()->get('telegram_login_challenge', '');
        if ($hash === '' || !hash_equals($hash, Auth::text(Auth::body($request), 'challengeId', 64))) { throw new Problem(410, 'Запит входу застарів.'); }
        $user = $this->database->db->transactional(function ($db) use ($hash) {
            $row = $db->fetchAssociative('SELECT * FROM telegram_browser_login WHERE token_hash = ?', [$hash]);
            if (!$row || $row['approved_at'] === null || $row['consumed_at'] !== null || (int) $row['expires_at'] <= time()) { throw new Problem(410, 'Підтвердьте власний запит у чаті бота або почніть знову.'); }
            $db->executeStatement('UPDATE app_user SET credential_version = credential_version WHERE id = ?', [$row['user_id']]);
            $user = $db->fetchAssociative('SELECT u.* FROM app_user u JOIN external_identity e ON e.user_id = u.id AND e.provider = ? WHERE u.id = ? AND e.provider_user_id = ?', ['telegram', $row['user_id'], $row['telegram_id']]);
            if (!$user || $user['email_verified_at'] === null || (int) $user['credential_version'] !== (int) $row['credential_version']) { throw new Problem(410, 'Акаунт змінився. Почніть вхід знову.'); }
            if (!$db->executeStatement('UPDATE telegram_browser_login SET consumed_at = ? WHERE token_hash = ? AND consumed_at IS NULL AND expires_at > ?', [time(), $hash, time()])) { throw new Problem(410, 'Цей запит уже використано.'); }
            return $user;
        });
        $request->getSession()->remove('telegram_login_challenge');
        $this->auth->login($request, $user['id'], (int) $user['credential_version']);
        return new JsonResponse(['user' => $this->auth->publicUser($user), 'csrf' => $this->auth->csrf($request)]);
    }
    #[Route('/api/telegram/browser-login/cancel', methods: ['POST'])]
    public function cancel(Request $request): JsonResponse
    {
        $this->auth->guard($request);
        $hash = $request->getSession()->get('telegram_login_challenge', '');
        if ($hash !== '' && hash_equals($hash, Auth::text(Auth::body($request), 'challengeId', 64))) {
            $this->database->db->update('telegram_browser_login', ['consumed_at' => time()], ['token_hash' => $hash]);
            $request->getSession()->remove('telegram_login_challenge');
        }
        return new JsonResponse(['ok' => true]);
    }
}
