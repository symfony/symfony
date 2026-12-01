<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\Types;

use Symfony\Component\Uid\Uuid;

final class UuidType extends AbstractUidType
{
    public const NAME = 'uuid';

    /**
     * @deprecated since Symfony 8.3, use the NAME constant instead
     */
    public function getName(): string
    {
        trigger_deprecation('symfony/doctrine-bridge', '8.3', 'Method "%s::getName()" is deprecated, use the "%1$s::NAME" constant instead.', self::class);

        return self::NAME;
    }

    protected function getUidClass(): string
    {
        return Uuid::class;
    }
}
