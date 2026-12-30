<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\Attribute;

/**
 * Adds the keywords of a JSON Schema file to the schema of a property or a parameter.
 *
 * Each keyword of the file replaces the one of the generated schema as a whole, nested keywords are not merged.
 * The schema of the file is used as is: its keywords are not adapted to the dialect nor to the null syntax of the generated schema.
 * Only "enum" keeps null when the property or the parameter accepts it.
 * The file is decoded to arrays: an empty object, e.g. in "default", "const", "enum" or "examples", becomes an empty array in the generated schema.
 *
 * @experimental
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_PARAMETER)]
final class JsonSchemaFile
{
    /**
     * @param string $path The absolute path of a JSON file holding a schema object, e.g. __DIR__.'/schema/address.json'
     */
    public function __construct(
        public readonly string $path,
    ) {
    }
}
