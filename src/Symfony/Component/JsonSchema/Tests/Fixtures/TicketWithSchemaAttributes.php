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

use Symfony\Component\JsonSchema\Attribute\JsonSchemaConstraint;
use Symfony\Component\JsonSchema\Attribute\JsonSchemaFile;
use Symfony\Component\JsonSchema\Attribute\JsonSchemaFragment;

class TicketWithSchemaAttributes
{
    #[JsonSchemaFile(__DIR__.'/schema/priority.fragment.json')]
    public string $priority;

    #[JsonSchemaFragment('status', ['scope' => 'ticket'])]
    public string $status;

    // declared in reverse, to show that the order of the attributes does not matter
    #[JsonSchemaFragment('status')]
    #[JsonSchemaFile(__DIR__.'/schema/priority.fragment.json')]
    #[JsonSchemaConstraint(enum: ['a', 'b', 'c', 'd'], description: 'The severity.', required: true)]
    public string $severity;
}
