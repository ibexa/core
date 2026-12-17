<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\IO\Flysystem\PathPrefixer;

use Ibexa\Contracts\Core\SiteAccess\ConfigProcessor;
use Symfony\Component\Filesystem\Path;

use const DIRECTORY_SEPARATOR;

/**
 * @internal
 */
final class DFSSiteAccessAwarePathPrefixer extends BaseSiteAccessAwarePathPrefixer
{
    private ConfigProcessor $configProcessor;

    private string $rootDir;

    private string $path;

    private string $projectDir;

    public function __construct(
        ConfigProcessor $configProcessor,
        string $rootDir,
        string $path,
        string $projectDir,
        string $separator = DIRECTORY_SEPARATOR
    ) {
        parent::__construct($separator);

        $this->rootDir = $rootDir;
        $this->path = $path;
        $this->projectDir = $projectDir;
        $this->configProcessor = $configProcessor;
    }

    protected function getSiteAccessAwarePathPrefix(): string
    {
        return sprintf(
            '%s%s%s',
            rtrim($this->getAbsoluteRootDir(), $this->separator),
            $this->separator,
            $this->configProcessor->processSettingValue($this->path)
        );
    }

    /**
     * The root directory can come from an environment variable, so it's resolved at runtime: an absolute path
     * (e.g. an NFS mount point) is used as is, a relative one is considered relative to the project directory.
     */
    private function getAbsoluteRootDir(): string
    {
        if (Path::isAbsolute($this->rootDir)) {
            return $this->rootDir;
        }

        return rtrim($this->projectDir, $this->separator) . $this->separator . $this->rootDir;
    }
}
