<?php
namespace App\Command;
use App\Database;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
#[AsCommand(name: 'app:check', description: 'Read-only production configuration and database readiness check')]
final class CheckCommand extends Command
{
    public function __construct(private Database $database) { parent::__construct(); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $env = array_merge($_ENV, $_SERVER);
        $checks = [
            'APP_ENV=prod' => ($env['APP_ENV'] ?? '') === 'prod',
            'APP_DEBUG=0' => ($env['APP_DEBUG'] ?? '') === '0',
            'Unique production APP_SECRET' => strlen($env['APP_SECRET'] ?? '') >= 32 && !str_contains($env['APP_SECRET'] ?? '', 'local-development') && !str_contains($env['APP_SECRET'] ?? '', 'REPLACE_'),
            'HTTPS APP_URL' => str_starts_with($env['APP_URL'] ?? '', 'https://') && !str_contains($env['APP_URL'] ?? '', 'YOUR_'),
            'Dedicated PostgreSQL configured' => ($this->database->db->getParams()['driver'] ?? '') === 'pdo_pgsql',
            'SMTP transport configured' => preg_match('/^(smtp|smtps):\/\//', $env['MAILER_DSN'] ?? '') === 1,
            'Valid sender email' => (bool) filter_var($env['MAIL_FROM'] ?? '', FILTER_VALIDATE_EMAIL),
            '64-bit PHP' => PHP_INT_SIZE >= 8,
        ];
        try {
            $versions = $this->database->db->fetchFirstColumn('SELECT name FROM schema_version');
            $checks['All migrations applied'] = !array_diff(array_map('basename', glob(dirname(__DIR__, 2).'/migrations/*.sql')), $versions);
        } catch (\Throwable) { $checks['All migrations applied'] = false; }
        if (($env['TELEGRAM_BOT_TOKEN'] ?? '') !== '') {
            $checks['Telegram bot settings complete'] = preg_match('/^\d+:[A-Za-z0-9_-]+$/', $env['TELEGRAM_BOT_TOKEN']) === 1 && preg_match('/^[A-Za-z0-9_]{5,32}$/', $env['TELEGRAM_BOT_USERNAME'] ?? '') === 1 && (($env['TELEGRAM_APP_NAME'] ?? '') === '' || preg_match('/^[A-Za-z0-9_]+$/', $env['TELEGRAM_APP_NAME']) === 1);
        } else { $output->writeln('Telegram: not configured; web planner can run independently.'); }
        foreach ($checks as $name => $ok) { $output->writeln(($ok ? 'OK   ' : 'FAIL ').$name); }
        return in_array(false, $checks, true) ? Command::FAILURE : Command::SUCCESS;
    }
}
