<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Bundle\Core\Command;

use DateTimeImmutable;
use Exception;
use Ibexa\Bundle\Core\Command\MaintenanceMode\ChildProcessRunnerInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeFlag;
use Ibexa\Core\MaintenanceMode\MaintenanceModeOptions;
use Ibexa\Core\MaintenanceMode\MaintenanceModeService;
use Ibexa\Core\MaintenanceMode\MaintenanceModeServiceInterface;
use Ibexa\Core\MaintenanceMode\MaintenanceModeStatus;
use Ibexa\Core\MaintenanceMode\RepositoryResolver;
use Ibexa\Core\MaintenanceMode\TargetResolver;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Throwable;

/**
 * Stores maintenance mode in the Setting service of every repository: in this process when there is one repository
 * or --siteaccess is given, otherwise in one child process per repository (a repository's services and cache pool
 * are built for the SiteAccess the process runs for, and cannot be switched within a process).
 *
 * @internal
 */
final class MaintenanceModeCommand extends Command
{
    /**
     * The secret is handed to child processes through their environment, never their arguments, which every user of
     * the server can see in the process list.
     */
    public const SECRET_ENVIRONMENT_VARIABLE = 'IBEXA_MAINTENANCE_MODE_SECRET';

    private const ACTION_ENABLE = 'enable';
    private const ACTION_DISABLE = 'disable';
    private const ACTION_STATUS = 'status';

    /**
     * The options each action supports. An option given to an action that does not support it is an error.
     */
    private const SUPPORTED_OPTIONS = [
        self::ACTION_ENABLE => ['target', 'from', 'until', 'secret', 'purge'],
        self::ACTION_DISABLE => ['target'],
        self::ACTION_STATUS => [],
    ];

    /**
     * 16 random bytes, printed as 32 hexadecimal characters.
     */
    private const GENERATED_SECRET_BYTES = 16;

    /**
     * Internal option: the process runs for one repository on behalf of a parent run.
     */
    private const CHILD_OPTION = 'repository-child';

    protected static $defaultName = 'ibexa:maintenance-mode';

    private MaintenanceModeServiceInterface $maintenanceModeService;

    private TargetResolver $targetResolver;

    private RepositoryResolver $repositoryResolver;

    private ChildProcessRunnerInterface $childProcessRunner;

    /** @var string[] */
    private array $repositoryAliases;

    private string $lockFile;

