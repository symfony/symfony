<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Tests\Fixtures\RelativeConstants;

use Symfony\Contracts\Translation\TranslatorInterface;

class NotifierWithMissingParent extends MissingNotifier
{
    private const SUBJECT = 'message from a class that cannot be loaded';

    public function notify(TranslatorInterface $translator): void
    {
        $translator->trans(self::SUBJECT);
        $translator->trans('message after the constant');
    }
}
