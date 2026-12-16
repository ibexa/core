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
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
final class MaintenanceModeCommand extends Command
{
    private const ACTION_ENABLE = 'enable';
    private const ACTION_DISABLE = 'disable';
    private const ACTION_STATUS = 'status';

    /**
     * The options each action supports. An option given to an action that does not support it is an error.
     */
    private const SUPPORTED_OPTIONS = [
        self::ACTION_ENABLE => ['target', 'file', 'from', 'until', 'secret', 'purge'],
        self::ACTION_DISABLE => ['target', 'file'],
        self::ACTION_STATUS => [],
    ];

    protected static $defaultName = 'ibexa:maintenance-mode';

    private MaintenanceModeServiceInterface $maintenanceModeService;

    public function __construct(MaintenanceModeServiceInterface $maintenanceModeService)
    {
        $this->maintenanceModeService = $maintenanceModeService;

        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Enables or disables maintenance mode, or shows its state: inactive, scheduled, active or expired.')
            ->addArgument('action', InputArgument::REQUIRED, sprintf('One of: %s.', implode(', ', array_keys(self::SUPPORTED_OPTIONS))))
            ->addOption(
                'target',
                't',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'SiteAccess or SiteAccess group name; repeat for several. All SiteAccesses when omitted (enable, disable).'
            )
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Start of the maintenance window, e.g. "2026-12-20 02:00". Immediate when omitted (enable).')
            ->addOption('until', null, InputOption::VALUE_REQUIRED, 'End of the maintenance window, e.g. "2026-12-20 04:00". Open-ended when omitted (enable).')
            ->addOption('secret', null, InputOption::VALUE_REQUIRED, sprintf('Bypass token of at least %d characters; visit /_maintenance/<token> or send the X-Ibexa-Maintenance-Bypass header. Only its hash is stored (enable).', MaintenanceModeService::MIN_SECRET_LENGTH))
            ->addOption('file', null, InputOption::VALUE_NONE, 'Use the lock file instead of the Setting service (enable, disable).')
            ->addOption('purge', null, InputOption::VALUE_NONE, 'Ask HTTP cache integrations to purge the cache. Cannot be combined with a future --from (enable).');
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);
        $action = (string)$input->getArgument('action');

        try {
            $this->assertOptionsSupported($action, $input);

            if ($action === self::ACTION_ENABLE) {
                $this->enable($io, $this->createOptions($input));
            } elseif ($action === self::ACTION_DISABLE) {
                $this->disable($io, (array)$input->getOption('target'), (bool)$input->getOption('file'));
            } else {
                $this->status($io);
            }
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @throws InvalidArgumentException when the action is unknown or an option is not supported by it
     */
    private function assertOptionsSupported(
        string $action,
        InputInterface $input
    ): void {
        if (!isset(self::SUPPORTED_OPTIONS[$action])) {
            throw new InvalidArgumentException(sprintf(
                'Unknown action "%s". Use one of: %s.',
                $action,
                implode(', ', array_keys(self::SUPPORTED_OPTIONS))
            ));
        }

        $unsupported = [];
        foreach (array_unique(array_merge(...array_values(self::SUPPORTED_OPTIONS))) as $name) {
            if (!in_array($name, self::SUPPORTED_OPTIONS[$action], true) && $this->isOptionGiven($input, $name)) {
                $unsupported[] = '--' . $name;
            }
        }

        if ($unsupported !== []) {
            throw new InvalidArgumentException(sprintf(
                'The "%s" action does not support: %s.',
                $action,
                implode(', ', $unsupported)
            ));
        }
    }

    private function isOptionGiven(
        InputInterface $input,
        string $name
    ): bool {
        return !in_array($input->getOption($name), [null, false, []], true);
    }

    /**
     * @throws InvalidArgumentException when an option value is invalid
     */
    private function createOptions(InputInterface $input): MaintenanceModeOptions
    {
        return new MaintenanceModeOptions(
            (array)$input->getOption('target'),
            $this->parseDate($input->getOption('from'), 'from'),
            $this->parseDate($input->getOption('until'), 'until'),
            $input->getOption('secret') !== null ? (string)$input->getOption('secret') : null,
            (bool)$input->getOption('file'),
            (bool)$input->getOption('purge')
        );
    }

    private function enable(
        SymfonyStyle $io,
        MaintenanceModeOptions $options
    ): void {
        $this->maintenanceModeService->enable($options);

        $io->success('Maintenance mode enabled.');

        if (!$options->useLockFile()) {
            $status = $this->maintenanceModeService->getStatus();
            if ($status->getFlag() !== null && $status->getFlag()->getSource() === MaintenanceModeFlag::SOURCE_FILE) {
                $io->note(sprintf(
                    'The lock file takes precedence over the Setting service and is still in effect (state: %s). Run "ibexa:maintenance-mode status" for details.',
                    $status->getState()
                ));
            }
        }
    }

    /**
     * @param string[] $targets
     */
    private function disable(
        SymfonyStyle $io,
        array $targets,
        bool $useLockFile
    ): void {
        $this->maintenanceModeService->disable($targets, $useLockFile);

        $io->success('Maintenance mode disabled.');

        $status = $this->maintenanceModeService->getStatus();
        if ($status->getFlag() !== null) {
            $io->note(sprintf(
                'Maintenance state is still stored in the %s (state: %s). Run "ibexa:maintenance-mode status" for details.',
                $status->getFlag()->getSource() === MaintenanceModeFlag::SOURCE_FILE ? 'lock file' : 'Setting service',
                $status->getState()
            ));
        }
    }

    private function status(SymfonyStyle $io): void
    {
        $status = $this->maintenanceModeService->getStatus();
        $flag = $status->getFlag();
        if ($flag === null) {
            $io->writeln('Maintenance mode is <info>inactive</info>.');

            return;
        }

        $io->writeln(sprintf('Maintenance mode is <info>%s</info>.', $status->getState()));
        $io->definitionList(
            ['Stored in' => $flag->getSource() === MaintenanceModeFlag::SOURCE_FILE ? 'lock file' : 'Setting service'],
            ['Targets' => $flag->appliesToAll() ? 'all SiteAccesses' : implode(', ', $flag->getTargets())],
            ['From' => $flag->getFrom() !== null ? $flag->getFrom()->format(DATE_ATOM) : '-'],
            ['Until' => $flag->getUntil() !== null ? $flag->getUntil()->format(DATE_ATOM) : '-'],
            ['Bypass secret' => $flag->getSecretHash() !== null ? 'set' : 'not set']
        );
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