    /**
     * @param array<string, mixed> $repositories configured repositories, `ibexa.repositories`
     * @param string $lockFile file locked while a run is in progress, so two runs on one host do not interleave
     */
    public function __construct(
        MaintenanceModeServiceInterface $maintenanceModeService,
        TargetResolver $targetResolver,
        RepositoryResolver $repositoryResolver,
        ChildProcessRunnerInterface $childProcessRunner,
        array $repositories,
        string $lockFile
    ) {
        $this->maintenanceModeService = $maintenanceModeService;
        $this->targetResolver = $targetResolver;
        $this->repositoryResolver = $repositoryResolver;
        $this->childProcessRunner = $childProcessRunner;
        $this->repositoryAliases = array_map('strval', array_keys($repositories));
        $this->lockFile = $lockFile;

        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Enables or disables maintenance mode in every repository, or shows its state: inactive, scheduled, active or expired.')
            ->addArgument('action', InputArgument::REQUIRED, sprintf('One of: %s.', implode(', ', array_keys(self::SUPPORTED_OPTIONS))))
            ->addOption(
                'target',
                't',
                InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY,
                'SiteAccess or SiteAccess group name; repeat for several. All SiteAccesses when omitted (enable, disable).'
            )
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Start of the maintenance window, e.g. "2026-12-20 02:00" or "+1 hour". Immediate when omitted (enable).')
            ->addOption('until', null, InputOption::VALUE_REQUIRED, 'End of the maintenance window, e.g. "2026-12-20 04:00" or "+2 hours". Open-ended when omitted (enable).')
            ->addOption(
                'secret',
                null,
                InputOption::VALUE_OPTIONAL,
                sprintf('Bypass token of at least %d characters; give the option without a value to generate a random one (recommended), which is printed once. Visit /_maintenance/<token> or send the X-Ibexa-Maintenance-Bypass header. Only its hash is stored (enable).', MaintenanceModeService::MIN_SECRET_LENGTH),
                false
            )
            ->addOption('purge', null, InputOption::VALUE_NONE, 'Ask HTTP cache integrations to purge the cache. Cannot be combined with a future --from (enable).')
            ->addOption(self::CHILD_OPTION, null, InputOption::VALUE_NONE, 'Internal: runs for one repository on behalf of a parent run.')
            ->setHelp(<<<'EOT'
                Maintenance mode is stored in the Setting service of each repository. Without --siteaccess the command
                covers every repository, one process per repository; with --siteaccess only the repository of that
                SiteAccess. Run one command at a time.
                EOT);
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $io = new SymfonyStyle($input, $output);
        $action = (string)$input->getArgument('action');
        $isChild = (bool)$input->getOption(self::CHILD_OPTION);

        $lock = null;
        try {
            $this->assertOptionsSupported($action, $input);

            if (!$isChild) {
                $lock = $this->acquireLock($io);
            }

            $targets = $this->getTargets($input);
            $this->targetResolver->validate($targets);

            $request = $this->createRunRequest($action, $input, $targets, $isChild);
            if ($action === self::ACTION_ENABLE) {
                MaintenanceModeService::assertValidWindow($request['from'], $request['until'], $request['purge'], new DateTimeImmutable());
            }

            if ($isChild || $input->hasParameterOption('--siteaccess') || count($this->repositoryAliases) <= 1) {
                $this->runHere($io, $request, $isChild);

                return self::SUCCESS;
            }

            return $this->runPerRepository($io, $request);
        } catch (InvalidArgumentException $e) {
            $io->error($e->getMessage());

            return self::FAILURE;
        } catch (RuntimeException $e) {
            $io->error($e->getMessage());
            $io->note('If the database is unavailable, maintenance mode cannot be stored: use a maintenance page at the web server or load balancer level instead.');

            return self::FAILURE;
        } finally {
            $this->releaseLock($lock);
        }
    }

    /**
     * @param string[]|null $targets
     *
     * @return array{action: string, targets: string[]|null, from: DateTimeImmutable|null, until: DateTimeImmutable|null, secret: string|null, generated: bool, purge: bool}
     *
     * @throws InvalidArgumentException when an option value is invalid
     */
    private function createRunRequest(
        string $action,
        InputInterface $input,
        ?array $targets,
        bool $isChild
    ): array {
        $secret = null;
        $generated = false;
        if ($action === self::ACTION_ENABLE) {
            $secretOption = $input->getOption('secret');
            if ($isChild) {
                $environmentSecret = getenv(self::SECRET_ENVIRONMENT_VARIABLE);
                $secret = is_string($environmentSecret) && $environmentSecret !== '' ? $environmentSecret : null;
            } elseif ($secretOption === null) {
                // The option given without a value is null; not given at all, it is false.
                $secret = bin2hex(random_bytes(self::GENERATED_SECRET_BYTES));
                $generated = true;
            } elseif (is_string($secretOption)) {
                $secret = $secretOption;
            }

            if ($secret !== null) {
                MaintenanceModeService::assertValidSecret($secret);
            }
        }

        return [
            'action' => $action,
            'targets' => $targets,
            'from' => $this->parseDate($input->getOption('from'), 'from'),
            'until' => $this->parseDate($input->getOption('until'), 'until'),
            'secret' => $secret,
            'generated' => $generated,
            'purge' => (bool)$input->getOption('purge'),
        ];
    }

