<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Command;

use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\MaintenanceModeServiceInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
final class MaintenanceModeStatusCommand extends Command
{
    protected static $defaultName = 'ibexa:maintenance-mode:status';

    private MaintenanceModeServiceInterface $maintenanceModeService;

    public function __construct(MaintenanceModeServiceInterface $maintenanceModeService)
    {
        $this->maintenanceModeService = $maintenanceModeService;

        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription('Shows the maintenance mode state: inactive, scheduled, active or expired.');
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);

        $status = $this->maintenanceModeService->getStatus();
        $flag = $status->getFlag();
        if ($flag === null) {
            $io->writeln('Maintenance mode is <info>inactive</info>.');

            return self::SUCCESS;
        }

        $io->writeln(sprintf('Maintenance mode is <info>%s</info>.', $status->getState()));
        $io->definitionList(
            ['Stored in' => $flag->getSource() === MaintenanceModeFlag::SOURCE_FILE ? 'lock file' : 'Setting service'],
            ['Targets' => $flag->appliesToAll() ? 'all SiteAccesses' : implode(', ', $flag->getTargets())],
            ['From' => $flag->getFrom() !== null ? $flag->getFrom()->format(DATE_ATOM) : '-'],
            ['Until' => $flag->getUntil() !== null ? $flag->getUntil()->format(DATE_ATOM) : '-'],
            ['Bypass secret' => $flag->getSecretHash() !== null ? 'set' : 'not set']
        );

        return self::SUCCESS;
    }
}
