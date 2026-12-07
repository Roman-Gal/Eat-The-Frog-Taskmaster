<?php
namespace App\Command;
use App\Reminders;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
#[AsCommand(name: 'app:notify:deliver', description: 'Deliver due task reminders with retry and lease')]
final class NotifyCommand extends Command
{
    public function __construct(private Reminders $reminders, private \App\TaskSeries $series) { parent::__construct(); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $created = $this->series->generate();
        $output->writeln('Calendar tasks created: '.$created);
        $result = $this->reminders->deliver();
        $output->writeln('Sent: '.$result['sent'].'; failed: '.$result['failed'].'; cancelled: '.$result['cancelled']);
        return $result['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
