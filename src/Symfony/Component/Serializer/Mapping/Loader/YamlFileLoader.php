<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Mapping\Loader;

use Symfony\Component\Serializer\Exception\MappingException;
use Symfony\Component\Yaml\Parser;
use Symfony\Component\Yaml\Yaml;

/**
 * YAML File Loader.
 *
 * @author Kévin Dunglas <dunglas@gmail.com>
 */
class YamlFileLoader extends FileLoader
{
    use ArrayClassMetadataLoaderTrait;

    private ?Parser $yamlParser = null;

    /**
     * @return array<class-string, array>
     */
    private function loadClasses(): array
    {
        if (!stream_is_local($this->file)) {
            throw new MappingException(\sprintf('This is not a local file "%s".', $this->file));
        }

        $this->yamlParser ??= new Parser();

        $classes = $this->yamlParser->parseFile($this->file, Yaml::PARSE_CONSTANT);

        if (!$classes) {
            return [];
        }

        if (!\is_array($classes)) {
            throw new MappingException(\sprintf('The file "%s" must contain a YAML array.', $this->file));
        }

        return $classes;
    }
}