    /**
     * @param array{action: string, targets: string[]|null, from: DateTimeImmutable|null, until: DateTimeImmutable|null, secret: string|null, generated: bool, purge: bool} $request
     */
    private function runHere(
        SymfonyStyle $io,
        array $request,
        bool $isChild
    ): void {
        if (!$isChild && count($this->repositoryAliases) > 1) {
            $this->assertTargetsInCurrentRepository($request['targets']);
            $io->note(sprintf(
                'Only repository "%s", of the SiteAccess given with --siteaccess, is used.',
                $this->repositoryResolver->getCurrentRepositoryAlias()
            ));
        }

        if (!$isChild) {
            $this->describeDates($io, $request);
        }

        if ($request['action'] === self::ACTION_ENABLE) {
            $this->enable($io, $request);
        } elseif ($request['action'] === self::ACTION_DISABLE) {
            $this->disable($io, $request['targets']);
        } else {
            $this->status($io);
        }

        if (!$isChild) {
            $this->printGeneratedSecret($io, $request);
        }
    }

    /**
     * With --siteaccess, the flag is stored in that SiteAccess's repository only: targets of other repositories would
     * be stored where no request reads them, and replace the maintenance running there.
     *
     * @param string[]|null $targets
     *
     * @throws InvalidArgumentException when no target belongs to the repository
     */
    private function assertTargetsInCurrentRepository(?array $targets): void
    {
        if ($targets === null) {
            return;
        }

        if (array_intersect($this->targetResolver->expand($targets), $this->repositoryResolver->getSiteAccessNamesOfCurrentRepository()) === []) {
            throw new InvalidArgumentException(sprintf(
                'None of the targets is a SiteAccess of repository "%s", the repository of the SiteAccess given with --siteaccess.',
                $this->repositoryResolver->getCurrentRepositoryAlias()
            ));
        }
    }

