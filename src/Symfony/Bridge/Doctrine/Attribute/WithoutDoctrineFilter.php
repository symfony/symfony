<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bridge\Doctrine\Attribute;

/**
 * Suspends a Doctrine SQL filter while the controller runs.
 *
 * The filter is suspended before the arguments of the controller are resolved, so that entities mapped from the request are loaded without it.
 * It is restored with its parameters once the controller returned its response, and suspended again while a streamed response is sent.
 *
 * Sub-requests made by the controller or its template use the same entity manager, so the filter is suspended for them too.
 */
#[\Attribute(\Attribute::IS_REPEATABLE | \Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
class WithoutDoctrineFilter
{
    /**
     * @param string      $name          The name of the filter, as configured in the entity manager
     * @param string|null $objectManager The name of the entity manager the filter belongs to; null means the default one
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $objectManager = null,
    ) {
    }
}
