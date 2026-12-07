<?php
namespace App;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Email;
final class MailOutbox
{
    public function __construct(private Database $database, private string $appUrl, private string $from, private string $dsn, private string $environment, private string $projectDir, private MailTemplate $templates, private FrogAssets $frogs) {}
    public function issue(array $user, string $purpose): void
    {
        $token = Database::token();
        $db = $this->database->db;
        // Serialize token issuance and consumption for this account, even with multiple workers.
        $db->executeStatement('UPDATE app_user SET credential_version = credential_version WHERE id = ?', [$user['id']]);
        $db->executeStatement('UPDATE auth_token SET used_at = ? WHERE user_id = ? AND purpose = ? AND used_at IS NULL', [time(), $user['id'], $purpose]);
        $db->insert('auth_token', ['token_hash' => Database::hash($token), 'user_id' => $user['id'], 'purpose' => $purpose, 'expires_at' => time() + ($purpose === 'verify' ? 86400 : 1800)]);
        // Fragment keeps the secret out of HTTP request URLs and access logs.
        $url = rtrim($this->appUrl, '/').'/#'.$purpose.'='.$token;
        $subject = $purpose === 'verify' ? "Підтвердження email — З'їжЖабу" : "Відновлення пароля — З'їжЖабу";
        $db->insert('mail_outbox', ['id' => Database::id(), 'recipient' => $user['email'], 'subject' => $subject, 'body' => $subject."\n\n".$url."\n\nЯкщо ви не надсилали запит, ігноруйте цей лист.", 'available_at' => time()]);
    }
    public function deliver(int $limit = 20): array
    {
        if ($this->environment === 'prod' && str_starts_with($this->dsn, 'null:')) { throw new \RuntimeException('Configure a real MAILER_DSN in production.'); }
        $db = $this->database->db;
        $rows = $db->fetchAllAssociative('SELECT * FROM mail_outbox WHERE delivered_at IS NULL AND available_at <= ? AND lease_until < ? AND attempts < 8 ORDER BY available_at LIMIT '.$limit, [time(), time()]);
        $sent = 0;
        $failed = 0;
        $started = microtime(true);
        foreach ($rows as $row) {
            if (microtime(true) - $started >= 40) { break; }
            if (!$db->executeStatement('UPDATE mail_outbox SET lease_until = ?, attempts = attempts + 1 WHERE id = ? AND delivered_at IS NULL AND lease_until < ? AND available_at <= ? AND attempts = ? AND attempts < 8', [time() + 120, $row['id'], time(), time(), (int) $row['attempts']])) { continue; }
            try {
                $this->sendText($row['id'], $row['recipient'], $row['subject'], $row['body']);
                $db->update('mail_outbox', ['delivered_at' => time(), 'body' => '[delivered]', 'lease_until' => 0], ['id' => $row['id']]);
                ++$sent;
            } catch (\Throwable) {
                ++$failed;
                $db->update('mail_outbox', ['available_at' => time() + min(3600, 30 * (2 ** (int) $row['attempts'])), 'lease_until' => 0], ['id' => $row['id']]);
            }
        }
        return ['delivered' => $sent, 'failed' => $failed];
    }
    public function sendText(string $id, string $recipient, string $subject, string $body, ?string $html = null): void
    {
        $html ??= $this->templates->plain($subject, $body);
        $email = (new Email())->from($this->from)->to($recipient)->subject($subject)->text($body)->html($html);
        $footer = $this->frogs->get('purple-recline-left');
        $email->embedFromPath($this->projectDir.'/public'.$footer['path'], 'frog-footer', 'image/png');
        if (str_starts_with($this->dsn, 'null:')) {
            if ($this->environment === 'prod') { throw new \RuntimeException('Real mail transport required.'); }
            $dir = $this->projectDir.'/var/mail';
            if (!is_dir($dir)) { mkdir($dir, 0700, true); }
            if (file_put_contents($dir.'/'.$id.'.txt', 'To: '.$recipient."\nSubject: ".$subject."\n".$body, LOCK_EX) === false) { throw new \RuntimeException('Cannot write development mail.'); }
            file_put_contents($dir.'/'.$id.'.html', str_replace('cid:frog-footer', rtrim($this->appUrl, '/').$footer['path'], $html), LOCK_EX);
            file_put_contents($dir.'/'.$id.'.eml', $email->toString(), LOCK_EX);
            return;
        }
        $transport = Transport::fromDsn($this->dsn);
        if ($transport instanceof \Symfony\Component\Mailer\Transport\Smtp\SmtpTransport && $transport->getStream() instanceof \Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream) { $transport->getStream()->setTimeout(10); }
        (new Mailer($transport))->send($email);
    }
}
