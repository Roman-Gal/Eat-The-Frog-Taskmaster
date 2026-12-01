<?php
namespace App\Command;
use App\MailOutbox;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
#[AsCommand(name: 'app:mail:deliver', description: 'Deliver at most 20 queued messages with retry and lease')]
final class MailCommand extends Command
{
    public function __construct(private MailOutbox $outbox) { parent::__construct(); }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $result = $this->outbox->deliver();
        $output->writeln('Delivered: '.$result['delivered'].'; failed: '.$result['failed']);
        return $result['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
