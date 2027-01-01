<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpFoundation\Session\Storage;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Storage\Proxy\AbstractProxy;

// Help opcache.preload discover always-needed symbols
class_exists(NativeSessionStorage::class);

/**
 * @author Jérémy Derussé <jeremy@derusse.com>
 */
class NativeSessionStorageFactory implements SessionStorageFactoryInterface
{
    private string|false|null $defaultCookieSecure = null;

    /**
     * @see NativeSessionStorage constructor.
     */
    public function __construct(
        private array $options = [],
        private AbstractProxy|\SessionHandlerInterface|null $handler = null,
        private ?MetadataBag $metaBag = null,
        private bool $secure = false,
    ) {
    }

    public function createStorage(?Request $request): SessionStorageInterface
    {
        $storage = new NativeSessionStorage($this->options, $this->handler, $this->metaBag);
        if ($this->secure && $request) {
            // Long-running processes keep ini settings between requests: on a non-secure
            // request, restore the value the setting had before this factory changed it
            $this->defaultCookieSecure ??= \ini_get('session.cookie_secure');
            $options = ['cookie_secure' => $request->isSecure() ?: $this->defaultCookieSecure];

            if (isset($this->options['name']) && !filter_var($options['cookie_secure'], \FILTER_VALIDATE_BOOL)) {
                // browsers reject prefixed cookies that are not secure
                $options['name'] = preg_replace('/^__(?:(?:Host-)?Http|Host|Secure)-(?=.)/i', '', $this->options['name']);
            }

            $storage->setOptions($options);
        }

        return $storage;
    }
}
