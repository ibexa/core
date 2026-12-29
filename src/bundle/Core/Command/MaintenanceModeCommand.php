<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Command;

use DateTimeImmutable;
use Exception;
use Ibexa\Bundle\Core\ApiLoader\RepositoryConfigurationProvider;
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

    /**
     * 16 random bytes, printed as 32 hexadecimal characters.
     */
    private const GENERATED_SECRET_BYTES = 16;

    protected static $defaultName = 'ibexa:maintenance-mode';

    private MaintenanceModeServiceInterface $maintenanceModeService;

    private RepositoryConfigurationProvider $repositoryConfigurationProvider;

    private int $repositoryCount;

    /**
     * @param array<string, mixed> $repositories configured repositories, `ibexa.repositories`
     */
    public function __construct(
        MaintenanceModeServiceInterface $maintenanceModeService,
        RepositoryConfigurationProvider $repositoryConfigurationProvider,
        array $repositories
    ) {
        $this->maintenanceModeService = $maintenanceModeService;
        $this->repositoryConfigurationProvider = $repositoryConfigurationProvider;
        $this->repositoryCount = count($repositories);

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
            ->addOption(
                'secret',
                null,
                InputOption::VALUE_OPTIONAL,
                sprintf('Bypass token of at least %d characters; give the option without a value to generate a random one (recommended), which is printed once. Visit /_maintenance/<token> or send the X-Ibexa-Maintenance-Bypass header. Only its hash is stored (enable).', MaintenanceModeService::MIN_SECRET_LENGTH),
                false
            )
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
                // The option given without a value is null; not given at all, it is false.
                $generatedSecret = $input->getOption('secret') === null ? $this->generateSecret() : null;
                $this->enable($io, $this->createOptions($input, $generatedSecret), $generatedSecret);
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
        $value = $input->getOption($name);

        if ($name === 'secret') {
            // null means the option was given without a value, which asks for a generated secret.
            return $value !== false;
        }

        return !in_array($value, [null, false, []], true);
    }

    private function generateSecret(): string
    {
        return bin2hex(random_bytes(self::GENERATED_SECRET_BYTES));
    }

    /**
     * @throws InvalidArgumentException when an option value is invalid
     */
    private function createOptions(
        InputInterface $input,
        ?string $generatedSecret
    ): MaintenanceModeOptions {
        $secret = $input->getOption('secret');

        return new MaintenanceModeOptions(
            (array)$input->getOption('target'),
            $this->parseDate($input->getOption('from'), 'from'),
            $this->parseDate($input->getOption('until'), 'until'),
            $generatedSecret ?? (is_string($secret) ? $secret : null),
            (bool)$input->getOption('file'),
            (bool)$input->getOption('purge')
        );
    }

    private function enable(
        SymfonyStyle $io,
        MaintenanceModeOptions $options,
        ?string $generatedSecret
    ): void {
        $this->maintenanceModeService->enable($options);

        $io->success('Maintenance mode enabled.');

        if ($generatedSecret !== null) {
            $io->writeln(sprintf('Bypass secret: <info>%s</info>', $generatedSecret));
            $io->note('The secret is shown only this once, only its hash is stored. Visit /_maintenance/<secret> or send it in the X-Ibexa-Maintenance-Bypass header.');
        }

        if (!$options->useLockFile()) {
            $this->describeRepository($io);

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

        if (!$useLockFile) {
            $this->describeRepository($io);
        }

        $status = $this->maintenanceModeService->getStatus();
        if ($status->getFlag() !== null) {
            $io->note(sprintf(
                'Maintenance state is still stored in the %s (state: %s). Run "ibexa:maintenance-mode status" for details.',
                $this->describeStorage($status->getFlag()),
                $status->getState()
            ));
        }
    }

    /**
     * The Setting service stores the state in the repository of the SiteAccess the command runs for.
     */
    private function describeRepository(SymfonyStyle $io): void
    {
        $io->writeln(sprintf(
            'Stored in the Setting service of repository "%s".',
            $this->repositoryConfigurationProvider->getCurrentRepositoryAlias()
        ));

        if ($this->repositoryCount > 1) {
            $io->note('This project has several repositories, and only this one was changed. Run the command for each repository with --siteaccess=<a SiteAccess of that repository>, or use --file, which covers all of them.');
        }
    }

    private function describeStorage(MaintenanceModeFlag $flag): string
    {
        if ($flag->getSource() === MaintenanceModeFlag::SOURCE_FILE) {
            return 'lock file';
        }

        return sprintf(
            'Setting service (repository "%s")',
            $this->repositoryConfigurationProvider->getCurrentRepositoryAlias()
        );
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
            ['Stored in' => $this->describeStorage($flag)],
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
