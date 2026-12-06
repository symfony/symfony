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

use Symfony\Component\VarDumper\Cloner\Cursor;
use Symfony\Component\VarDumper\Cloner\Data;
use Symfony\Component\VarDumper\Dumper\CliDumper;

/**
 * @author Peter Dietrich <pd@pd-it.de>
 *
 * @internal
 */
final class TuiDumpRenderer extends CliDumper
{
    /** @var list<TuiDumpNode> */
    private array $roots = [];
    /** @var list<TuiDumpNode> */
    private array $parents = [];
    private bool $closing = false;
    private ?string $copyText = null;

    public function __construct()
    {
        parent::__construct();

        // Match the HTML dumper's dark palette while keeping terminal color output.
        $this->setColors(true);
        $this->setStyles([
            'default' => '0;38;2;255;132;0',
            'num' => '1;38;2;18;153;218',
            'str' => '1;38;2;86;219;58',
            'note' => '38;2;18;153;218',
            'ref' => '38;2;160;160;160',
            'public' => '97',
            'protected' => '97',
            'private' => '97',
            'meta' => '38;2;183;41;217',
            'key' => '38;2;86;219;58',
            'index' => '38;2;18;153;218',
        ]);
    }

    public function render(Data $data): TuiDumpNode
    {
        $this->roots = $this->parents = [];
        try {
            $this->dump($data, $this->collectLine(...));

            return $this->buildTree($this->roots);
        } finally {
            $this->roots = $this->parents = [];
            $this->closing = false;
        }
    }

    public function dumpScalar(Cursor $cursor, string $type, string|int|float|bool|null $value): void
    {
        $this->copyText = match ($type) {
            'NULL' => 'null',
            'boolean' => $value ? 'true' : 'false',
            'integer' => (string) $value,
            'double' => json_encode($value, \JSON_PRESERVE_ZERO_FRACTION) ?: (string) $value,
            default => null,
        };
        try {
            parent::dumpScalar($cursor, $type, $value);
        } finally {
            $this->copyText = null;
        }
    }

    public function dumpString(Cursor $cursor, string $str, bool $bin, int $cut): void
    {
        $this->copyText = $str;
        try {
            parent::dumpString($cursor, $str, $bin, $cut);
        } finally {
            $this->copyText = null;
        }
    }

    public function enterHash(Cursor $cursor, int $type, string|int|null $class, bool $hasChild): void
    {
        parent::enterHash($cursor, $type, $class, $hasChild);
        if ($hasChild && !$cursor->skipChildren) {
            $parent = end($this->parents);
            $node = $parent ? end($parent->children) : end($this->roots);
            // The opening line is collected synchronously by the parent dumper.
            \assert(false !== $node);
            $this->parents[] = $node;
        }
    }

    public function leaveHash(Cursor $cursor, int $type, string|int|null $class, bool $hasChild, int $cut): void
    {
        $this->closing = $hasChild && !$cursor->skipChildren;
        parent::leaveHash($cursor, $type, $class, $hasChild, $cut);
        if ($this->closing) {
            array_pop($this->parents);
            $this->closing = false;
        }
    }

    protected function style(string $style, string $value, array $attr = []): string
    {
        // Dump data supplies both the value and its attributes.
        unset($attr['href'], $attr['file']);

        return parent::style($style, $value, $attr);
    }

    /**
     * @param list<TuiDumpNode> $roots
     */
    private function buildTree(array $roots): TuiDumpNode
    {
        $root = $roots[0] ?? new TuiDumpNode('');
        if (1 < \count($roots)) {
            $root->children = \array_slice($roots, 1);
        }

        return $root;
    }

    private function collectLine(string $line, int $depth): void
    {
        if ($depth < 0) {
            return;
        }

        $node = new TuiDumpNode($line, $this->copyText);
        if (!$parent = end($this->parents)) {
            $this->roots[] = $node;
        } elseif ($this->closing) {
            $parent->closing = $node;
        } else {
            $parent->children[] = $node;
        }
    }
}
