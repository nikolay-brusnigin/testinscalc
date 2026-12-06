<?php

declare(strict_types=1);

namespace App\Command;

use App\ExchangeRate\ExchangeRateUpdater;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Lock\LockFactory;

/** Обновляет курсы валют с защитой от параллельного запуска. */
#[AsCommand(
    name: 'app:exchange-rates:refresh',
    description: 'Fetch exchange rates and save them in Redis.',
)]
final class RefreshExchangeRatesCommand extends Command
{
    /** Принимает сервис обновления и фабрику блокировок. */
    public function __construct(
        private readonly ExchangeRateUpdater $updater,
        private readonly LockFactory $lockFactory,
    ) {
        parent::__construct();
    }

    /** Обновляет курсы или пропускает запуск при занятой блокировке. */
    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $io = new SymfonyStyle($input, $output);

        $lock = $this->lockFactory->createLock(
            'testinscalc.exchange_rates.refresh',
            ttl: null,
        );

        if (!$lock->acquire()) {
            $io->note('Another exchange rate update is running.');

            return Command::SUCCESS;
        }

        try {
            $snapshot = $this->updater->update();

            $io->success(sprintf(
                'Updated %s rates. Effective date: %s.',
                implode(', ', array_keys($snapshot->rates)),
                $snapshot->asOf->format('Y-m-d'),
            ));

            return Command::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
