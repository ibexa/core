<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Command;

use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\MaintenanceModeServiceInterface;
use InvalidArgumentException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
final class MaintenanceModeDisableCommand extends Command
{
    protected static $defaultName = 'ibexa:maintenance-mode:disable';

    private MaintenanceModeServiceInterface $maintenanceModeService;

    public function __construct(MaintenanceModeServiceInterface $maintenanceModeService)
    {
        $this->maintenanceModeService = $maintenanceModeService;

        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Disables maintenance mode for the given targets, or entirely when no target is given.')
            ->addOption(
                'target',
                't',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'SiteAccess or SiteAccess group name to take out of maintenance; repeat for several. Everything when omitted.'
            )
            ->addOption('file', null, InputOption::VALUE_NONE, 'Act on the lock file instead of the Setting service.');
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);

        try {
            $this->maintenanceModeService->disable((array)$input->getOption('target'), (bool)$input->getOption('file'));
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        $io->success('Maintenance mode disabled.');

        $status = $this->maintenanceModeService->getStatus();
        if ($status->getFlag() !== null) {
            $io->note(sprintf(
                'Maintenance state is still stored in the %s (state: %s). Run "ibexa:maintenance-mode:status" for details.',
                $status->getFlag()->getSource() === MaintenanceModeFlag::SOURCE_FILE ? 'lock file' : 'Setting service',
                $status->getState()
            ));
        }

        return self::SUCCESS;
    }
}
