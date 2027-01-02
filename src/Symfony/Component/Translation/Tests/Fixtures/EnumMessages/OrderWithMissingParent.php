<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Tests\Fixtures\EnumMessages;

use Symfony\Contracts\Translation\TranslatorInterface;

class OrderWithMissingParent extends MissingOrder
{
    public function summarize(TranslatorInterface $translator): void
    {
        $translator->trans('unloadable.'.$this->name);
    }
}
