<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Console\Question;

use Symfony\Component\Console\Exception\InvalidArgumentException;

/**
 * Represents a question that accepts file input (paste or path).
 *
 * @author Robin Chalas <robin.chalas@gmail.com>
 */
class FileQuestion extends Question
{
    public function __construct(
        string $question,
        private readonly bool $allowPaste = true,
        private readonly bool $allowPath = true,
        private readonly bool $multiple = false,
    ) {
        parent::__construct($question);

        if (!$allowPaste && !$allowPath) {
            throw new InvalidArgumentException('At least one of allowPaste or allowPath must be true.');
        }

        $this->setTrimmable(false);
    }

    public function isPasteAllowed(): bool
    {
        return $this->allowPaste;
    }

    public function isPathAllowed(): bool
    {
        return $this->allowPath;
    }

    /**
     * Whether a single answer may provide several files at once, e.g. by dragging
     * and dropping multiple files or by pasting space-separated paths.
     */
    public function isMultiple(): bool
    {
        return $this->multiple;
    }
}
