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

use Symfony\Component\JsonSchema\SchemaFragmentProvider\SchemaFragmentProviderInterface;

class RecordingSchemaFragmentProvider implements SchemaFragmentProviderInterface
{
    /**
     * @var list<array<string, mixed>>
     */
    public array $contexts = [];

    /**
     * @param array<string, mixed> $fragment
     */
    public function __construct(
        private readonly array $fragment,
    ) {
    }

    public function getSchemaFragment(array $context = []): array
    {
        $this->contexts[] = $context;

        return $this->fragment;
    }
}
