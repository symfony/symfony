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

class Order
{
    public string $name = 'not an enum';
    public ?Size $size = null;

    public function getStatus(): OrderStatus
    {
        return OrderStatus::Paid;
    }

    public function summarize(TranslatorInterface $translator, MissingEnum $missing): void
    {
        $status = $this->getStatus();

        $translator->trans('variable.'.$status->value);
        $translator->trans('property.'.$this->size?->name);
        $translator->trans('case.'.OrderStatus::Paid->value);
        $translator->trans('pure.'.$this->size->value);
        $translator->trans('object.'.$this->name);
        $translator->trans('missing.'.$missing->name);
        $translator->trans($status->description());
    }
}
