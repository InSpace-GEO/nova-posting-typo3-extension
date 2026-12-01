<?php

declare(strict_types=1);

namespace InSpace\NovaPublishing\Command;

use InSpace\NovaPublishing\Connection\ConnectionRepository;
use InSpace\NovaPublishing\Delivery\DeliveryRunner;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Core\Bootstrap;

/**
 * Run every minute via Scheduler → "Execute console commands" → nova:deliveries:run
 * (the local demo's worker container runs it every 5 seconds).
 */
final class RunDeliveriesCommand extends Command
{
    public function __construct(
        private readonly ConnectionRepository $connections,
        private readonly DeliveryRunner $runner,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('discover', null, InputOption::VALUE_NONE, 'Read the delivery feed even without a pending wake.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        Bootstrap::initializeBackendAuthentication();
        foreach ($this->connections->findAll() as $connection) {
            foreach ($this->runner->run($connection, (bool)$input->getOption('discover')) as $line) {
                $output->writeln(sprintf('[%s] %s', $connection->typo3Site, $line));
            }
        }
        return Command::SUCCESS;
    }
}
