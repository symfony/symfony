<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Asset\VersionStrategy;

/**
 * Returns the same version for all assets.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class StaticVersionStrategy implements VersionStrategyInterface
{
    private string $format;

    /**
     * @param string $version Version number
     * @param string $format  Url format
     */
    public function __construct(
        private string $version,
        ?string $format = null,
    ) {
        $this->format = $format ?: '%s?%s';
    }

    public function getVersion(string $path): string
    {
        return $this->version;
    }

    public function applyVersion(string $path): string
    {
        $fragment = '';
        if (false !== $pos = strpos($path, '#')) {
            $fragment = substr($path, $pos);
            $path = substr($path, 0, $pos);
        }

        $format = str_contains($path, '?') ? str_replace(['%s?', '%1$s?'], ['%s&', '%1$s&'], $this->format) : $this->format;
        $versionized = \sprintf($format, ltrim($path, '/'), $this->getVersion($path)).$fragment;

        if ($path && '/' === $path[0]) {
            return '/'.$versionized;
        }

        return $versionized;
    }
}
