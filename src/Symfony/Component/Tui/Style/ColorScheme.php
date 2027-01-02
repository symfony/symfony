<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Style;

/**
 * Whether the background of the terminal is light or dark.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
enum ColorScheme
{
    case Light;
    case Dark;
}
