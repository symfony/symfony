<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\SchemaFragmentProvider;

use Symfony\Component\JsonSchema\Attribute\JsonSchemaFragment;

/**
 * Supplies keywords that are only known when the schema is generated, like the values of an enum stored in a database.
 *
 * A provider is referenced by name with the {@see JsonSchemaFragment} attribute and its fragment is added to the schema of the property or the parameter holding the attribute.
 * Each keyword of the fragment replaces the one of the generated schema as a whole, nested keywords are not merged.
 * The fragment is used as is: its keywords are not adapted to the dialect nor to the null syntax of the generated schema.
 * Only "enum" keeps null when the property or the parameter accepts it.
 *
 * Since a definition is built once per name in a document, the provider is called once for a property that is reached several times.
 *
 * @experimental
 */
interface SchemaFragmentProviderInterface
{
    /**
     * @param array<string, mixed> $context The context given to the attribute
     *
     * @return array<string, mixed>
     */
    public function getSchemaFragment(array $context = []): array;
}
