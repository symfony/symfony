<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBagInterface;
use Symfony\Component\HttpFoundation\Session\Storage\SessionStorageFactoryInterface;

// Help opcache.preload discover always-needed symbols
class_exists(Session::class);

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
class SessionFactory implements SessionFactoryInterface
{
    private readonly ?\Closure $usageReporter;

    /**
     * @param (\Closure(): AttributeBagInterface)|null $attributeBagFactory
     */
    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly SessionStorageFactoryInterface $storageFactory,
        ?callable $usageReporter = null,
        private readonly ?\Closure $attributeBagFactory = null,
    ) {
        $this->usageReporter = null === $usageReporter ? null : $usageReporter(...);
    }

    public function createSession(): SessionInterface
    {
        return new Session($this->storageFactory->createStorage($this->requestStack->getMainRequest()), $this->attributeBagFactory ? ($this->attributeBagFactory)() : null, null, $this->usageReporter);
    }
}
