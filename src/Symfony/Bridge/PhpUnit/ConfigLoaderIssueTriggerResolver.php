<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\PhpUnit;

use PHPUnit\Runner\IssueTriggerResolver\Resolution;
use PHPUnit\Runner\IssueTriggerResolver\Resolver;
use Symfony\Component\Config\Loader\FileLoader;
use Symfony\Component\Config\Loader\LoaderInterface;

if (interface_exists(Resolver::class) && class_exists(Resolution::class)) {
    /**
     * Makes the file being loaded by a config loader the caller of the deprecations triggered while loading it.
     */
    final class ConfigLoaderIssueTriggerResolver implements Resolver
    {
        /**
         * @param list<array{function: string, line?: int, file?: string, class?: class-string, type?: '->'|'::', args?: list<mixed>, object?: object}> $trace
         */
        public function resolve(array $trace, string $message): ?Resolution
        {
            if (!$callee = $trace[0]['file'] ?? null) {
                return null;
            }

            foreach ($trace as $frame) {
                // Deprecations raised while autoloading a class are not caused by the config
                if ('loadClass' === $frame['function']) {
                    return null;
                }

                if ('load' !== $frame['function'] || !is_a($frame['class'] ?? '', LoaderInterface::class, true)) {
                    continue;
                }

                if (null !== $caller = $this->loadedFile($frame)) {
                    return new Resolution($callee, $caller);
                }
            }

            return null;
        }

        private function loadedFile(array $frame): ?string
        {
            if (!\is_string($resource = $frame['args'][0] ?? null)) {
                return null;
            }

            if (!is_file($resource) && ($loader = $frame['object'] ?? null) instanceof FileLoader) {
                try {
                    $resource = $loader->getLocator()->locate($resource);
                } catch (\InvalidArgumentException) {
                    return null;
                }
            }

            return \is_string($resource) && is_file($resource) ? realpath($resource) : null;
        }
    }
} else {
    throw new \LogicException(\sprintf('You cannot use the "%s\\ConfigLoaderIssueTriggerResolver" class as PHPUnit 13.1 or higher is not installed.', __NAMESPACE__));
}
