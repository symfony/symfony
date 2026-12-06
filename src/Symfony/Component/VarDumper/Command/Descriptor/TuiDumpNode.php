<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\VarDumper\Command\Descriptor;

/**
 * @author Peter Dietrich <pd@pd-it.de>
 *
 * @internal
 */
final class TuiDumpNode
{
    /** @var list<self> */
    public array $children = [];
    public ?self $closing = null;
    public bool $expanded = false;
    public string $context = '';

    public function contains(?self $node): bool
    {
        if (null === $node) {
            return false;
        }
        if ($this === $node || $this->closing === $node) {
            return true;
        }
        foreach ($this->children as $child) {
            if ($child->contains($node)) {
                return true;
            }
        }

        return false;
    }

    public function __construct(
        public readonly string $label,
        public readonly ?string $copyText = null,
    ) {
    }
}
