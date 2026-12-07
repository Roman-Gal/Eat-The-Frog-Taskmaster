<?php
namespace App\Command;
use App\{Database, Migrations};
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
#[AsCommand(name: 'app:migrate', description: 'Apply versioned migrations to this planner database only')]
final class MigrateCommand extends Command
{
    public function __construct(private Database $database) { parent::__construct(); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $db = $this->database->db;
        $db->executeStatement('CREATE TABLE IF NOT EXISTS schema_version (name VARCHAR(100) PRIMARY KEY)');
        foreach (Migrations::files() as $file) {
            if ($db->fetchOne('SELECT name FROM schema_version WHERE name = ?', [basename($file)])) { continue; }
            $db->transactional(function () use ($db, $file) {
                Migrations::apply($db, $file);
                $db->insert('schema_version', ['name' => basename($file)]);
            });
            $output->writeln('Applied '.basename($file));
        }
        return Command::SUCCESS;
    }
}
