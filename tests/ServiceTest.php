<?php
namespace App\Tests;
use App\{Database, Problem, Telegram};
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
final class ServiceTest extends WebTestCase
{
    private KernelBrowser $browser;
    private string $path;
    private const PASSWORD = 'a-strong-password-2026';
    private const BOT = '123456789:TEST_TOKEN_NOT_REAL';
    private int $botUpdateId = 100;
    protected function setUp(): void
    {
        parent::setUp();
        $this->path = dirname(__DIR__).'/var/test-'.bin2hex(random_bytes(6)).'.sqlite';
        $testUrl = $_SERVER['PLANNER_TEST_DATABASE_URL'] ?? $_ENV['PLANNER_TEST_DATABASE_URL'] ?? null;
        if ($testUrl !== null && (!str_starts_with($testUrl, 'postgresql://') || !preg_match('/^[a-z0-9_]+_(planner|psvc)_test$/', ltrim(parse_url($testUrl, PHP_URL_PATH) ?? '', '/')))) {
            throw new \RuntimeException('PostgreSQL tests require an explicitly named dedicated _planner_test or _psvc_test database.');
        }
        foreach (['DATABASE_URL' => $testUrl ?? 'sqlite:///'.str_replace('\\', '/', $this->path), 'TELEGRAM_BOT_TOKEN' => self::BOT, 'TELEGRAM_BOT_USERNAME' => 'planner_test_bot'] as $name => $value) {
            $_ENV[$name] = $_SERVER[$name] = $value; putenv($name.'='.$value);
        }
        $this->browser = static::createClient();
        $this->browser->request('GET', '/healthz');
        $db = static::getContainer()->get(Database::class)->db;
        if ($testUrl !== null) {
            if ($db->fetchOne('SELECT current_database()') !== ltrim(parse_url($testUrl, PHP_URL_PATH), '/')) { throw new \RuntimeException('Unexpected test database.'); }
            foreach (['telegram_bot_update', 'telegram_browser_login', 'notification_delivery', 'notification_preference', 'mail_outbox', 'rate_limit', 'telegram_link', 'external_identity', 'access_token', 'auth_token', 'task', 'task_series', 'board_column', 'board', 'workspace', 'app_user'] as $table) {
                $db->executeStatement('DROP TABLE IF EXISTS '.$table.' CASCADE');
            }
        }
        foreach (\App\Migrations::files() as $file) { \App\Migrations::apply($db, $file); }
    }
    protected function tearDown(): void
    {
        parent::tearDown();
        if (isset($this->path) && is_file($this->path)) unlink($this->path);
    }
    private function call(string $method, string $url, ?array $data = null, ?int $status = 200, ?string $bearer = null): array
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($bearer !== null) { $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$bearer; }
        elseif ($method !== 'GET' && !in_array($url, ['/api/telegram/auth', '/api/telegram/link/claim'], true)) {
            $this->browser->request('GET', '/api/session');
            $headers['HTTP_X_CSRF_TOKEN'] = json_decode($this->browser->getResponse()->getContent(), true)['csrf'];
        }
        $this->browser->request($method, $url, [], [], $headers, $data === null ? null : json_encode($data));
        $response = $this->browser->getResponse();
        if ($status !== null) self::assertSame($status, $response->getStatusCode(), $response->getContent());
        return json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
    private function register(string $email = 'alice@example.com'): array
    {
        return $this->call('POST', '/api/register', ['email' => $email, 'password' => self::PASSWORD], 201);
    }
    private function board(): array
    {
        $user = $this->call('GET', '/api/session')['user'];
        if (!$user['verified']) { $this->verify(); }
        if (!$user['telegramLinked']) {
            $link = $this->call('POST', '/api/telegram/link', ['password' => self::PASSWORD]);
            parse_str(parse_url($link['url'], PHP_URL_QUERY), $query);
            $this->call('POST', '/api/telegram/link/claim', ['initData' => $this->signed((int) hexdec(substr($user['id'], 0, 7)), $query['start'])]);
            $this->call('POST', '/api/telegram/link/confirm', []);
        }
        return $this->call('POST', '/api/boards', ['title' => 'Моя дошка'], 201);
    }
    private function task(array $board, string $title = 'Перше завдання'): array
    {
        return $this->call('POST', '/api/boards/'.$board['id'].'/tasks', ['title' => $title, 'column_id' => $board['columns'][0]['id']], 201);
    }
    private function tokenFromMail(string $purpose): string
    {
        $email = $this->call('GET', '/api/session')['user']['email'];
        $body = static::getContainer()->get(Database::class)->db->fetchOne('SELECT body FROM mail_outbox WHERE body LIKE ? AND recipient = ? ORDER BY available_at DESC', ['%#'.$purpose.'=%', $email]);
        self::assertIsString($body);
        preg_match('/#'.$purpose.'=([a-f0-9]{64})/', $body, $m);
        return $m[1];
    }
    private function verify(): void { $this->call('POST', '/api/verify-email', ['token' => $this->tokenFromMail('verify')]); }
    private function bot(array $data, bool $valid = true): array
    {
        $secret = static::getContainer()->get(\App\TelegramChat::class)->webhookSecret();
        $this->browser->request('POST', '/api/telegram/webhook', [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => $valid ? $secret : 'forged'], json_encode(['update_id' => ++$this->botUpdateId] + $data));
        self::assertSame($valid ? 200 : 403, $this->browser->getResponse()->getStatusCode(), $this->browser->getResponse()->getContent());
        return json_decode($this->browser->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
    }
    private function botStart(string $url, int $id = 1234567): array
    {
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        self::assertLessThanOrEqual(64, strlen($q['start']));
        return $this->bot(['message' => ['date' => time(), 'chat' => ['id' => $id, 'type' => 'private'], 'from' => ['id' => $id, 'first_name' => 'Roman'], 'text' => '/start '.$q['start']]]);
    }
    private function botApprove(array $reply, int $id = 1234567, bool $deny = false): array
    {
        return $this->bot(['callback_query' => ['id' => 'callback-'.++$this->botUpdateId, 'data' => $reply['reply_markup']['inline_keyboard'][$deny ? 1 : 0][0]['callback_data'], 'from' => ['id' => $id], 'message' => ['chat' => ['id' => $id, 'type' => 'private']]]]);
    }
    private function signed(int $id = 1234567, string $start = '', ?int $date = null): string
    {
        $fields = ['auth_date' => (string) ($date ?? time()), 'query_id' => 'test-query', 'user' => json_encode(['id' => $id, 'first_name' => 'Roman'], JSON_UNESCAPED_UNICODE)];
        if ($start !== '') $fields['start_param'] = $start;
        ksort($fields);
        $check = implode("\n", array_map(fn ($k, $v) => $k.'='.$v, array_keys($fields), $fields));
        $fields['hash'] = hash_hmac('sha256', $check, hash_hmac('sha256', self::BOT, 'WebAppData', true));
        return http_build_query($fields);
    }
    public function testFullWebJourneyPersistsAndRejectsStaleMoves(): void
    {
        $this->register();
        $board = $this->task($this->board());
        $task = $board['tasks'][0];
        $updated = $this->call('POST', '/api/tasks/'.$task['id'].'/move', ['version' => $task['version'], 'column_id' => $board['columns'][1]['id']]);
        self::assertSame($board['columns'][1]['id'], $updated['tasks'][0]['column_id']);
        $conflict = $this->call('PATCH', '/api/tasks/'.$task['id'], ['version' => $task['version'], 'title' => 'Застаріле вікно'], 409);
        self::assertSame($updated['tasks'][0]['version'], $conflict['current']['version']);
        $this->call('POST', '/api/logout', []);
        $this->call('POST', '/api/login', ['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        $fresh = $this->call('GET', '/api/boards/'.$board['id']);
        self::assertSame('Перше завдання', $fresh['tasks'][0]['title']);
        self::assertSame($board['columns'][1]['id'], $fresh['tasks'][0]['column_id']);
    }
    public function testOtherAccountCannotReadWriteMoveOrUseForeignColumn(): void
    {
        $this->register(); $alice = $this->task($this->board()); $task = $alice['tasks'][0];
        $this->call('POST', '/api/logout', []); $this->register('bob@example.com'); $bob = $this->board();
        self::assertCount(1, $this->call('GET', '/api/boards')['boards']);
        $this->call('GET', '/api/boards/'.$alice['id'], null, 404);
        $this->call('PATCH', '/api/boards/'.$alice['id'], ['title' => 'Attack'], 404);
        $this->call('PATCH', '/api/tasks/'.$task['id'], ['version' => $task['version'], 'title' => 'Attack'], 404);
        $this->call('POST', '/api/tasks/'.$task['id'].'/move', ['version' => 1, 'column_id' => $bob['columns'][0]['id']], 404);
        $this->call('POST', '/api/boards/'.$bob['id'].'/tasks', ['title' => 'Cross-board', 'column_id' => $alice['columns'][0]['id']], 422);
        $this->call('POST', '/api/boards/'.$alice['id'].'/columns', ['title' => 'Attack'], 404);
    }
    public function testCsrfAndInputValidation(): void
    {
        $this->register();
        $this->browser->request('POST', '/api/boards', [], [], ['CONTENT_TYPE' => 'application/json'], '{"title":"attack"}');
        self::assertResponseStatusCodeSame(403);
        $board = $this->board();
        $this->call('POST', '/api/boards/'.$board['id'].'/tasks', ['title' => ['bad'], 'column_id' => $board['columns'][0]['id']], 422);
        $this->call('PATCH', '/api/settings', ['timezone' => 'Unknown/Zone'], 422);
        $this->call('PATCH', '/api/settings', ['timezone' => 'Europe/Kyiv']);
        self::assertSame('Europe/Kyiv', $this->call('GET', '/api/session')['user']['timezone']);
    }
    public function testChecklistArchiveRestoreAndReorder(): void
    {
        $this->register(); $board = $this->task($this->board(), 'A'); $board = $this->task($board, 'B');
        $a = $board['tasks'][0]; $b = $board['tasks'][1];
        $board = $this->call('POST', '/api/tasks/'.$b['id'].'/move', ['version' => $b['version'], 'column_id' => $b['column_id'], 'before_id' => $a['id']]);
        self::assertSame('B', $board['tasks'][0]['title']);
        $b = $board['tasks'][0];
        $board = $this->call('PATCH', '/api/tasks/'.$b['id'], ['version' => $b['version'], 'archived' => true, 'priority' => 'high', 'due_at' => 1792891800, 'checklist' => [['text' => 'Done', 'checked' => true]]]);
        $b = array_values(array_filter($board['tasks'], fn ($t) => $t['id'] === $b['id']))[0];
        self::assertNotNull($b['archived_at']); self::assertTrue($b['checklist'][0]['checked']);
        $board = $this->call('PATCH', '/api/tasks/'.$b['id'], ['version' => $b['version'], 'archived' => false]);
        self::assertNull(array_values(array_filter($board['tasks'], fn ($t) => $t['id'] === $b['id']))[0]['archived_at']);
    }
    public function testEmailAndResetTokensAreSingleUseAndResetRevokesSessions(): void
    {
        $this->register(); $verify = $this->tokenFromMail('verify');
        $this->call('POST', '/api/verify-email', ['token' => $verify]);
        $this->call('POST', '/api/verify-email', ['token' => $verify], 410);
        self::assertTrue($this->call('GET', '/api/session')['user']['verified']);
        $this->call('POST', '/api/forgot-password', ['email' => 'alice@example.com']);
        $token = $this->tokenFromMail('reset');
        $newPassword = 'a-new-strong-password-2026';
        $this->call('POST', '/api/reset-password', ['token' => $token, 'password' => $newPassword]);
        self::assertNull($this->call('GET', '/api/session')['user']);
        $this->call('POST', '/api/reset-password', ['token' => $token, 'password' => $newPassword], 410);
        $this->call('POST', '/api/login', ['email' => 'alice@example.com', 'password' => self::PASSWORD], 401);
        $this->call('POST', '/api/login', ['email' => 'alice@example.com', 'password' => $newPassword]);
        $unknown = $this->call('POST', '/api/forgot-password', ['email' => 'nobody@example.com']);
        self::assertStringContainsString('Якщо акаунт існує', $unknown['message']);
    }
    public function testExpiredEmailTokenAndRateLimit(): void
    {
        $this->register(); $token = $this->tokenFromMail('verify');
        static::getContainer()->get(Database::class)->db->executeStatement('UPDATE auth_token SET expires_at = 1');
        $this->call('POST', '/api/verify-email', ['token' => $token], 410);
        for ($i = 0; $i < 10; ++$i) $this->call('POST', '/api/login', ['email' => 'alice@example.com', 'password' => 'incorrect'], 401);
        $this->call('POST', '/api/login', ['email' => 'alice@example.com', 'password' => 'incorrect'], 429);
    }
    public function testTelegramLinkRequiresVerifiedEmailAndBrowserConfirmation(): void
    {
        $this->register();
        $this->call('POST', '/api/telegram/link', ['password' => self::PASSWORD], 403);
        $this->verify();
        $link = $this->call('POST', '/api/telegram/link', ['password' => self::PASSWORD]);
        parse_str(parse_url($link['url'], PHP_URL_QUERY), $query);
        $init = $this->signed(1234567, $query['start']);
        $this->call('POST', '/api/telegram/auth', ['initData' => $this->signed()], 403);
        $this->call('POST', '/api/telegram/link/claim', ['initData' => $init]);
        $this->call('POST', '/api/telegram/link/claim', ['initData' => $init], 410);
        $this->call('POST', '/api/telegram/auth', ['initData' => $this->signed()], 403);
        self::assertSame('1234567', $this->call('GET', '/api/telegram/link/status')['pending']['telegram_id']);
        $this->call('POST', '/api/telegram/link/confirm', []);
        $this->call('POST', '/api/telegram/link/confirm', [], 410);
        $webBoard = $this->task($this->board());
        $auth = $this->call('POST', '/api/telegram/auth', ['initData' => $this->signed()]);
        $tgBoard = $this->call('GET', '/api/boards/'.$webBoard['id'], null, 200, $auth['token']);
        self::assertSame($webBoard['tasks'], $tgBoard['tasks']);
        $task = $tgBoard['tasks'][0];
        $this->call('POST', '/api/tasks/'.$task['id'].'/move', ['version' => $task['version'], 'column_id' => $webBoard['columns'][2]['id']], 200, $auth['token']);
        self::assertSame($webBoard['columns'][2]['id'], $this->call('GET', '/api/boards/'.$webBoard['id'])['tasks'][0]['column_id']);
        $this->call('POST', '/api/logout', [], 200, $auth['token']);
        $this->call('GET', '/api/boards', null, 401, $auth['token']);
    }
    public function testForgedExpiredFutureAndDuplicateTelegramDataAreRejected(): void
    {
        $this->call('POST', '/api/telegram/auth', ['initData' => str_replace('1234567', '9999999', $this->signed())], 401);
        $this->call('POST', '/api/telegram/auth', ['initData' => $this->signed(1234567, '', time() - 301)], 401);
        $this->call('POST', '/api/telegram/auth', ['initData' => $this->signed(1234567, '', time() + 60)], 401);
        $this->call('POST', '/api/telegram/auth', ['initData' => $this->signed().'&auth_date=1'], 401);
        // A claimed email or username never creates or merges a local user.
        $this->call('POST', '/api/telegram/auth', ['initData' => $this->signed()], 403);
        self::assertSame(0, (int) static::getContainer()->get(Database::class)->db->fetchOne('SELECT COUNT(*) FROM app_user'));
    }
    public function testMainAndNamedMiniAppLinks(): void
    {
        $db = static::getContainer()->get(Database::class);
        $nonce = str_repeat('a', 64);
        self::assertSame('https://t.me/planner_test_bot?startapp=link_'.$nonce, (new Telegram($db, self::BOT, 'planner_test_bot', ''))->launchUrl($nonce));
        self::assertSame('https://t.me/planner_test_bot/planner?startapp=link_'.$nonce, (new Telegram($db, self::BOT, 'planner_test_bot', 'planner'))->launchUrl($nonce));
    }
    public function testExpiredBearerCannotFallBackToValidCookie(): void
    {
        $this->register();
        $this->call('GET', '/api/boards', null, 401, 'invalid-token');
        $this->call('GET', '/api/boards', null, 403);
    }
    public function testPasswordWhitespaceIsPreserved(): void
    {
        $password = '  spaces-are-part-of-a-password  ';
        $this->call('POST', '/api/register', ['email' => 'spaces@example.com', 'password' => $password], 201);
        $this->call('POST', '/api/logout', []);
        $this->call('POST', '/api/login', ['email' => 'spaces@example.com', 'password' => trim($password)], 401);
        $this->call('POST', '/api/login', ['email' => 'spaces@example.com', 'password' => $password]);
    }
    public function testResetRevokesAnotherBrowserAndExistingBearer(): void
    {
        $this->register();
        $first = $this->browser;
        $id = $this->call('GET', '/api/session')['user']['id'];
        static::getContainer()->get(Database::class)->db->insert('access_token', ['token_hash' => Database::hash('existing-bearer'), 'user_id' => $id, 'expires_at' => time() + 3600]);
        $this->browser = new KernelBrowser(new \App\Kernel('test', true));
        $this->call('POST', '/api/forgot-password', ['email' => 'alice@example.com']);
        $db = new Database($_ENV['DATABASE_URL']);
        $body = $db->db->fetchOne('SELECT body FROM mail_outbox WHERE body LIKE ?', ['%#reset=%']);
        preg_match('/#reset=([a-f0-9]{64})/', $body, $m);
        $this->call('POST', '/api/reset-password', ['token' => $m[1], 'password' => 'another-new-password-2026']);
        $this->browser = $first;
        $this->call('GET', '/api/boards', null, 401);
        $this->call('GET', '/api/boards', null, 401, 'existing-bearer');
        $this->call('POST', '/api/login', ['email' => 'alice@example.com', 'password' => 'another-new-password-2026']);
    }
    public function testEditingAndMovingAreAtomic(): void
    {
        $this->register(); $board = $this->task($this->board()); $t = $board['tasks'][0];
        $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'title' => 'Must roll back', 'column_id' => $board['columns'][1]['id'], 'before_id' => 'missing-task'], 422);
        $fresh = $this->call('GET', '/api/boards/'.$board['id']);
        self::assertSame($t['title'], $fresh['tasks'][0]['title']);
        self::assertSame($t['version'], $fresh['tasks'][0]['version']);
        $updated = $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'title' => 'Saved atomically', 'column_id' => $board['columns'][1]['id']]);
        self::assertSame('Saved atomically', $updated['tasks'][0]['title']);
        self::assertSame($board['columns'][1]['id'], $updated['tasks'][0]['column_id']);
    }
    public function testTelegramCannotBeRelinkedToAnotherUserAndExpiredLinksFail(): void
    {
        $this->register(); $this->verify();
        $link = $this->call('POST', '/api/telegram/link', ['password' => self::PASSWORD]);
        parse_str(parse_url($link['url'], PHP_URL_QUERY), $query);
        $this->call('POST', '/api/telegram/link/claim', ['initData' => $this->signed(1234567, $query['start'])]);
        $this->call('POST', '/api/telegram/link/confirm', []);
        $this->call('POST', '/api/logout', []); $this->register('bob@example.com'); $this->verify();
        $link = $this->call('POST', '/api/telegram/link', ['password' => self::PASSWORD]);
        parse_str(parse_url($link['url'], PHP_URL_QUERY), $query);
        $this->call('POST', '/api/telegram/link/claim', ['initData' => $this->signed(1234567, $query['start'])], 409);
        static::getContainer()->get(Database::class)->db->executeStatement('UPDATE telegram_link SET expires_at = 1 WHERE consumed_at IS NULL');
        $this->call('POST', '/api/telegram/link/claim', ['initData' => $this->signed(7654321, $query['start'])], 410);
        $this->call('POST', '/api/telegram/link/confirm', [], 410);
    }
    public function testMailOutboxRetriesAndDoesNotRedeliverCompletedMail(): void
    {
        $this->register();
        $database = static::getContainer()->get(Database::class);
        $id = $database->db->fetchOne('SELECT id FROM mail_outbox');
        $bad = new \App\MailOutbox($database, 'http://localhost', 'planner@example.test', 'unsupported://invalid', 'test', dirname(__DIR__), static::getContainer()->get(\App\MailTemplate::class), static::getContainer()->get(\App\FrogAssets::class));
        self::assertSame(['delivered' => 0, 'failed' => 1], $bad->deliver());
        $row = $database->db->fetchAssociative('SELECT * FROM mail_outbox WHERE id = ?', [$id]);
        self::assertSame(1, (int) $row['attempts']);
        self::assertGreaterThan(time(), (int) $row['available_at']);
        self::assertSame(['delivered' => 0, 'failed' => 0], $bad->deliver());
        $database->db->update('mail_outbox', ['available_at' => time() - 1], ['id' => $id]);
        $local = new \App\MailOutbox($database, 'http://localhost', 'planner@example.test', 'null://null', 'test', dirname(__DIR__), static::getContainer()->get(\App\MailTemplate::class), static::getContainer()->get(\App\FrogAssets::class));
        try {
            self::assertSame(['delivered' => 1, 'failed' => 0], $local->deliver());
            self::assertSame(['delivered' => 0, 'failed' => 0], $local->deliver());
            self::assertSame('[delivered]', $database->db->fetchOne('SELECT body FROM mail_outbox WHERE id = ?', [$id]));
            self::assertFileExists(dirname(__DIR__).'/var/mail/'.$id.'.txt');
        } finally { @unlink(dirname(__DIR__).'/var/mail/'.$id.'.txt'); }
    }
    public function testWebsiteSetupIsRequiredBeforeBoardAccess(): void
    {
        $this->register();
        $blocked = $this->call('GET', '/api/boards', null, 403);
        self::assertSame('onboarding_required', $blocked['code']);
        $this->call('POST', '/api/boards', ['title' => 'Blocked'], 403);
        $this->verify();
        self::assertFalse($this->call('GET', '/api/session')['user']['ready']);
        $this->call('GET', '/api/boards', null, 403);
        $this->board();
        self::assertTrue($this->call('GET', '/api/session')['user']['ready']);
    }
    public function testChatLinkNeedsNoPasswordButRequiresExplicitTelegramApproval(): void
    {
        $this->register(); $this->verify();
        $link = $this->call('POST', '/api/telegram/link', []);
        $reply = $this->botStart($link['url']);
        self::assertStringContainsString($link['browserCode'], $reply['text']);
        self::assertSame('sendMessage', $reply['method']);
        self::assertNull($this->call('GET', '/api/telegram/link/status')['pending']['approved_at']);
        $this->call('POST', '/api/telegram/link/confirm', [], 410);
        $wrong = $this->botApprove($reply, 7654321);
        self::assertStringContainsString('застарів', $wrong['text']);
        self::assertNull($this->call('GET', '/api/telegram/link/status')['pending']['approved_at']);
        $this->botApprove($reply);
        self::assertNotNull($this->call('GET', '/api/telegram/link/status')['pending']['approved_at']);
        $first = $this->browser;
        $this->browser = new KernelBrowser(new \App\Kernel('test', true));
        $this->call('POST', '/api/login', ['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        $this->call('POST', '/api/telegram/link/confirm', [], 410);
        $this->browser = $first;
        $this->call('POST', '/api/telegram/link/confirm', []);
        self::assertTrue($this->call('GET', '/api/session')['user']['ready']);
    }
    public function testChatWebsiteLoginIsSingleUseAndBoundToOriginalBrowser(): void
    {
        $this->register(); $this->verify();
        $link = $this->call('POST', '/api/telegram/link', []);
        $reply = $this->botStart($link['url']); $this->botApprove($reply);
        $this->call('POST', '/api/telegram/link/confirm', []);
        $id = $this->call('GET', '/api/session')['user']['id'];
        $this->call('POST', '/api/logout', []);
        $login = $this->call('POST', '/api/telegram/browser-login', []);
        $reply = $this->botStart($login['url']);
        self::assertStringContainsString($login['browserCode'], $reply['text']);
        $this->call('POST', '/api/telegram/browser-login/finish', ['challengeId' => $login['challengeId']], 410);
        $this->botApprove($reply);
        self::assertSame('approved', $this->call('GET', '/api/telegram/browser-login/status')['state']);
        $first = $this->browser; $this->browser = new KernelBrowser(new \App\Kernel('test', true));
        $this->call('POST', '/api/telegram/browser-login/finish', ['challengeId' => $login['challengeId']], 410);
        $this->browser = $first;
        $result = $this->call('POST', '/api/telegram/browser-login/finish', ['challengeId' => $login['challengeId']]);
        self::assertSame($id, $result['user']['id']);
        $this->call('POST', '/api/logout', []);
        $this->call('POST', '/api/telegram/browser-login/finish', ['challengeId' => $login['challengeId']], 410);
    }
    public function testChatWebhookRejectsForgedUpdatesAndDoesNotCreateAccounts(): void
    {
        $this->bot(['message' => []], false);
        $login = $this->call('POST', '/api/telegram/browser-login', []);
        $reply = $this->botStart($login['url']);
        self::assertStringEndsWith('/#register', $reply['reply_markup']['inline_keyboard'][0][0]['url']);
        self::assertStringEndsWith('/#login', $reply['reply_markup']['inline_keyboard'][1][0]['url']);
        self::assertSame('unlinked', $this->call('GET', '/api/telegram/browser-login/status')['state']);
        $this->call('POST', '/api/telegram/browser-login/finish', ['challengeId' => $login['challengeId']], 410);
        $repeat = $this->botStart($login['url']);
        self::assertStringContainsString('застаріло', $repeat['text']);
        self::assertSame(0, (int) static::getContainer()->get(Database::class)->db->fetchOne('SELECT COUNT(*) FROM app_user'));
        $this->call('POST', '/api/telegram/browser-login/cancel', ['challengeId' => $login['challengeId']]);
        self::assertSame('expired', $this->call('GET', '/api/telegram/browser-login/status')['state']);
    }
    public function testChatRejectsDenialExpiryReplayAndPasswordReset(): void
    {
        $this->register(); $this->board();
        $id = (int) $this->call('GET', '/api/session')['user']['telegramId'];
        $this->call('POST', '/api/logout', []);
        $login = $this->call('POST', '/api/telegram/browser-login', []);
        $reply = $this->botStart($login['url'], $id); $this->botApprove($reply, $id, true);
        self::assertSame('cancelled', $this->call('GET', '/api/telegram/browser-login/status')['state']);
        $this->call('POST', '/api/telegram/browser-login/finish', ['challengeId' => $login['challengeId']], 410);
        $login = $this->call('POST', '/api/telegram/browser-login', []);
        $reply = $this->botStart($login['url'], $id); $this->botApprove($reply, $id);
        $db = new Database($_ENV['DATABASE_URL']);
        $db->db->executeStatement('UPDATE app_user SET credential_version = credential_version + 1');
        $this->call('POST', '/api/telegram/browser-login/finish', ['challengeId' => $login['challengeId']], 410);
        $db->db->executeStatement('UPDATE telegram_browser_login SET expires_at = 1');
        self::assertSame('expired', $this->call('GET', '/api/telegram/browser-login/status')['state']);
        $this->botApprove($reply, $id);
        // A replayed delivery of the same authenticated update never repeats an action.
        $chat = static::getContainer()->get(\App\TelegramChat::class);
        self::assertSame(['ok' => true], $chat->handle(['update_id' => $this->botUpdateId]));
    }
    public function testColumnsCanMovePersistAndRejectStaleOrder(): void
    {
        $this->register(); $board = $this->board(); $ids = array_column($board['columns'], 'id');
        $moved = $this->call('POST', '/api/boards/'.$board['id'].'/columns/'.$ids[2].'/move', ['revision' => $board['revision'], 'before_id' => $ids[0]]);
        self::assertSame([$ids[2], $ids[0], $ids[1]], array_column($moved['columns'], 'id'));
        $this->call('POST', '/api/boards/'.$board['id'].'/columns/'.$ids[0].'/move', ['revision' => $board['revision'], 'before_id' => null], 409);
        self::assertSame($moved['revision'], $this->call('GET', '/api/boards/'.$board['id'])['revision']);
        $this->call('POST', '/api/boards/'.$board['id'].'/columns/'.$ids[0].'/move', ['revision' => $moved['revision'], 'before_id' => 'foreign-column'], 422);
        $last = $this->call('POST', '/api/boards/'.$board['id'].'/columns/'.$ids[2].'/move', ['revision' => $moved['revision'], 'before_id' => null]);
        self::assertSame($ids, array_column($last['columns'], 'id'));
        $this->call('POST', '/api/logout', []);
        $this->call('POST', '/api/login', ['email' => 'alice@example.com', 'password' => self::PASSWORD]);
        self::assertSame($ids, array_column($this->call('GET', '/api/boards/'.$board['id'])['columns'], 'id'));
    }
    public function testEmptyColumnDeletionNormalizesPositionsAndKeepsLastColumn(): void
    {
        $this->register(); $board = $this->board(); $ids = array_column($board['columns'], 'id');
        foreach ($ids as $id) { $this->call('DELETE', '/api/boards/'.$board['id'].'/columns/'.$id, ['revision' => $board['revision']], 422); }
        self::assertSame(['new','done','failed'], array_column($board['columns'], 'system_key'));
        self::assertSame(array_values(\App\Boards::SYSTEM_COLUMNS), array_column($board['columns'], 'title'));
        $board = $this->call('POST', '/api/boards/'.$board['id'].'/columns', ['title' => 'Нова'], 201);
        $custom = $board['columns'][3]['id'];
        $board = $this->call('POST', '/api/boards/'.$board['id'].'/columns/'.$custom.'/move', ['revision' => $board['revision'], 'before_id' => $ids[1]]);
        $board = $this->call('DELETE', '/api/boards/'.$board['id'].'/columns/'.$custom, ['revision' => $board['revision']]);
        self::assertSame($ids, array_column($board['columns'], 'id'));
        self::assertSame([0, 1, 2], array_map('intval', array_column($board['columns'], 'position')));
    }
    public function testColumnDeletionTransfersActiveAndArchivedTasksWithoutChangingReminders(): void
    {
        $board = $this->reminderTask(); $target = $board['columns'][0]['id']; $task = $board['tasks'][0];
        $board = $this->call('POST', '/api/boards/'.$board['id'].'/columns', ['title' => 'Додаткова'], 201); $source = $board['columns'][3]['id'];
        $board = $this->call('POST', '/api/tasks/'.$task['id'].'/move', ['version' => $task['version'], 'column_id' => $source]); $task = $board['tasks'][0];
        $board = $this->task($board, 'Архівне');
        $archived = array_values(array_filter($board['tasks'], fn ($t) => $t['id'] !== $task['id']))[0];
        $board = $this->call('POST', '/api/tasks/'.$archived['id'].'/move', ['version' => $archived['version'], 'column_id' => $source]);
        $archived = array_values(array_filter($board['tasks'], fn ($t) => $t['id'] !== $task['id']))[0];
        $board = $this->call('PATCH', '/api/tasks/'.$archived['id'], ['version' => $archived['version'], 'archived' => true]);
        $board = $this->call('POST', '/api/boards/'.$board['id'].'/tasks', ['title' => 'Вже в цільовій', 'column_id' => $target], 201);
        $this->call('DELETE', '/api/boards/'.$board['id'].'/columns/'.$source, ['revision' => $board['revision']], 422);
        $this->call('DELETE', '/api/boards/'.$board['id'].'/columns/'.$source, ['revision' => $board['revision'], 'target_column_id' => $source], 422);
        $db = new Database($_ENV['DATABASE_URL']); $events = $db->db->fetchFirstColumn('SELECT id FROM notification_delivery ORDER BY id');
        $moved = $this->call('DELETE', '/api/boards/'.$board['id'].'/columns/'.$source, ['revision' => $board['revision'], 'target_column_id' => $target]);
        self::assertCount(3, $moved['columns']); self::assertCount(3, $moved['tasks']);
        foreach ($moved['tasks'] as $t) { self::assertSame($target, $t['column_id']); }
        $active = array_values(array_filter($moved['tasks'], fn ($t) => $t['archived_at'] === null));
        self::assertSame('Вже в цільовій', $active[0]['title']);
        $transferred = array_values(array_filter($moved['tasks'], fn ($t) => $t['id'] === $task['id']))[0];
        self::assertSame($task['reminder'], $transferred['reminder']);
        self::assertSame($task['version'] + 1, $transferred['version']);
        self::assertSame($events, $db->db->fetchFirstColumn('SELECT id FROM notification_delivery ORDER BY id'));
        self::assertNotNull(array_values(array_filter($moved['tasks'], fn ($t) => $t['id'] === $archived['id']))[0]['archived_at']);
        $this->call('PATCH', '/api/tasks/'.$task['id'], ['version' => $task['version'], 'title' => 'Old editor'], 409);
    }
    public function testColumnMutationsEnforceOwnershipCsrfAndCurrentBoardRevision(): void
    {
        $this->register(); $alice = $this->board(); $column = $alice['columns'][0]['id'];
        $this->browser->request('DELETE', '/api/boards/'.$alice['id'].'/columns/'.$column, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['revision' => $alice['revision']]));
        self::assertResponseStatusCodeSame(403);
        $this->call('POST', '/api/boards/'.$alice['id'].'/columns/'.$column.'/move', ['before_id' => null], 422);
        $updated = $this->task($alice);
        $this->call('DELETE', '/api/boards/'.$alice['id'].'/columns/'.$column, ['revision' => $alice['revision'], 'target_column_id' => $alice['columns'][1]['id']], 409);
        self::assertSame($updated['revision'], $this->call('GET', '/api/boards/'.$alice['id'])['revision']);
        $this->call('POST', '/api/logout', []); $this->register('bob@example.com'); $bob = $this->board();
        $this->call('DELETE', '/api/boards/'.$alice['id'].'/columns/'.$column, ['revision' => $updated['revision']], 404);
        $this->call('POST', '/api/boards/'.$alice['id'].'/columns/'.$column.'/move', ['revision' => $updated['revision'], 'before_id' => null], 404);
        $this->call('POST', '/api/boards/'.$bob['id'].'/columns/'.$bob['columns'][0]['id'].'/move', ['revision' => $bob['revision'], 'before_id' => $column], 422);
        $this->call('DELETE', '/api/boards/'.$bob['id'].'/columns/'.$bob['columns'][0]['id'], ['revision' => $bob['revision'], 'target_column_id' => $column], 422);
    }
    public function testNewTaskSavesAllEditorFieldsAndReminderInOneRequest(): void
    {
        $this->register(); $board = $this->board(); $at = time() + 1800;
        $data = ['title' => 'Повна нова картка', 'description' => 'Деталі до першого збереження', 'column_id' => $board['columns'][0]['id'], 'priority' => 'high', 'due_at' => $at + 3600, 'checklist' => [['text' => 'Перший крок', 'checked' => false]], 'reminder' => ['at' => $at, 'telegram' => true, 'email' => true, 'repeat_minutes' => 0]];
        $created = $this->call('POST', '/api/boards/'.$board['id'].'/tasks', $data, 201);
        self::assertCount(1, $created['tasks']); $t = $created['tasks'][0];
        foreach (['title','description','column_id','priority','due_at','checklist','reminder'] as $key) { self::assertSame($data[$key], $t[$key]); }
        self::assertCount(2, $this->call('GET', '/api/tasks/'.$t['id'].'/reminder')['deliveries']);
    }
    public function testRepeatingReminderAdvancesBothChannelsSkipsMissedTicksAndStopsOnResult(): void
    {
        $board = $this->reminderTask(); $t = $board['tasks'][0]; $at = $t['reminder']['at'];
        $r = $t['reminder']; $r['repeat_minutes'] = 5;
        $board = $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'reminder' => $r]);
        $db = new Database($_ENV['DATABASE_URL']); $fake = new RecordingNotifications(); $worker = new \App\Reminders($db, $fake);
        self::assertSame(2, $worker->deliver(20, $at)['sent']);
        self::assertSame(0, $worker->deliver(20, $at)['sent']);
        $rows = $this->call('GET', '/api/tasks/'.$t['id'].'/reminder')['deliveries'];
        self::assertCount(2, $rows);
        foreach ($rows as $row) { self::assertSame($at + 300, (int) $row['scheduled_at']); self::assertSame(1, (int) $row['delivery_count']); }
        self::assertSame(2, $worker->deliver(20, $at + 300)['sent']);
        // A restart much later sends one occurrence per channel, then resumes in the future.
        self::assertSame(2, $worker->deliver(20, $at + 1900)['sent']);
        self::assertSame(0, $worker->deliver(20, $at + 1900)['sent']);
        self::assertSame($at + 2100, (int) $db->db->fetchOne("SELECT scheduled_at FROM notification_delivery WHERE state = 'pending' LIMIT 1"));
        $board = $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $board['tasks'][0]['version'], 'description' => 'Зміна тексту']);
        self::assertSame(2, (int) $db->db->fetchOne("SELECT COUNT(*) FROM notification_delivery WHERE state = 'pending'"));
        $this->call('POST', '/api/tasks/'.$t['id'].'/move', ['version' => $board['tasks'][0]['version'], 'column_id' => $board['columns'][1]['id']]);
        self::assertSame(0, $worker->deliver(20, $at + 2100)['sent']);
        self::assertSame(0, (int) $db->db->fetchOne("SELECT COUNT(*) FROM notification_delivery WHERE state = 'pending'"));
    }
    public function testRepeatIntervalsValidateAndArchiveCancelsTheNextOccurrence(): void
    {
        $board = $this->reminderTask(true, false); $t = $board['tasks'][0]; $r = $t['reminder'];
        foreach ([1,10,120,'5',null,-5] as $minutes) {
            $bad = $r; $bad['repeat_minutes'] = $minutes;
            $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'reminder' => $bad], 422);
        }
        foreach ([5,15,30,60] as $minutes) {
            $r['repeat_minutes'] = $minutes;
            $board = $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'reminder' => $r]); $t = $board['tasks'][0];
            self::assertSame($minutes, $t['reminder']['repeat_minutes']);
        }
        $db = new Database($_ENV['DATABASE_URL']); $worker = new \App\Reminders($db, new RecordingNotifications());
        self::assertSame(1, $worker->deliver(20, $r['at'])['sent']);
        $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'archived' => true]);
        self::assertSame(0, $worker->deliver(20, $r['at'] + 3600)['sent']);
    }
    private function taskCallback(string $data, int $id): array
    {
        return $this->bot(['callback_query' => ['id' => 'frog-'.++$this->botUpdateId, 'data' => $data, 'from' => ['id' => $id], 'message' => ['chat' => ['id' => $id, 'type' => 'private']]]]);
    }
    public function testRecurringRetryDoesNotAdvanceUntilSuccessAndResetsAttemptBudget(): void
    {
        $board = $this->reminderTask(true, false); $t = $board['tasks'][0]; $r = $t['reminder']; $r['repeat_minutes'] = 5;
        $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'reminder' => $r]);
        $db = new Database($_ENV['DATABASE_URL']); $fake = new RecordingNotifications(); $worker = new \App\Reminders($db, $fake);
        $fake->failure = new \App\DeliveryFailure('telegram_rate_limited', false, 360);
        self::assertSame(1, $worker->deliver(20, $r['at'])['failed']);
        self::assertSame($r['at'], (int) $db->db->fetchOne("SELECT scheduled_at FROM notification_delivery WHERE state = 'pending'"));
        self::assertSame(0, $worker->deliver(20, $r['at'] + 300)['sent']);
        $fake->failure = null;
        self::assertSame(1, $worker->deliver(20, $r['at'] + 360)['sent']);
        $row = $db->db->fetchAssociative("SELECT * FROM notification_delivery WHERE state = 'pending'");
        self::assertSame($r['at'] + 600, (int) $row['scheduled_at']); self::assertSame(0, (int) $row['attempts']);
        self::assertSame(1, $worker->deliver(20, $r['at'] + 600)['sent']);
    }
    public function testCallbackDuringSendCannotRearmCancelledRepeatingReminder(): void
    {
        $board = $this->reminderTask(true, false); $t = $board['tasks'][0]; $r = $t['reminder']; $r['repeat_minutes'] = 5;
        $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'reminder' => $r]);
        $db = new Database($_ENV['DATABASE_URL']); $fake = new RecordingNotifications(); $worker = new \App\Reminders($db, $fake);
        $worker->deliver(20, $r['at']); $delivery = $fake->messages[0][0];
        $fake->onSend = function () use ($delivery) { self::assertSame('sendMessage', $this->taskCallback('frog:done:'.$delivery['id'], (int) $delivery['recipient'])['method']); };
        $worker->deliver(20, $r['at'] + 300);
        self::assertSame(0, (int) $db->db->fetchOne("SELECT COUNT(*) FROM notification_delivery WHERE state IN ('pending','sending')"));
        self::assertSame(0, $worker->deliver(20, $r['at'] + 600)['sent']);
    }
    public function testTelegramTaskButtonsRequireOwnerDeliveredReminderAndAreIdempotent(): void
    {
        $board = $this->reminderTask(true, false); $t = $board['tasks'][0]; $db = new Database($_ENV['DATABASE_URL']);
        $delivery = $db->db->fetchAssociative('SELECT * FROM notification_delivery'); $telegram = (int) $delivery['recipient'];
        $data = 'frog:done:'.$delivery['id'];
        self::assertSame('answerCallbackQuery', $this->taskCallback($data, $telegram)['method']);
        $worker = new \App\Reminders($db, new RecordingNotifications()); $worker->deliver(20, $t['reminder']['at']);
        self::assertSame('answerCallbackQuery', $this->taskCallback($data, $telegram + 1)['method']);
        // Display labels are editable; role identity is stable.
        $this->call('PATCH', '/api/boards/'.$board['id'].'/columns/'.$board['columns'][1]['id'], ['title' => 'Мій результат']);
        $reply = $this->taskCallback($data, $telegram);
        self::assertSame('sendMessage', $reply['method']); self::assertStringContainsString("Жабу З'їджено", $reply['text']);
        self::assertArrayNotHasKey('_answer_callback', $reply);
        $fresh = $this->call('GET', '/api/boards/'.$board['id']);
        self::assertSame($board['columns'][1]['id'], $fresh['tasks'][0]['column_id']);
        self::assertGreaterThan($t['version'], $fresh['tasks'][0]['version']);
        self::assertSame('answerCallbackQuery', $this->taskCallback('frog:failed:'.$delivery['id'], $telegram)['method']);
        self::assertSame($fresh['tasks'][0]['version'], $this->call('GET', '/api/boards/'.$board['id'])['tasks'][0]['version']);
    }
    public function testTelegramFailureShowsFatFrogAndCancelsRepeatsAndOldButtonsStayInactive(): void
    {
        $board = $this->reminderTask(true, false); $t = $board['tasks'][0]; $r = $t['reminder']; $r['repeat_minutes'] = 15;
        $board = $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'reminder' => $r]);
        $db = new Database($_ENV['DATABASE_URL']); $fake = new RecordingNotifications(); $worker = new \App\Reminders($db, $fake); $worker->deliver(20, $r['at']);
        $delivery = $fake->messages[0][0]; $telegram = (int) $delivery['recipient'];
        $reply = $this->taskCallback('frog:failed:'.$delivery['id'], $telegram);
        self::assertSame('sendPhoto', $reply['method']); self::assertStringEndsWith('/assets/fat-frog.png', $reply['photo']);
        self::assertStringContainsString('Занадто Жирна Жаба', $reply['caption']);
        $fresh = $this->call('GET', '/api/boards/'.$board['id']);
        self::assertSame($board['columns'][2]['id'], $fresh['tasks'][0]['column_id']);
        self::assertSame(0, $worker->deliver(20, $r['at'] + 900)['sent']);
        $fresh = $this->call('POST', '/api/tasks/'.$t['id'].'/move', ['version' => $fresh['tasks'][0]['version'], 'column_id' => $board['columns'][0]['id']]);
        self::assertSame('answerCallbackQuery', $this->taskCallback('frog:done:'.$delivery['id'], $telegram)['method']);
        self::assertSame($board['columns'][0]['id'], $this->call('GET', '/api/boards/'.$board['id'])['tasks'][0]['column_id']);
    }
    public function testSystemColumnBackfillPreservesLegacyTasksCustomColumnsAndRunsIdempotently(): void
    {
        $board = $this->reminderTask(); $db = new Database($_ENV['DATABASE_URL']); $ids = array_column($board['columns'], 'id');
        $db->db->executeStatement('UPDATE board_column SET system_key = NULL');
        foreach (['До роботи','Готово','У роботі'] as $i => $title) { $db->db->update('board_column', ['title' => $title], ['id' => $ids[$i]]); }
        $file = dirname(__DIR__).'/migrations/005_backfill_system_columns.php';
        \App\Migrations::apply($db->db, $file); \App\Migrations::apply($db->db, $file);
        $fresh = $this->call('GET', '/api/boards/'.$board['id']);
        self::assertCount(4, $fresh['columns']); self::assertCount(1, $fresh['tasks']);
        self::assertSame($board['tasks'][0]['id'], $fresh['tasks'][0]['id']);
        self::assertSame($ids[0], $fresh['tasks'][0]['column_id']);
        self::assertSame('У роботі', $fresh['columns'][2]['title']); self::assertNull($fresh['columns'][2]['system_key']);
        self::assertSame(3, (int) $db->db->fetchOne('SELECT COUNT(*) FROM board_column WHERE system_key IS NOT NULL'));
        foreach ($fresh['columns'] as $c) { if ($c['system_key'] !== null) { $this->call('DELETE', '/api/boards/'.$board['id'].'/columns/'.$c['id'], ['revision' => $fresh['revision']], 422); } }
    }
    private function reminderTask(bool $telegram = true, bool $email = true): array
    {
        $this->register(); $board = $this->board();
        return $this->call('POST', '/api/boards/'.$board['id'].'/tasks', ['title' => 'Піти в душ', 'column_id' => $board['columns'][0]['id'], 'reminder' => ['at' => time() + 600, 'telegram' => $telegram, 'email' => $email]], 201);
    }
    private function monthlyTask(): array
    {
        $this->register(); $board = $this->board();
        $at = (new \DateTimeImmutable('2031-01-31 09:00', new \DateTimeZone('Europe/Warsaw')))->getTimestamp();
        return $this->call('POST', '/api/boards/'.$board['id'].'/tasks', ['title' => 'Передати показники', 'description' => 'Вода й електрика', 'column_id' => $board['columns'][0]['id'], 'due_at' => $at, 'checklist' => [['text' => 'Записати воду', 'checked' => true]], 'reminder' => ['at' => $at - 900, 'telegram' => true, 'email' => true], 'recurrence' => ['frequency' => 'monthly']], 201);
    }
    public function testCalendarCreatesIndependentMonthlyCardWithoutWaitingForPreviousResult(): void
    {
        $board = $this->monthlyTask(); $first = $board['tasks'][0]; $r = $first['recurrence'];
        $db = new Database($_ENV['DATABASE_URL']); $fake = new RecordingNotifications(); $reminders = new \App\Reminders($db, $fake); $series = new \App\TaskSeries($db, new \App\Boards($db), $reminders);
        $reminders->deliver(20, $first['reminder']['at']);
        self::assertSame(0, $series->generate(20, $r['appears_at'] - 1));
        self::assertSame(1, $series->generate(20, $r['appears_at']));
        self::assertSame(0, $series->generate(20, $r['appears_at']));
        $fresh = $this->call('GET', '/api/boards/'.$board['id']); self::assertCount(2, $fresh['tasks']);
        $next = array_values(array_filter($fresh['tasks'], fn ($t) => $t['id'] !== $first['id']))[0];
        self::assertSame($r['next_at'], $next['due_at']); self::assertSame($first['title'], $next['title']);
        self::assertSame($first['description'], $next['description']); self::assertFalse($next['checklist'][0]['checked']);
        self::assertSame($board['columns'][0]['id'], $next['column_id']);
        self::assertSame($next['due_at'] - 900, $next['reminder']['at']);
        self::assertSame(2, $reminders->deliver(20, $r['appears_at'])['sent']);
        self::assertSame($board['columns'][0]['id'], array_values(array_filter($fresh['tasks'], fn ($t) => $t['id'] === $first['id']))[0]['column_id']);
        self::assertSame('2031-03-31', (new \DateTimeImmutable('@'.$next['recurrence']['next_at']))->setTimezone(new \DateTimeZone('Europe/Warsaw'))->format('Y-m-d'));
    }
    public function testTaskResultAndArchiveDoNotStopCalendarButExplicitStopDoes(): void
    {
        $board = $this->monthlyTask(); $t = $board['tasks'][0];
        $board = $this->call('POST', '/api/tasks/'.$t['id'].'/move', ['version' => $t['version'], 'column_id' => $board['columns'][1]['id']]);
        $t = $board['tasks'][0]; self::assertSame('monthly', $t['recurrence']['frequency']);
        $board = $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'archived' => true]); $t = $board['tasks'][0];
        self::assertSame('monthly', $t['recurrence']['frequency']);
        $board = $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'recurrence' => ['frequency' => 'none', 'version' => $t['recurrence']['version']]]);
        self::assertSame('none', $board['tasks'][0]['recurrence']['frequency']);
        $db = new Database($_ENV['DATABASE_URL']); $series = new \App\TaskSeries($db, new \App\Boards($db), new \App\Reminders($db, new RecordingNotifications()));
        self::assertSame(0, $series->generate(20, $t['recurrence']['next_at']));
        self::assertCount(1, $this->call('GET', '/api/boards/'.$board['id'])['tasks']);
    }
    public function testSeriesTemplateEditsAreExplicitAndStaleSeriesVersionRollsBackTask(): void
    {
        $board = $this->monthlyTask(); $t = $board['tasks'][0]; $r = $t['recurrence'];
        $board = $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'title' => 'Лише ця картка', 'recurrence' => ['frequency' => 'monthly', 'version' => $r['version']]]); $t = $board['tasks'][0];
        $db = new Database($_ENV['DATABASE_URL']);
        self::assertSame('Передати показники', json_decode($db->db->fetchOne('SELECT template_json FROM task_series'), true)['title']);
        $board = $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'title' => 'Для наступних місяців', 'recurrence' => ['frequency' => 'monthly', 'version' => $r['version'], 'update_template' => true]]); $t = $board['tasks'][0];
        self::assertSame('Для наступних місяців', json_decode($db->db->fetchOne('SELECT template_json FROM task_series'), true)['title']);
        $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'title' => 'Застарілий шаблон', 'recurrence' => ['frequency' => 'none', 'version' => $r['version']]], 409);
        self::assertSame('Для наступних місяців', $this->call('GET', '/api/boards/'.$board['id'])['tasks'][0]['title']);
        $this->call('POST', '/api/boards/'.$board['id'].'/tasks', ['title' => 'Без дати', 'column_id' => $board['columns'][0]['id'], 'recurrence' => ['frequency' => 'monthly']], 422);
        self::assertCount(1, $this->call('GET', '/api/boards/'.$board['id'])['tasks']);
    }
    public function testMissedCalendarHistoryIsBoundedAndDoesNotSendOldReminders(): void
    {
        $board = $this->monthlyTask(); $t = $board['tasks'][0]; $db = new Database($_ENV['DATABASE_URL']);
        $reminders = new \App\Reminders($db, new RecordingNotifications()); $series = new \App\TaskSeries($db, new \App\Boards($db), $reminders);
        $reminders->deliver(20, $t['reminder']['at']);
        $now = (new \DateTimeImmutable('2031-05-03', new \DateTimeZone('Europe/Warsaw')))->getTimestamp();
        self::assertSame(2, $series->generate(2, $now)); self::assertSame(1, $series->generate(2, $now));
        self::assertCount(4, $this->call('GET', '/api/boards/'.$board['id'])['tasks']);
        self::assertSame(0, (int) $db->db->fetchOne("SELECT COUNT(*) FROM notification_delivery WHERE state IN ('pending','sending')"));
    }
    private function deliveredEmail(): array
    {
        $board = $this->reminderTask(false, true); $db = new Database($_ENV['DATABASE_URL']);
        (new \App\Reminders($db, new RecordingNotifications()))->deliver(20, $board['tasks'][0]['reminder']['at']);
        $delivery = $db->db->fetchAssociative('SELECT * FROM notification_delivery');
        $links = static::getContainer()->get(\App\EmailActions::class);
        $url = $links->link($delivery, 'done'); parse_str(parse_url($url, PHP_URL_FRAGMENT), $fragment);
        return [$board, $delivery, $fragment['email-result']];
    }
    public function testEmailLinkPreviewIsReadOnlyAndAnonymousConfirmationIsSingleUse(): void
    {
        [$board,$delivery,$token] = $this->deliveredEmail(); $t = $board['tasks'][0];
        $this->call('POST', '/api/logout', []);
        $preview = $this->call('POST', '/api/email-actions/preview', ['token' => $token]); self::assertSame($t['title'], $preview['title']);
        $db = new Database($_ENV['DATABASE_URL']); self::assertSame($t['column_id'], $db->db->fetchOne('SELECT column_id FROM task WHERE id = ?', [$t['id']]));
        $this->browser->request('GET', '/api/email-actions/confirm?token='.$token); self::assertResponseStatusCodeSame(405);
        $reply = $this->call('POST', '/api/email-actions/confirm', ['token' => $token]); self::assertSame('done', $reply['action']);
        self::assertSame('done', $db->db->fetchOne('SELECT c.system_key FROM task t JOIN board_column c ON c.id = t.column_id WHERE t.id = ?', [$t['id']]));
        $this->call('POST', '/api/email-actions/confirm', ['token' => $token], 410);
        self::assertNull($this->call('GET', '/api/session')['user']);
    }
    public function testEmailActionRejectsTamperingExpiryCsrfAndChangedRecipient(): void
    {
        [$board,$delivery,$token] = $this->deliveredEmail();
        $this->call('POST', '/api/email-actions/preview', ['token' => str_replace('.done.', '.failed.', $token)], 410);
        $links = static::getContainer()->get(\App\EmailActions::class);
        parse_str(parse_url($links->link($delivery, 'done', time() - 604801), PHP_URL_FRAGMENT), $expired);
        $this->call('POST', '/api/email-actions/confirm', ['token' => $expired['email-result']], 410);
        $this->browser->request('POST', '/api/email-actions/confirm', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['token' => $token])); self::assertResponseStatusCodeSame(403);
        $db = new Database($_ENV['DATABASE_URL']); $db->db->executeStatement('UPDATE app_user SET email = ?', ['other@example.test']);
        $this->call('POST', '/api/email-actions/confirm', ['token' => $token], 410);
        self::assertSame($board['columns'][0]['id'], $db->db->fetchOne('SELECT column_id FROM task'));
    }
    public function testEmailFailureStopsBothChannelsAndDoesNotStopCalendarSeries(): void
    {
        $board = $this->monthlyTask(); $t = $board['tasks'][0]; $db = new Database($_ENV['DATABASE_URL']);
        (new \App\Reminders($db, new RecordingNotifications()))->deliver(20, $t['reminder']['at']);
        $delivery = $db->db->fetchAssociative("SELECT * FROM notification_delivery WHERE channel = 'email'");
        parse_str(parse_url(static::getContainer()->get(\App\EmailActions::class)->link($delivery, 'failed'), PHP_URL_FRAGMENT), $fragment);
        $result = $this->call('POST', '/api/email-actions/confirm', ['token' => $fragment['email-result']]); self::assertSame('failed', $result['action']);
        $fresh = $this->call('GET', '/api/boards/'.$board['id']); self::assertSame($board['columns'][2]['id'], $fresh['tasks'][0]['column_id']); self::assertSame('monthly', $fresh['tasks'][0]['recurrence']['frequency']);
        $series = new \App\TaskSeries($db, new \App\Boards($db), new \App\Reminders($db, new RecordingNotifications()));
        self::assertSame(1, $series->generate(20, $t['recurrence']['appears_at']));
    }
    public function testBrandedEmailHasInlineFrogHtmlTextActionsAndEscapesUserContent(): void
    {
        [$board,$delivery,$token] = $this->deliveredEmail();
        $template = static::getContainer()->get(\App\MailTemplate::class); $frogs = static::getContainer()->get(\App\FrogAssets::class);
        $html = $template->render('<script>назва</script>', '<img src=x onerror=alert(1)>', [['label' => "Жабу З'їджено", 'url' => 'https://planner.example.test/#email-result='.$token, 'primary' => true]], ['resultActions' => true]);
        self::assertStringNotContainsString('<script>назва</script>', $html); self::assertStringContainsString('&lt;img', $html);
        self::assertStringContainsString('Zakon Text', $html); self::assertStringContainsString('#087f60', $html); self::assertStringContainsString('Georgia', $html);
        $mail = new \App\MailOutbox(new Database($_ENV['DATABASE_URL']), 'https://planner.example.test', 'planner@example.test', 'null://null', 'test', dirname(__DIR__), $template, $frogs);
        $id = Database::id();
        try {
            $mail->sendText($id, 'alice@example.test', 'Тест шаблону', 'Plain text alternative', $html);
            $raw = file_get_contents(dirname(__DIR__).'/var/mail/'.$id.'.eml');
            self::assertStringContainsString('multipart/alternative', $raw); self::assertStringContainsString('multipart/related', $raw); self::assertStringContainsString('Content-ID:', $raw); self::assertStringContainsString('Content-Type: image/png', $raw);
            self::assertStringContainsString('Plain text alternative', $raw);
            self::assertCount(7, $frogs->all());
            foreach ($frogs->all() as $asset) { self::assertFileExists(dirname(__DIR__).'/public'.$asset['path']); }
        } finally { foreach (['txt','html','eml'] as $ext) { @unlink(dirname(__DIR__).'/var/mail/'.$id.'.'.$ext); } }
        $this->browser->request('GET', '/frogs'); self::assertResponseIsSuccessful(); self::assertStringContainsString('purple-coffee-right', $this->browser->getResponse()->getContent());
    }
    public function testReminderSendsBothChannelsOnceAndContentEditsDoNotResend(): void
    {
        $board = $this->reminderTask(); $task = $board['tasks'][0];
        $database = new Database($_ENV['DATABASE_URL']); $fake = new RecordingNotifications(); $worker = new \App\Reminders($database, $fake);
        self::assertSame(['sent' => 0, 'failed' => 0, 'cancelled' => 0], $worker->deliver(20, $task['reminder']['at'] - 1));
        $updated = $this->call('PATCH', '/api/tasks/'.$task['id'], ['version' => $task['version'], 'title' => 'Підготуватися до сну', 'reminder' => $task['reminder']]);
        self::assertSame(2, $worker->deliver(20, $task['reminder']['at'])['sent']);
        self::assertCount(2, $fake->messages);
        self::assertSame('Підготуватися до сну', $fake->messages[0][1]['title']);
        $this->call('PATCH', '/api/tasks/'.$task['id'], ['version' => $updated['tasks'][0]['version'], 'description' => 'Новий опис', 'reminder' => $task['reminder']]);
        self::assertSame(0, $worker->deliver(20, $task['reminder']['at'] + 10)['sent']);
        self::assertCount(2, $this->call('GET', '/api/tasks/'.$task['id'].'/reminder')['deliveries']);
    }
    public function testReminderChangesAndArchiveCancelOldDeliveries(): void
    {
        $board = $this->reminderTask(); $t = $board['tasks'][0]; $at = $t['reminder']['at'];
        $database = new Database($_ENV['DATABASE_URL']); $fake = new RecordingNotifications(); $worker = new \App\Reminders($database, $fake);
        $board = $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'reminder' => ['at' => $at + 600, 'telegram' => false, 'email' => true]]);
        self::assertSame(2, (int) $database->db->fetchOne("SELECT COUNT(*) FROM notification_delivery WHERE state = 'cancelled'"));
        self::assertSame(0, $worker->deliver(20, $at)['sent']);
        $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $board['tasks'][0]['version'], 'archived' => true]);
        self::assertSame(0, $worker->deliver(20, $at + 1200)['sent']);
        self::assertSame(0, (int) $database->db->fetchOne("SELECT COUNT(*) FROM notification_delivery WHERE state = 'pending'"));
    }
    public function testReminderOwnershipAndInvalidTimeAreRejected(): void
    {
        $board = $this->reminderTask(); $t = $board['tasks'][0];
        $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'reminder' => ['at' => time() - 10, 'telegram' => true, 'email' => false]], 422);
        $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'reminder' => ['at' => null, 'telegram' => 'yes', 'email' => false]], 422);
        $this->call('POST', '/api/logout', []); $this->register('bob@example.com'); $this->board();
        $this->call('GET', '/api/tasks/'.$t['id'].'/reminder', null, 404);
    }
    public function testPausedAndChangedRecipientNeverReceiveQueuedMessages(): void
    {
        $board = $this->reminderTask(); $t = $board['tasks'][0];
        $database = new Database($_ENV['DATABASE_URL']); $fake = new RecordingNotifications(); $worker = new \App\Reminders($database, $fake);
        $this->call('PATCH', '/api/notification-settings', ['telegramPaused' => true, 'emailPaused' => false]);
        $database->db->executeStatement('UPDATE app_user SET email = ?', ['different@example.com']);
        self::assertSame(2, $worker->deliver(20, $t['reminder']['at'])['cancelled']);
        self::assertCount(0, $fake->messages);
        $this->call('PATCH', '/api/tasks/'.$t['id'], ['version' => $t['version'], 'reminder' => ['at' => time() + 1800, 'telegram' => true, 'email' => false]], 422);
    }
    public function testReminderRetryHonorsRateLimitAndBlockedBotPausesChannel(): void
    {
        $board = $this->reminderTask(true, false); $t = $board['tasks'][0]; $at = $t['reminder']['at'];
        $database = new Database($_ENV['DATABASE_URL']); $fake = new RecordingNotifications(); $worker = new \App\Reminders($database, $fake);
        $fake->failure = new \App\DeliveryFailure('telegram_rate_limited', false, 300);
        self::assertSame(1, $worker->deliver(20, $at)['failed']);
        self::assertSame(0, $worker->deliver(20, $at + 299)['failed']);
        self::assertSame($at + 300, (int) $database->db->fetchOne('SELECT next_attempt_at FROM notification_delivery'));
        $fake->failure = new \App\DeliveryFailure('telegram_blocked', true);
        self::assertSame(1, $worker->deliver(20, $at + 300)['failed']);
        self::assertTrue($this->call('GET', '/api/notification-settings')['telegramPaused']);
        self::assertSame('failed', $database->db->fetchOne('SELECT state FROM notification_delivery'));
        $fake->failure = null;
        self::assertSame(0, $worker->deliver(20, $at + 1000)['sent']);
    }
    public function testReminderLeasePreventsParallelClaimAndRecoversExhaustedWork(): void
    {
        $board = $this->reminderTask(true, false); $at = $board['tasks'][0]['reminder']['at'];
        $database = new Database($_ENV['DATABASE_URL']); $fake = new RecordingNotifications(); $worker = new \App\Reminders($database, $fake);
        $database->db->executeStatement("UPDATE notification_delivery SET state = 'sending', lease_until = ?, attempts = 1", [$at + 120]);
        self::assertSame(0, $worker->deliver(20, $at)['sent']);
        $fake->onSend = function () use ($worker, $at) { self::assertSame(0, $worker->deliver(20, $at + 121)['sent']); };
        self::assertSame(1, $worker->deliver(20, $at + 121)['sent']);
        $database->db->executeStatement("UPDATE notification_delivery SET state = 'sending', lease_until = ?, attempts = 8", [$at]);
        $worker->deliver(20, $at + 121);
        self::assertSame('failed', $database->db->fetchOne('SELECT state FROM notification_delivery'));
    }
    public function testResumingChannelCancelsRemindersMissedDuringPause(): void
    {
        $board = $this->reminderTask(true, false); $t = $board['tasks'][0];
        $this->call('PATCH', '/api/notification-settings', ['telegramPaused' => true, 'emailPaused' => false]);
        $database = new Database($_ENV['DATABASE_URL']);
        // Simulate the deadline passing while no worker was running.
        $database->db->executeStatement('UPDATE notification_delivery SET scheduled_at = ?, next_attempt_at = ?', [time() - 10, time() - 10]);
        $database->db->executeStatement('UPDATE task SET remind_at = ?', [time() - 10]);
        $this->call('PATCH', '/api/notification-settings', ['telegramPaused' => false, 'emailPaused' => false]);
        self::assertSame('cancelled', $database->db->fetchOne('SELECT state FROM notification_delivery'));
        $fake = new RecordingNotifications();
        self::assertSame(0, (new \App\Reminders($database, $fake))->deliver()['sent']);
    }
    public function testDevelopmentSenderBuildsDeepLinksWithoutExternalDelivery(): void
    {
        $mail = new \App\MailOutbox(new Database($_ENV['DATABASE_URL']), 'https://planner.example.test', 'planner@example.test', 'null://null', 'test', dirname(__DIR__), static::getContainer()->get(\App\MailTemplate::class), static::getContainer()->get(\App\FrogAssets::class));
        $sender = new \App\NotificationSender($mail, self::BOT, 'planner_test_bot', '', 'https://planner.example.test', 'test', dirname(__DIR__), static::getContainer()->get(\App\EmailActions::class), static::getContainer()->get(\App\MailTemplate::class));
        $id = Database::id();
        $delivery = ['id' => $id, 'channel' => 'telegram', 'recipient' => '1234567', 'scheduled_at' => 1796641200, 'reminder_revision' => 1];
        $task = ['id' => Database::id(), 'title' => 'Піти в душ', 'board_title' => 'Вечір', 'description' => 'Потім чайочок.', 'timezone' => 'Europe/Warsaw'];
        try {
            $sender->send($delivery, $task);
            $payload = json_decode(file_get_contents(dirname(__DIR__).'/var/notifications/'.$id.'.json'), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('1234567', $payload['chat_id']);
            self::assertStringContainsString('Піти в душ', $payload['text']);
            self::assertSame('https://t.me/planner_test_bot?startapp=task_'.$task['id'], $payload['reply_markup']['inline_keyboard'][0][0]['url']);
            $delivery['channel'] = 'email'; $delivery['recipient'] = 'alice@example.test';
            $sender->send($delivery, $task);
            self::assertStringContainsString('https://planner.example.test/#task='.$task['id'], file_get_contents(dirname(__DIR__).'/var/mail/'.$id.'.txt'));
        } finally {
            @unlink(dirname(__DIR__).'/var/notifications/'.$id.'.json');
            @unlink(dirname(__DIR__).'/var/mail/'.$id.'.txt');
        }
    }
}
final class RecordingNotifications implements \App\NotificationTransport
{
    public array $messages = [];
    public ?\App\DeliveryFailure $failure = null;
    public ?\Closure $onSend = null;
    public function send(array $delivery, array $context): void
    {
        if ($this->onSend) { ($this->onSend)(); }
        if ($this->failure) { throw $this->failure; }
        $this->messages[] = [$delivery, $context];
    }
}
