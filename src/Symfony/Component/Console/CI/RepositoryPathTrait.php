<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\CI;

/**
 * @internal
 */
trait RepositoryPathTrait
{
    /**
     * Makes a path relative to the root of the repository, without any "./" prefix.
     */
    private function getRepositoryPath(string $file): string
    {
        if ('' === $file || false === $path = realpath($file)) {
            return $file;
        }

        $rootDir = realpath(getenv('CI_PROJECT_DIR') ?: '.');

        if (false === $rootDir || !str_starts_with($path, $rootDir.\DIRECTORY_SEPARATOR)) {
            return $file;
        }

        return strtr(substr($path, \strlen($rootDir) + 1), \DIRECTORY_SEPARATOR, '/');
    }
}
