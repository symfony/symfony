<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Config\Resource;

use Symfony\Component\Config\ResourceCheckerInterface;

/**
 * Resource checker for instances of SelfCheckingResourceInterface.
 *
 * As these resources perform the actual check themselves, we can provide
 * this class as a standard way of validating them.
 *
 * @author Matthias Pigulla <mp@webfactory.de>
 */
class SelfCheckingResourceChecker implements ResourceCheckerInterface
{
    // Common shared cache, because this checker can be used in different
    // situations. For example, when using the full stack framework, the router
    // and the container have their own cache. But they may check the very same
    // resources. Results are grouped by the timestamp of the cache they were
    // checked against, under the '' key for GlobResource results, and only
    // the most recently used timestamps are kept: every cache rebuild checks
    // the same resources against a new timestamp, so keeping the results of
    // all past timestamps would grow without bound in long-running processes.
    private static array $cache = [];

    public function supports(ResourceInterface $metadata): bool
    {
        return $metadata instanceof SelfCheckingResourceInterface;
    }

    /**
     * @param SelfCheckingResourceInterface $resource
     */
    public function isFresh(ResourceInterface $resource, int $timestamp): bool
    {
        if (!$resource instanceof GlobResource) {
            if (!isset(self::$cache[$timestamp])) {
                self::$cache[$timestamp] = [];

                // a handful of caches (container, router, ...) coexist in a
                // process; evict the least recently used timestamps beyond that
                while (8 < \count(self::$cache) - (isset(self::$cache['']) ? 1 : 0)) {
                    foreach (self::$cache as $oldest => $_) {
                        if ('' !== $oldest) {
                            unset(self::$cache[$oldest]);
                            break;
                        }
                    }
                }
            } elseif ($timestamp !== array_key_last(self::$cache)) {
                $results = self::$cache[$timestamp];
                unset(self::$cache[$timestamp]);
                self::$cache[$timestamp] = $results;
            }

            return self::$cache[$timestamp][(string) $resource] ??= $resource->isFresh($timestamp);
        }

        // a GlobResource compares hashes, not timestamps: a fresh result is valid for any cache written before the scan
        $key = hash('xxh128', serialize($resource));

        if ($timestamp < (self::$cache[''][$key] ?? 0)) {
            return true;
        }

        $time = time();

        if ($fresh = $resource->isFresh($timestamp)) {
            if (!isset(self::$cache[''][$key]) && 1000 < \count(self::$cache[''] ?? [])) {
                // stop memory leak if there are many glob resources
                self::$cache[''] = \array_slice(self::$cache[''], 500, null, true);
            }
            self::$cache[''][$key] = $time;
        }

        return $fresh;
    }
}
