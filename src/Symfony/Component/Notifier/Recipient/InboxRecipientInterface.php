<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Recipient;

/**
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
interface InboxRecipientInterface extends RecipientInterface
{
    /**
     * Returns the identifier of the inbox of the recipient.
     *
     * Two recipients with the same identifier share an inbox. When several classes implement this interface, prefix the identifier, as in "customer-42".
     */
    public function getInboxId(): string;
}
