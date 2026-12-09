<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Command;

/**
 * @internal
 */
final class TranslationSourcePaths
{
    public static function findCodeFiles(string $directory, array $codePaths): array
    {
        if (false === $directory = realpath($directory)) {
            return [];
        }

        $prefix = rtrim($directory, \DIRECTORY_SEPARATOR).\DIRECTORY_SEPARATOR;
        $files = [];

        foreach ($codePaths as $path) {
            if ($path && false !== ($file = realpath($path)) && str_starts_with($file, $prefix) && is_file($file)) {
                $files[$file] = $file;
            }
        }

        return array_values($files);
    }
}
