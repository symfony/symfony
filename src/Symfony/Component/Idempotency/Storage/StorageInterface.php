<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Idempotency\Storage;

/**
 * @experimental
 */
interface StorageInterface
{
    public function read(string $id): ?Record;

    /**
     * Atomically insert if absent (null version) or replace the matching version.
     * Return false only on a concurrent change. Storage failures must throw.
     */
    public function compareAndSwap(string $id, ?string $version, Record $replacement): bool;
}
