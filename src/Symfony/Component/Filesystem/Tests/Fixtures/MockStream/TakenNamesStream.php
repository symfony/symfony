<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Filesystem\Tests\Fixtures\MockStream;

/**
 * Stream wrapper where the first $takenNames directory names it sees already exist.
 */
class TakenNamesStream
{
    public static int $takenNames = 0;
    public static array $names = [];

    public $context;

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return !self::isTaken($path);
    }

    public function url_stat(string $path, int $flags): array|false
    {
        return self::isTaken($path) ? ['mode' => 0o040700] : false;
    }

    private static function isTaken(string $path): bool
    {
        if (!\in_array($path, self::$names, true)) {
            self::$names[] = $path;
        }

        return array_search($path, self::$names, true) < self::$takenNames;
    }
}
