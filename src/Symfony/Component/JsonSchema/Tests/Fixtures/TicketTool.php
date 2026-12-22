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

class TicketTool
{
    public function __invoke(
        #[JsonSchemaFile(__DIR__.'/schema/priority.fragment.json')]
        string $priority,
        #[JsonSchemaFragment('status', ['scope' => 'tool'])]
        ?string $status = null,
    ): void {
    }
}
