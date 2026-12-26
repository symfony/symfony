<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\Tests\Fixtures;

use Symfony\Component\JsonSchema\Attribute\JsonSchemaFile;
use Symfony\Component\JsonSchema\Attribute\JsonSchemaFragment;

class ShipmentWithSchemaAttributes
{
    #[JsonSchemaFile(__DIR__.'/schema/address.fragment.json')]
    public Author $sender;

    #[JsonSchemaFile(__DIR__.'/schema/address.fragment.json')]
    public ?Author $recipient = null;

    #[JsonSchemaFragment('carrier')]
    public ?string $carrier = null;

    public function ship(
        #[JsonSchemaFile(__DIR__.'/schema/address.fragment.json')]
        ?Author $recipient,
        #[JsonSchemaFragment('carrier')]
        ?string $carrier = null,
    ): void {
    }
}
