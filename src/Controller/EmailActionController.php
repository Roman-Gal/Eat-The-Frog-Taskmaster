<?php
namespace App\Controller;
use App\{Auth, Boards, Database, EmailActions, Problem, TaskResults};
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Routing\Attribute\Route;
final class EmailActionController
{
    public function __construct(private Auth $auth, private Database $database, private EmailActions $links, private TaskResults $results) {}
    private function token(Request $request): string
    {
        $this->auth->guard($request);
        $this->auth->rate('email-result', $request->getClientIp() ?? 'unknown', 120, 600);
        return Auth::text(Auth::body($request), 'token', 160);
    }
    #[Route('/api/email-actions/preview', methods: ['POST'])]
    public function preview(Request $request): JsonResponse
    {
        $row = $this->links->inspect($this->token($request));
        return new JsonResponse(['title' => $row['title'], 'action' => $row['action'], 'label' => Boards::SYSTEM_COLUMNS[$row['action']]]);
    }
    #[Route('/api/email-actions/confirm', methods: ['POST'])]
    public function confirm(Request $request): JsonResponse
    {
        $token = $this->token($request);
        $result = $this->database->db->transactional(function ($db) use ($token) {
            $row = $this->links->inspect($token);
            // Same board lock and reminder generation checks as Telegram results.
            $task = $this->results->apply($row, $row['action']);
            if (!$task) { return null; }
            return ['title' => $task['title'], 'action' => $row['action'], 'label' => Boards::SYSTEM_COLUMNS[$row['action']]];
        });
        if (!$result) { throw new Problem(410, 'Ця дія вже неактивна. Відкрийте актуальне завдання.'); }
        return new JsonResponse($result);
    }
}