    /**
     * @param array{action: string, targets: string[]|null, from: DateTimeImmutable|null, until: DateTimeImmutable|null, secret: string|null, generated: bool, purge: bool} $request
     */
    private function runPerRepository(
        SymfonyStyle $io,
        array $request
    ): int {
        $siteAccessNamesByRepository = $this->getRepositoriesToChange($request['targets']);

        $withoutSiteAccess = array_diff(
            $this->repositoryAliases,
            array_keys($this->repositoryResolver->getSiteAccessNamesByRepository())
        );
        if ($withoutSiteAccess !== []) {
            $io->note(sprintf(
                'Skipped, as no SiteAccess uses them: %s.',
                implode(', ', $withoutSiteAccess)
            ));
        }

        if ($request['action'] !== self::ACTION_STATUS) {
            $io->note(sprintf(
                'Maintenance mode will be %s in %s: %s.',
                $request['action'] === self::ACTION_ENABLE ? 'enabled' : 'disabled',
                $request['targets'] === null ? 'all repositories' : 'the repositories of the targets',
                implode(', ', array_keys($siteAccessNamesByRepository))
            ));
        }

        $this->describeDates($io, $request);

        $failed = [];
        foreach ($siteAccessNamesByRepository as $alias => $siteAccessNames) {
            $io->section(sprintf('Repository "%s" (SiteAccess %s)', $alias, $siteAccessNames[0]));

            try {
                $result = $this->childProcessRunner->run(
                    $this->getChildArguments($request, $siteAccessNames[0]),
                    // false removes a variable the parent environment may hold, so only this run's secret is used.
                    [self::SECRET_ENVIRONMENT_VARIABLE => $request['secret'] ?? false]
                );
            } catch (Throwable $e) {
                $io->error($e->getMessage());
                $failed[] = $alias;

                continue;
            }

            $io->write($result->getOutput());
            if (!$result->isSuccessful()) {
                $failed[] = $alias;
            }
        }

        if (count($failed) === count($siteAccessNamesByRepository)) {
            $io->error('Failed in every repository: nothing was changed.');

            return self::FAILURE;
        }

        $this->printGeneratedSecret($io, $request);

        if ($failed !== []) {
            $io->error(sprintf(
                'Failed in: %s. The other repositories were changed; run the command again to retry.',
                implode(', ', $failed)
            ));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Every repository, or with targets only the repositories that own one of them.
     *
     * @param string[]|null $targets
     *
     * @return array<string, string[]> SiteAccess names indexed by repository alias
     */
    private function getRepositoriesToChange(?array $targets): array
    {
        $siteAccessNamesByRepository = $this->repositoryResolver->getSiteAccessNamesByRepository();
        if ($targets === null) {
            return $siteAccessNamesByRepository;
        }

        $targetedSiteAccessNames = $this->targetResolver->expand($targets);

        return array_filter(
            $siteAccessNamesByRepository,
            static fn (array $siteAccessNames): bool => array_intersect($siteAccessNames, $targetedSiteAccessNames) !== []
        );
    }

    /**
     * Dates are passed resolved, so every repository gets the same absolute window.
     *
     * @param array{action: string, targets: string[]|null, from: DateTimeImmutable|null, until: DateTimeImmutable|null, secret: string|null, generated: bool, purge: bool} $request
     *
     * @return string[]
     */
    private function getChildArguments(
        array $request,
        string $siteAccessName
    ): array {
        $arguments = [$request['action'], '--siteaccess=' . $siteAccessName, '--' . self::CHILD_OPTION];
        foreach ($request['targets'] ?? [] as $target) {
            $arguments[] = '--target=' . $target;
        }

        if ($request['from'] !== null) {
            $arguments[] = '--from=' . $request['from']->format(DATE_ATOM);
        }

        if ($request['until'] !== null) {
            $arguments[] = '--until=' . $request['until']->format(DATE_ATOM);
        }

        if ($request['purge']) {
            $arguments[] = '--purge';
        }

        return $arguments;
    }

    /**
     * @param array{action: string, targets: string[]|null, from: DateTimeImmutable|null, until: DateTimeImmutable|null, secret: string|null, generated: bool, purge: bool} $request
     */
    private function enable(
        SymfonyStyle $io,
        array $request
    ): void {
        $replaced = $this->maintenanceModeService->enable(new MaintenanceModeOptions(
            $request['targets'],
            $request['from'],
            $request['until'],
            $request['secret'],
            $request['purge']
        ));

        $io->success('Maintenance mode enabled.');

        if ($replaced !== null) {
            $io->note(sprintf('This replaced the maintenance previously stored: %s.', $this->describeFlag($replaced)));
        }
    }

    /**
     * @param string[]|null $targets null means all SiteAccesses
     */
    private function disable(
        SymfonyStyle $io,
        ?array $targets
    ): void {
        if (!$this->maintenanceModeService->disable($targets)) {
            $io->warning($targets === null
                ? 'Nothing changed: no maintenance was stored.'
                : sprintf('Nothing changed: %s was not in maintenance.', implode(', ', $targets)));

            return;
        }

        $io->success('Maintenance mode disabled.');

        $status = $this->maintenanceModeService->getStatus();
        $flag = $status->getFlag();
        if ($flag !== null && $status->getState() !== MaintenanceModeFlag::STATE_EXPIRED) {
            $io->writeln(sprintf('Still %s for: %s.', $status->getState(), $this->describeTargets($flag)));
        }
    }

    private function status(SymfonyStyle $io): void
    {
        $status = $this->maintenanceModeService->getStatus();
        $flag = $status->getFlag();

        if ($status->getState() === MaintenanceModeStatus::STATE_UNREADABLE) {
            $io->error(sprintf(
                'Unable to read the maintenance mode state, treated as no maintenance: %s',
                $status->getError() ?? 'unknown error.'
            ));

            return;
        }

        $io->writeln(sprintf('Maintenance mode is <info>%s</info>.', $status->getState()));
        if ($flag === null) {
            return;
        }

        $io->definitionList(
            ['Targets' => $this->describeTargets($flag)],
            ['From' => $flag->getFrom() !== null ? $flag->getFrom()->format(DATE_ATOM) : '-'],
            ['Until' => $flag->getUntil() !== null ? $flag->getUntil()->format(DATE_ATOM) : '-'],
            ['Bypass secret' => $flag->getSecretHash() !== null ? 'set' : 'not set']
        );

        $this->warnAboutUnknownTargets($io, $flag);

        try {
            $consistent = $this->maintenanceModeService->isCacheConsistent();
        } catch (Throwable $e) {
            // Requests use the cached copy while the database is unavailable.
            $io->note(sprintf('Unable to compare the cached copy with the stored state: %s', $e->getMessage()));

            return;
        }

        if (!$consistent) {
            $io->warning('The cached copy of the state differs from the stored one, and requests follow the copy. Run "enable" or "disable" again to align them.');
        }
    }

    /**
     * @param array{action: string, targets: string[]|null, from: DateTimeImmutable|null, until: DateTimeImmutable|null, secret: string|null, generated: bool, purge: bool} $request
     */
    private function describeDates(
        SymfonyStyle $io,
        array $request
    ): void {
        foreach (['from' => 'From', 'until' => 'Until'] as $key => $label) {
            $date = $request[$key];
            if ($date instanceof DateTimeImmutable) {
                $io->writeln(sprintf('%s: %s (%s)', $label, $date->format('Y-m-d H:i T'), $date->format(DATE_ATOM)));
            }
        }
    }

    /**
     * @param array{action: string, targets: string[]|null, from: DateTimeImmutable|null, until: DateTimeImmutable|null, secret: string|null, generated: bool, purge: bool} $request
     */
    private function printGeneratedSecret(
        SymfonyStyle $io,
        array $request
    ): void {
        if (!$request['generated'] || $request['secret'] === null) {
            return;
        }

        $io->writeln(sprintf('Bypass secret: <info>%s</info>', $request['secret']));
        $io->note('The secret is shown only this once, only its hash is stored. Visit /_maintenance/<secret> or send it in the X-Ibexa-Maintenance-Bypass header.');
    }

    /**
     * A typo in a target matches no SiteAccess. Skipped when the SiteAccesses cannot be listed.
     */
    private function warnAboutUnknownTargets(
        SymfonyStyle $io,
        MaintenanceModeFlag $flag
    ): void {
        $targets = $flag->getTargets();
        if ($targets === null) {
            return;
        }

        try {
            $unknown = $this->targetResolver->findUnknown($targets);
        } catch (RuntimeException $e) {
            return;
        }

        if ($unknown !== []) {
            $io->warning(sprintf('Unknown target(s), matching no SiteAccess: %s.', implode(', ', $unknown)));
        }
    }

    private function describeTargets(MaintenanceModeFlag $flag): string
    {
        $targets = $flag->getTargets();

        return $targets === null ? 'all SiteAccesses' : implode(', ', $targets);
    }

    private function describeFlag(MaintenanceModeFlag $flag): string
    {
        return sprintf(
            '%s, from %s, until %s, bypass secret %s',
            $this->describeTargets($flag),
            $flag->getFrom() !== null ? $flag->getFrom()->format(DATE_ATOM) : '-',
            $flag->getUntil() !== null ? $flag->getUntil()->format(DATE_ATOM) : '-',
            $flag->getSecretHash() !== null ? 'set' : 'not set'
        );
    }

    /**
     * @return string[]|null null means all SiteAccesses
     */
    private function getTargets(InputInterface $input): ?array
    {
        $targets = (array)$input->getOption('target');

        return $targets !== [] ? array_values(array_map('strval', $targets)) : null;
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

    /**
     * Relative dates ("+2 hours") are resolved here, once, in the server time zone.
     *
     * @param mixed $value
     *
     * @throws InvalidArgumentException when the value is not a date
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

    /**
     * A lock file owned by another user is still locked through a read-only handle. When it cannot be opened at all,
     * the run goes on with a warning.
     *
     * @return resource|null
     *
     * @throws InvalidArgumentException when another run holds the lock
     */
    private function acquireLock(SymfonyStyle $io)
    {
        $handle = @fopen($this->lockFile, 'c');
        if ($handle === false) {
            $handle = @fopen($this->lockFile, 'r');
        }

        if ($handle === false) {
            $io->warning(sprintf(
                'Unable to open the lock file "%s": this run is not protected against another one on this host.',
                $this->lockFile
            ));

            return null;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            throw new InvalidArgumentException('Another ibexa:maintenance-mode run is in progress on this host. Run one command at a time.');
        }

        return $handle;
    }

    /**
     * @param resource|null $handle
     */
    private function releaseLock($handle): void
    {
        if ($handle === null) {
            return;
        }

        flock($handle, LOCK_UN);
        fclose($handle);
    }
}
