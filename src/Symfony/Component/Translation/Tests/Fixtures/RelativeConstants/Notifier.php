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

use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Contracts\Translation\TranslatorInterface;

class Notifier extends AbstractNotifier
{
    public const BLANK_NAME = 'constraint message from "self"';
    protected const SUBJECT = 'message from "self"';
    protected const BODY = 'message from "static"';
    private const DOMAIN = 'emails';

    #[Assert\NotBlank(message: self::BLANK_NAME)]
    public string $name;

    public function notify(TranslatorInterface $translator): void
    {
        $translator->trans(self::SUBJECT, [], self::DOMAIN);
        $translator->trans(static::BODY, [], self::DOMAIN);
        new TranslatableMessage(parent::SUBJECT, [], self::DOMAIN);

        new class($translator) {
            private const SUBJECT = 'message from an anonymous class';

            public function __construct(TranslatorInterface $translator)
            {
                $translator->trans(self::SUBJECT);
            }
        };
    }
}
