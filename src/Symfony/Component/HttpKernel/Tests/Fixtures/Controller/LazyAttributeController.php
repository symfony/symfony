<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpKernel\Tests\Fixtures\Controller;

use Symfony\Component\VarExporter\LazyObjectInterface;

class LazyAttributeController extends AttributeController implements LazyObjectInterface
{
    public function __invoke()
    {
    }

    public function action(string $baz)
    {
    }

    public function isLazyObjectInitialized(bool $partial = false): bool
    {
        return true;
    }

    public function initializeLazyObject(): object
    {
        return $this;
    }

    public function resetLazyObject(): bool
    {
        return false;
    }
}
