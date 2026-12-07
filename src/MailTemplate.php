<?php
namespace App;
use Twig\Environment;
final class MailTemplate
{
    public function __construct(private Environment $twig, private string $appUrl) {}
    public function render(string $title, string $body, array $actions = [], array $meta = []): string
    {
        return $this->twig->render('email/message.html.twig', ['title' => $title, 'body' => $body, 'actions' => $actions, 'meta' => $meta, 'appUrl' => rtrim($this->appUrl, '/')]);
    }
    public function plain(string $title, string $body): string
    {
        preg_match('~https?://[^\s]+~u', $body, $m);
        $action = $m ? [['label' => str_contains($title, 'пароля') ? 'Відновити пароль планера' : 'Підтвердити email', 'url' => $m[0], 'primary' => true]] : [];
        return $this->render($title, $body, $action);
    }
}
