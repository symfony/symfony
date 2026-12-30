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

class TicketWithInvalidSchemaFiles
{
    public function relative(#[JsonSchemaFile('schema/priority.fragment.json')] string $priority): void
    {
    }

    public function missing(#[JsonSchemaFile(__DIR__.'/schema/missing.json')] string $priority): void
    {
    }

    public function notJson(#[JsonSchemaFile(__FILE__)] string $priority): void
    {
    }

    public function notAnObject(#[JsonSchemaFile(__DIR__.'/schema/list.fragment.json')] string $priority): void
    {
    }
}
