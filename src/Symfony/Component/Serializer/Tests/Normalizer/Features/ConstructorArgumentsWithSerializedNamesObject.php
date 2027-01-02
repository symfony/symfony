<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Tests\Normalizer\Features;

use Symfony\Component\Serializer\Attribute\SerializedName;

class ConstructorArgumentsWithSerializedNamesObject
{
    public function __construct(
        private string $body,
        #[SerializedName('sender_name')]
        private string $senderName,
        #[SerializedName('lang')]
        private string $locale,
    ) {
    }

    public function getBody(): string
    {
        return $this->body;
    }

    public function getSenderName(): string
    {
        return $this->senderName;
    }

    public function getLocale(): string
    {
        return $this->locale;
    }
}
