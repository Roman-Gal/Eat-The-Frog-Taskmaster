<?php
namespace App\Controller;
use App\{Auth, Database, MailOutbox, Problem};
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Routing\Attribute\Route;
final class AuthController
{
    public function __construct(private Auth $auth, private Database $database, private MailOutbox $mail) {}
    #[Route('/api/session', methods: ['GET'])]
    public function session(Request $request): JsonResponse
    {
        try { $user = $this->auth->publicUser($this->auth->user($request)); }
        catch (Problem $e) { if ($e->status !== 401) { throw $e; } $user = null; }
        return new JsonResponse(['user' => $user, 'csrf' => $request->headers->has('Authorization') ? null : $this->auth->csrf($request)]);
    }
    #[Route('/api/register', methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        $this->auth->guard($request);
        $this->auth->rate('register', $request->getClientIp() ?? '', 5, 3600);
        $data = Auth::body($request);
        $email = mb_strtolower(Auth::text($data, 'email', 254));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { throw new Problem(422, 'Вкажіть коректний email.'); }
        $password = $this->password($data);
        $user = ['id' => Database::id(), 'email' => $email, 'password_hash' => $this->auth->hasher()->hash($password), 'timezone' => 'Europe/Warsaw', 'created_at' => time(), 'email_verified_at' => null];
        try {
            $this->database->db->transactional(function ($db) use ($user) {
                $db->insert('app_user', $user);
                $db->insert('workspace', ['id' => Database::id(), 'owner_id' => $user['id'], 'name' => 'Мій простір']);
                $this->mail->issue($user, 'verify');
            });
        } catch (UniqueConstraintViolationException) { throw new Problem(409, 'Не вдалося створити акаунт. Спробуйте увійти або відновити пароль.'); }
        $this->auth->login($request, $user['id'], 0);
        return new JsonResponse(['user' => $this->auth->publicUser($user), 'csrf' => $this->auth->csrf($request)], 201);
    }
    #[Route('/api/login', methods: ['POST'])]
    public function login(Request $request): JsonResponse
    {
        $this->auth->guard($request);
        $data = Auth::body($request);
        $email = mb_strtolower(Auth::text($data, 'email', 254));
        $this->auth->rate('login-ip', $request->getClientIp() ?? '', 30);
        $this->auth->rate('login-email', $email, 10);
        $user = $this->database->db->fetchAssociative('SELECT * FROM app_user WHERE email = ?', [$email]);
        $hash = $user['password_hash'] ?? '$2y$13$7c8HUtgx8p3URp6hmMHAJeKf4v1gmW4fwRddnmhdRFBzDxqo3P6jC';
        $valid = $this->auth->hasher()->verify($hash, Auth::passwordValue($data));
        if (!$user || !$valid) { throw new Problem(401, 'Перевірте email і пароль.'); }
        $this->auth->login($request, $user['id'], (int) $user['credential_version']);
        return new JsonResponse(['user' => $this->auth->publicUser($user), 'csrf' => $this->auth->csrf($request)]);
    }
    #[Route('/api/logout', methods: ['POST'])]
    public function logout(Request $request): JsonResponse
    {
        $this->auth->guard($request);
        if ($request->headers->has('Authorization')) {
            $this->database->db->delete('access_token', ['token_hash' => Database::hash(substr($request->headers->get('Authorization'), 7))]);
        } else { $request->getSession()->invalidate(); }
        return new JsonResponse(['ok' => true]);
    }
    #[Route('/api/forgot-password', methods: ['POST'])]
    public function forgot(Request $request): JsonResponse
    {
        $this->auth->guard($request);
        $this->auth->rate('reset-ip', $request->getClientIp() ?? '', 10, 3600);
        $email = mb_strtolower(Auth::text(Auth::body($request), 'email', 254));
        $this->auth->rate('reset-email', $email, 3, 3600);
        $user = $this->database->db->fetchAssociative('SELECT * FROM app_user WHERE email = ?', [$email]);
        if ($user) { $this->database->db->transactional(fn () => $this->mail->issue($user, 'reset')); }
        return new JsonResponse(['message' => 'Якщо акаунт існує, лист із посиланням буде надіслано.']);
    }
    #[Route('/api/resend-verification', methods: ['POST'])]
    public function resend(Request $request): JsonResponse
    {
        $this->auth->guard($request);
        $user = $this->auth->user($request);
        $this->auth->rate('verify', $user['id'], 3, 3600);
        if ($user['email_verified_at'] === null) { $this->database->db->transactional(fn () => $this->mail->issue($user, 'verify')); }
        return new JsonResponse(['message' => 'Лист підтвердження заплановано до відправлення.']);
    }
    #[Route('/api/verify-email', methods: ['POST'])]
    public function verify(Request $request): JsonResponse { return $this->consume($request, 'verify'); }
    #[Route('/api/reset-password', methods: ['POST'])]
    public function reset(Request $request): JsonResponse { return $this->consume($request, 'reset'); }
    private function consume(Request $request, string $purpose): JsonResponse
    {
        $this->auth->guard($request);
        $this->auth->rate('consume-'.$purpose, $request->getClientIp() ?? '', 20);
        $data = Auth::body($request);
        $hash = Database::hash(Auth::text($data, 'token', 64));
        $password = $purpose === 'reset' ? $this->auth->hasher()->hash($this->password($data)) : null;
        $this->database->db->transactional(function ($db) use ($hash, $purpose, $password) {
            $token = $db->fetchAssociative('SELECT * FROM auth_token WHERE token_hash = ? AND purpose = ?', [$hash, $purpose]);
            if ($token) { $db->executeStatement('UPDATE app_user SET credential_version = credential_version WHERE id = ?', [$token['user_id']]); }
            if (!$token || !$db->executeStatement('UPDATE auth_token SET used_at = ? WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?', [time(), $hash, time()])) {
                throw new Problem(410, 'Посилання вже використано або термін дії минув.');
            }
            if ($purpose === 'verify') { $db->update('app_user', ['email_verified_at' => time()], ['id' => $token['user_id']]); }
            else {
                $db->update('app_user', ['password_hash' => $password], ['id' => $token['user_id']]);
                $db->delete('access_token', ['user_id' => $token['user_id']]);
                // A generation counter revokes every web session, including logins in the same second.
                $db->executeStatement('UPDATE app_user SET credential_version = credential_version + 1 WHERE id = ?', [$token['user_id']]);
                $db->executeStatement('UPDATE auth_token SET used_at = ? WHERE user_id = ? AND purpose = ? AND used_at IS NULL', [time(), $token['user_id'], 'reset']);
            }
        });
        if ($purpose === 'reset') { $request->getSession()->invalidate(); }
        return new JsonResponse(['ok' => true, 'csrf' => $this->auth->csrf($request)]);
    }
    #[Route('/api/settings', methods: ['PATCH'])]
    public function settings(Request $request): JsonResponse
    {
        $this->auth->guard($request);
        $user = $this->auth->user($request);
        $timezone = Auth::text(Auth::body($request), 'timezone', 64);
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) { throw new Problem(422, 'Невідомий часовий пояс.'); }
        $this->database->db->update('app_user', ['timezone' => $timezone], ['id' => $user['id']]);
        return new JsonResponse(['ok' => true]);
    }
    private function password(array $data): string
    {
        $password = $data['password'] ?? null;
        if (!is_string($password) || mb_strlen($password) < 12 || strlen($password) > 1024) { throw new Problem(422, 'Пароль: від 12 символів, не більше 1024 байтів.'); }
        return $password;
    }
}
