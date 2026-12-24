<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\PhpUnit\Tests\Fixtures\ConfigLoaderIssueTriggerResolver;

use Symfony\Component\Config\Loader\FileLoader;

final class DeprecatingLoader extends FileLoader
{
    public function load(mixed $resource, ?string $type = null): mixed
    {
        $this->locator->locate($resource);
        $this->parse();

        return null;
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return true;
    }

    private function parse(): void
    {
        trigger_error('The "legacy" option is deprecated.', \E_USER_DEPRECATED);
    }
}
