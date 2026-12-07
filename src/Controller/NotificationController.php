<?php
namespace App\Controller;
use App\{Auth, Boards, Database, Problem, Reminders};
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Routing\Attribute\Route;
final class NotificationController
{
    public function __construct(private Auth $auth, private Database $database, private Boards $boards, private Reminders $reminders) {}
    #[Route('/api/notification-settings', methods: ['GET'])]
    public function get(Request $request): JsonResponse { return new JsonResponse($this->reminders->preferences($this->auth->user($request)['id'])); }
    #[Route('/api/notification-settings', methods: ['PATCH'])]
    public function save(Request $request): JsonResponse
    {
        $this->auth->guard($request);
        $user = $this->auth->user($request);
        $data = Auth::body($request);
        if (!is_bool($data['telegramPaused'] ?? null) || !is_bool($data['emailPaused'] ?? null)) { throw new Problem(422, 'Оберіть стан каналів сповіщення.'); }
        $this->database->db->transactional(function ($db) use ($user, $data) {
            // Serialize preference changes and never send missed reminders on resume.
            $db->executeStatement('UPDATE app_user SET credential_version = credential_version WHERE id = ?', [$user['id']]);
            $before = $this->reminders->preferences($user['id']);
            $db->executeStatement('INSERT INTO notification_preference (user_id, telegram_paused, email_paused) VALUES (?, ?, ?) ON CONFLICT (user_id) DO UPDATE SET telegram_paused = excluded.telegram_paused, email_paused = excluded.email_paused', [$user['id'], (int) $data['telegramPaused'], (int) $data['emailPaused']]);
            foreach (['telegram', 'email'] as $channel) {
                if ($before[$channel.'Paused'] || $data[$channel.'Paused']) {
                    $db->executeStatement("UPDATE notification_delivery SET state = 'cancelled', last_error = 'inactive_or_paused', lease_token = NULL, lease_until = 0 WHERE user_id = ? AND channel = ? AND scheduled_at <= ? AND state IN ('pending','sending')", [$user['id'], $channel, time()]);
                }
            }
        });
        return new JsonResponse($this->reminders->preferences($user['id']));
    }
    #[Route('/api/tasks/{id}/reminder', methods: ['GET'])]
    public function status(Request $request, string $id): JsonResponse
    {
        $this->boards->task($id, $this->auth->boardUser($request)['id']);
        return new JsonResponse(['deliveries' => $this->reminders->status($id)]);
    }
}
