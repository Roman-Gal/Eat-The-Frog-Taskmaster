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
            foreach (['mail_outbox', 'rate_limit', 'telegram_link', 'external_identity', 'access_token', 'auth_token', 'task', 'board_column', 'board', 'workspace', 'app_user'] as $table) {
                $db->executeStatement('DROP TABLE IF EXISTS '.$table.' CASCADE');
            }
        }
        foreach (explode(';', file_get_contents(dirname(__DIR__).'/migrations/001_initial.sql')) as $sql) { if (trim($sql)) $db->executeStatement($sql); }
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
    private function board(): array { return $this->call('POST', '/api/boards', ['title' => 'Моя дошка'], 201); }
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
        $init = $this->signed(1234567, $query['startapp']);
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
        $this->call('GET', '/api/boards');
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
        $this->call('POST', '/api/telegram/link/claim', ['initData' => $this->signed(1234567, $query['startapp'])]);
        $this->call('POST', '/api/telegram/link/confirm', []);
        $this->call('POST', '/api/logout', []); $this->register('bob@example.com'); $this->verify();
        $link = $this->call('POST', '/api/telegram/link', ['password' => self::PASSWORD]);
        parse_str(parse_url($link['url'], PHP_URL_QUERY), $query);
        $this->call('POST', '/api/telegram/link/claim', ['initData' => $this->signed(1234567, $query['startapp'])], 409);
        static::getContainer()->get(Database::class)->db->executeStatement('UPDATE telegram_link SET expires_at = 1 WHERE consumed_at IS NULL');
        $this->call('POST', '/api/telegram/link/claim', ['initData' => $this->signed(7654321, $query['startapp'])], 410);
        $this->call('POST', '/api/telegram/link/confirm', [], 410);
    }
    public function testMailOutboxRetriesAndDoesNotRedeliverCompletedMail(): void
    {
        $this->register();
        $database = static::getContainer()->get(Database::class);
        $id = $database->db->fetchOne('SELECT id FROM mail_outbox');
        $bad = new \App\MailOutbox($database, 'http://localhost', 'planner@example.test', 'unsupported://invalid', 'test', dirname(__DIR__));
        self::assertSame(['delivered' => 0, 'failed' => 1], $bad->deliver());
        $row = $database->db->fetchAssociative('SELECT * FROM mail_outbox WHERE id = ?', [$id]);
        self::assertSame(1, (int) $row['attempts']);
        self::assertGreaterThan(time(), (int) $row['available_at']);
        self::assertSame(['delivered' => 0, 'failed' => 0], $bad->deliver());
        $database->db->update('mail_outbox', ['available_at' => time() - 1], ['id' => $id]);
        $local = new \App\MailOutbox($database, 'http://localhost', 'planner@example.test', 'null://null', 'test', dirname(__DIR__));
        try {
            self::assertSame(['delivered' => 1, 'failed' => 0], $local->deliver());
            self::assertSame(['delivered' => 0, 'failed' => 0], $local->deliver());
            self::assertSame('[delivered]', $database->db->fetchOne('SELECT body FROM mail_outbox WHERE id = ?', [$id]));
            self::assertFileExists(dirname(__DIR__).'/var/mail/'.$id.'.txt');
        } finally { @unlink(dirname(__DIR__).'/var/mail/'.$id.'.txt'); }
    }
}
