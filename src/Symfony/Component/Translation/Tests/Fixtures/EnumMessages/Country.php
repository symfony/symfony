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

use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

enum Country: string implements TranslatableInterface
{
    case France = 'fr';
    case Kosovo = 'xk';
    case Other = 'other';

    private const DEFAULT = self::Other;

    public function trans(TranslatorInterface $translator, ?string $locale = null): string
    {
        return match ($this) {
            self::Kosovo, self::DEFAULT => $translator->trans('country.'.$this->value, [], null, $locale),
            default => \Locale::getDisplayRegion('-'.$this->value, $locale),
        };
    }

    public function group(TranslatorInterface $translator, self $home, Size $size): string
    {
        return match ($this) {
            self::France => $translator->trans('country_group.home'),
            default => match ($size) {
                Size::Small => $translator->trans('country_group.'.$this->value.'.'.$size->name),
                $home => $translator->trans('country_dynamic.'.$size->name),
                default => $translator->trans('country_default.'.$size->name, [
                    'sizes' => \array_map(static fn (Size $size) => $translator->trans('country_size.'.$size->name), Size::cases()),
                ]),
            },
        };
    }
}
