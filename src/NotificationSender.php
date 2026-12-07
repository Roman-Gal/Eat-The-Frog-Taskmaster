<?php
namespace App;
final class NotificationSender implements NotificationTransport
{
    public function __construct(private MailOutbox $mail, private string $botToken, private string $botUsername, private string $appName, private string $appUrl, private string $environment, private string $projectDir, private EmailActions $emailActions, private MailTemplate $templates) {}
    public function send(array $delivery, array $context): void
    {
        $date = (new \DateTimeImmutable('@'.$delivery['scheduled_at']))->setTimezone(new \DateTimeZone($context['timezone']))->format('d.m.Y H:i');
        $text = "Нагадування про справу\n\n".$context['title']."\nДошка: ".$context['board_title']."\n".$date.' · '.$context['timezone'];
        if ($context['description'] !== '') { $text .= "\n\n".mb_substr($context['description'], 0, 600); }
        if ((int) ($context['reminder_repeat_minutes'] ?? 0)) { $text .= "\n\nПовтор кожні ".$context['reminder_repeat_minutes'].' хв — до вибору результату або вимкнення нагадування.'; }
        if ($delivery['channel'] === 'email') {
            $open = rtrim($this->appUrl, '/').'/#task='.$context['id'];
            $done = $this->emailActions->link($delivery, 'done'); $failed = $this->emailActions->link($delivery, 'failed');
            $body = $context['description'] !== '' ? $context['description'] : 'Одна потрібна справа, до якої можна взятися зараз.';
            if ((int) ($context['reminder_repeat_minutes'] ?? 0)) { $body .= "\n\nПовтор нагадування кожні ".$context['reminder_repeat_minutes'].' хвилин.'; }
            $html = $this->templates->render($context['title'], $body, [['label' => "Жабу З'їджено", 'url' => $done, 'primary' => true], ['label' => 'Занадто Жирна Жаба', 'url' => $failed], ['label' => 'Відкрити завдання', 'url' => $open]], ['eyebrow' => 'Нагадування про справу', 'board' => $context['board_title'], 'date' => $date.' · '.$context['timezone'], 'resultActions' => true]);
            $this->mail->sendText($delivery['id'], $delivery['recipient'], mb_substr('Нагадування: '.$context['title'], 0, 200), $text."\n\nЖабу З'їджено: ".$done."\nЗанадто Жирна Жаба: ".$failed."\nВідкрити завдання: ".$open."\n\nКнопки відкривають підтвердження результату. Посилання діють 7 днів.", $html);
            return;
        }
        $url = 'https://t.me/'.$this->botUsername.($this->appName !== '' ? '/'.$this->appName : '').'?startapp=task_'.$context['id'];
        $payload = ['chat_id' => $delivery['recipient'], 'text' => $text, 'reply_markup' => ['inline_keyboard' => [[['text' => 'Відкрити завдання', 'url' => $url]]]]];
        $payload['reply_markup']['inline_keyboard'][] = [['text' => "✅ Жабу З'їджено", 'callback_data' => 'frog:done:'.$delivery['id']]];
        $payload['reply_markup']['inline_keyboard'][] = [['text' => '🐸 Занадто Жирна Жаба', 'callback_data' => 'frog:failed:'.$delivery['id']]];
        // Development never contacts real Telegram recipients.
        if ($this->environment !== 'prod') {
            $dir = $this->projectDir.'/var/notifications';
            if (!is_dir($dir)) { mkdir($dir, 0700, true); }
            if (file_put_contents($dir.'/'.$delivery['id'].'.json', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) { throw new DeliveryFailure('transport_unavailable'); }
            return;
        }
        if ($this->botToken === '' || $this->botUsername === '') { throw new DeliveryFailure('transport_unavailable'); }
        $options = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => json_encode($payload, JSON_THROW_ON_ERROR), 'timeout' => 10, 'ignore_errors' => true]]);
        // Suppress PHP warnings: transport URLs contain the bot credential.
        $raw = @file_get_contents('https://api.telegram.org/bot'.$this->botToken.'/sendMessage', false, $options);
        $result = $raw === false ? null : json_decode($raw, true);
        if (!is_array($result)) { throw new DeliveryFailure('transport_unavailable'); }
        if ($result['ok'] ?? false) { return; }
        $code = (int) ($result['error_code'] ?? 0);
        if ($code === 403) { throw new DeliveryFailure('telegram_blocked', true); }
        if ($code === 400) { throw new DeliveryFailure('telegram_recipient_unavailable', true); }
        if ($code === 429) { throw new DeliveryFailure('telegram_rate_limited', false, max(1, (int) ($result['parameters']['retry_after'] ?? 60))); }
        throw new DeliveryFailure('transport_unavailable');
    }
}
