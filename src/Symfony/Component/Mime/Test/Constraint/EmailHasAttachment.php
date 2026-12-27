<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Test\Constraint;

use PHPUnit\Framework\Constraint\Constraint;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\RawMessage;

final class EmailHasAttachment extends Constraint
{
    public function __construct(
        private string $filename,
        private ?string $contentType = null,
    ) {
    }

    public function toString(): string
    {
        return \sprintf('has attachment "%s"', $this->filename).(null === $this->contentType ? '' : \sprintf(' of type "%s"', $this->contentType));
    }

    /**
     * @param RawMessage $message
     */
    protected function matches($message): bool
    {
        if (!$message instanceof Email) {
            throw new \LogicException('Unable to test a message attachment on a RawMessage or Message instance.');
        }

        return array_any($message->getAttachments(), fn (DataPart $part) => $this->filename === $part->getFilename() && (null === $this->contentType || !strcasecmp($this->contentType, $part->getContentType())));
    }

    /**
     * @param Email $message
     */
    protected function failureDescription($message): string
    {
        $attachments = array_map(static fn (DataPart $part) => \sprintf('"%s" (%s)', $part->getFilename(), $part->getContentType()), $message->getAttachments());

        return \sprintf('the Email %s, %s', $this->toString(), $attachments ? 'attachments found: '.implode(', ', $attachments) : 'no attachments found');
    }
}
