<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Messenger\Attribute;

/**
 * Keeps the messages of a class, of its children or of the classes implementing an interface out of the history.
 *
 * Use it for messages that are confidential or that must not be dispatched again.
 *
 * @author Oskar Stark <oskarstark@googlemail.com>
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ExcludeFromHistory
{
}
