<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Command;

use DateTimeImmutable;
use Exception;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\MaintenanceModeOptions;
use Ibexa\Core\MaintenanceMode\MaintenanceModeService;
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
final class MaintenanceModeEnableCommand extends Command
{
    protected static $defaultName = 'ibexa:maintenance-mode:enable';

    private MaintenanceModeServiceInterface $maintenanceModeService;

    public function __construct(MaintenanceModeServiceInterface $maintenanceModeService)
    {
        $this->maintenanceModeService = $maintenanceModeService;

        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Enables maintenance mode, replacing any state stored before.')
            ->addOption(
                'target',
                't',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'SiteAccess or SiteAccess group name; repeat for several. All SiteAccesses when omitted.'
            )
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Start of the maintenance window, e.g. "2026-12-20 02:00". Immediate when omitted.')
            ->addOption('until', null, InputOption::VALUE_REQUIRED, 'End of the maintenance window, e.g. "2026-12-20 04:00". Open-ended when omitted.')
            ->addOption('secret', null, InputOption::VALUE_REQUIRED, sprintf('Bypass token of at least %d characters; visit /_maintenance/<token> or send the X-Ibexa-Maintenance-Bypass header. Only its hash is stored.', MaintenanceModeService::MIN_SECRET_LENGTH))
            ->addOption('file', null, InputOption::VALUE_NONE, 'Write the lock file instead of the Setting service.')
            ->addOption('purge', null, InputOption::VALUE_NONE, 'Ask HTTP cache integrations to purge the cache. Cannot be combined with a future --from.');
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);

        try {
            $options = new MaintenanceModeOptions(
                (array)$input->getOption('target'),
                $this->parseDate($input->getOption('from'), 'from'),
                $this->parseDate($input->getOption('until'), 'until'),
                $input->getOption('secret') !== null ? (string)$input->getOption('secret') : null,
                (bool)$input->getOption('file'),
                (bool)$input->getOption('purge')
            );

            $this->maintenanceModeService->enable($options);
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        $io->success('Maintenance mode enabled.');

        if (!$options->useLockFile()) {
            $status = $this->maintenanceModeService->getStatus();
            if ($status->getFlag() !== null && $status->getFlag()->getSource() === MaintenanceModeFlag::SOURCE_FILE) {
                $io->note(sprintf(
                    'The lock file takes precedence over the Setting service and is still in effect (state: %s). Run "ibexa:maintenance-mode:status" for details.',
                    $status->getState()
                ));
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param mixed $value
     */
    private function parseDate(
        $value,
        string $option
    ): ?DateTimeImmutable {
        if ($value === null) {
            return null;
        }

        try {
            return new DateTimeImmutable((string)$value);
        } catch (Exception $e) {
            throw new InvalidArgumentException(sprintf('Option --%s is not a valid date: %s', $option, $value), 0, $e);
        }
    }
}
