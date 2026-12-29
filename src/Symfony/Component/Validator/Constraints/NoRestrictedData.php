<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Constraints;

use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Exception\ConstraintDefinitionException;
use Symfony\Component\Validator\Exception\LogicException;

/**
 * Validates that a value, usually a password, contains none of the given words or values of the validated object.
 *
 * @author Florent Morselli <florent.morselli@spomky-labs.com>
 */
#[\Attribute(\Attribute::TARGET_PROPERTY | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class NoRestrictedData extends Constraint
{
    public const RESTRICTED_DATA_ERROR = '61d4d62d-9414-414d-a1d9-d853e33e8475';

    protected const ERROR_NAMES = [
        self::RESTRICTED_DATA_ERROR => 'RESTRICTED_DATA_ERROR',
    ];

    public string $message = 'This password contains personal information or a forbidden word. Please use another password.';

    /**
     * @var list<string>
     */
    public array $words = [];

    /**
     * @var list<string>
     */
    public array $propertyPaths = [];

    /**
     * @param list<string>|null $words         Words the value must not contain, such as the name of the application
     * @param list<string>|null $propertyPaths Paths of the properties of the validated object whose values the value must not contain, such as "username" or "email"
     * @param string[]|null     $groups
     */
    public function __construct(?array $words = null, ?array $propertyPaths = null, ?string $message = null, ?array $groups = null, mixed $payload = null)
    {
        parent::__construct(null, $groups, $payload);

        $this->words = $words ?? $this->words;
        $this->propertyPaths = $propertyPaths ?? $this->propertyPaths;
        $this->message = $message ?? $this->message;

        if (!$this->words && !$this->propertyPaths) {
            throw new ConstraintDefinitionException(\sprintf('The "%s" constraint requires at least one of the "words" or "propertyPaths" options.', self::class));
        }

        if ($this->propertyPaths && !class_exists(PropertyAccess::class)) {
            throw new LogicException(\sprintf('The "%s" constraint requires the Symfony PropertyAccess component to use the "propertyPaths" option. Try running "composer require symfony/property-access".', self::class));
        }
    }
}
