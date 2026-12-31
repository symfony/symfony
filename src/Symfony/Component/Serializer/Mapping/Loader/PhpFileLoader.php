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

/**
 * PHP File Loader.
 */
class PhpFileLoader extends FileLoader
{
    use ArrayClassMetadataLoaderTrait;

    public function __construct(string $file)
    {
        parent::__construct(self::resolveFile($file));
    }

    /**
     * @return array<class-string, array>
     */
    private function loadClasses(): array
    {
        if (!stream_is_local($this->file)) {
            throw new MappingException(\sprintf('This is not a local file "%s".', $this->file));
        }

        $file = $this->file;
        // the closure forbids access to the private scope in the included file
        $classes = \Closure::bind(static function () use ($file) {
            return require $file;
        }, null, null)();

        if (!\is_array($classes)) {
            throw new MappingException(\sprintf('The file "%s" must return an array.', $this->file));
        }

        return $classes;
    }

    private static function resolveFile(string $file): string
    {
        if (false !== $resolved = realpath($file)) {
            return $resolved;
        }

        if (!is_file($file)) {
            return $file;
        }

        if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.\\-]*://#', $file)) {
            return $file;
        }

        throw new MappingException(\sprintf('The mapping file "%s" cannot be resolved.', $file));
    }
}
