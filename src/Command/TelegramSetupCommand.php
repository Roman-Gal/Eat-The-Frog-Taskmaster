<?php
namespace App\Command;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use App\TelegramChat;
use Symfony\Component\Console\Output\OutputInterface;
#[AsCommand(name: 'app:telegram:setup', description: 'Set and verify the dedicated bot menu without sending messages')]
final class TelegramSetupCommand extends Command
{
    public function __construct(private string $botToken, private string $botUsername, private string $appUrl, private TelegramChat $chat) { parent::__construct(); }
    protected function configure(): void { $this->addOption('webhook', null, InputOption::VALUE_NONE, 'Configure the dedicated bot chat webhook'); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!str_starts_with($this->appUrl, 'https://') || $this->botToken === '') { $output->writeln('Configure an HTTPS APP_URL and server-only bot token.'); return Command::FAILURE; }
        try {
            $bot = $this->call('getMe');
            if (strcasecmp($bot['username'] ?? '', $this->botUsername) !== 0) { throw new \RuntimeException('The token belongs to a different bot username.'); }
            $this->call('setMyName', ['name' => "З'їжЖабу · EatTheFrog"]);
            $this->call('setMyShortDescription', ['short_description' => 'Планер для справ, які треба зробити, але не хочеться починати. Спочатку жаба — потім чайочок.']);
            $this->call('setMyDescription', ['description' => "З'їжЖабу — планер для тих самих справ, які треба зробити, але весь час хочеться відкласти.\n\nЖаба може бути простою й короткою. Наприклад, сходити в душ перед сном, коли вже вмостилися на дивані. Зробіть справу — і можна видихнути.\n\nПочніть на сайті, підтвердьте email та прив’яжіть Telegram. Ваші дошки будуть і тут, і в браузері."]);
            $this->call('setChatMenuButton', ['menu_button' => ['type' => 'web_app', 'text' => "Відкрити З'їжЖабу", 'web_app' => ['url' => $this->appUrl]]]);
            $menu = $this->call('getChatMenuButton');
            // Telegram canonicalizes a bare HTTPS host by adding a trailing slash.
            if (rtrim($menu['web_app']['url'] ?? '', '/') !== rtrim($this->appUrl, '/')) { throw new \RuntimeException('Telegram menu verification failed.'); }
            $output->writeln('Menu configured and verified for @'.$bot['username'].': '.$this->appUrl);
            $output->writeln(($bot['has_main_web_app'] ?? false) ? 'Main Mini App is configured.' : 'Main Mini App still needs its HTTPS URL configured in @BotFather for account-link deep links.');
            if ($input->getOption('webhook')) {
                $url = rtrim($this->appUrl, '/').'/api/telegram/webhook';
                $existing = $this->call('getWebhookInfo');
                if (($existing['url'] ?? '') !== '' && $existing['url'] !== $url) { throw new \RuntimeException('Refusing to overwrite an unrelated webhook.'); }
                $this->call('setWebhook', ['url' => $url, 'secret_token' => $this->chat->webhookSecret(), 'allowed_updates' => ['message', 'callback_query'], 'drop_pending_updates' => false]);
                if (($this->call('getWebhookInfo')['url'] ?? '') !== $url) { throw new \RuntimeException('Webhook verification failed.'); }
                $output->writeln('Dedicated chat webhook configured and verified.');
            }
            return Command::SUCCESS;
        } catch (\Throwable $error) {
            // Never include an exception trace or an API URL containing the token.
            $output->writeln('Telegram setup failed. Check bot credentials and network access.');
            return Command::FAILURE;
        }
    }
    private function call(string $method, array $payload = []): mixed
    {
        $context = stream_context_create(['http' => ['method' => 'POST', 'header' => "Content-Type: application/json\r\n", 'content' => json_encode((object) $payload, JSON_THROW_ON_ERROR), 'timeout' => 15, 'ignore_errors' => true], 'ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
        $body = @file_get_contents('https://api.telegram.org/bot'.$this->botToken.'/'.$method, false, $context);
        if ($body === false) { throw new \RuntimeException('Telegram transport failed.'); }
        $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (!($data['ok'] ?? false)) { throw new \RuntimeException('Telegram rejected setup.'); }
        return $data['result'];
    }
}
