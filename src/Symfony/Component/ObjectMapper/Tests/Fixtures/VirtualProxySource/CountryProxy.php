<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\ObjectMapper\Tests\Fixtures\VirtualProxySource;

use Symfony\Component\VarExporter\LazyObjectInterface;

class CountryProxy extends Country implements LazyObjectInterface
{
    private ?Country $realInstance = null;

    public function __construct()
    {
        unset($this->name, $this->code, $this->region);
    }

    public function __get(string $name): mixed
    {
        return $this->initializeLazyObject()->$name;
    }

    public function __isset(string $name): bool
    {
        return isset($this->initializeLazyObject()->$name);
    }

    public function isLazyObjectInitialized(bool $partial = false): bool
    {
        return null !== $this->realInstance;
    }

    public function initializeLazyObject(): Country
    {
        return $this->realInstance ??= new Country();
    }

    public function resetLazyObject(): bool
    {
        $this->realInstance = null;

        return true;
    }
}
