<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\JsonSchema\Tests\Fixtures;

use Symfony\Component\Validator\Constraints as Assert;

class NormalizedNotBlank
{
    #[Assert\NotBlank(normalizer: [self::class, 'normalize'])]
    public string $label;

    #[Assert\NotBlank(normalizer: [self::class, 'normalize'])]
    public ?string $requiredLabel = null;

    #[Assert\NotBlank(allowNull: true, normalizer: [self::class, 'normalize'])]
    public ?string $optionalLabel = null;

    #[Assert\NotBlank(normalizer: [self::class, 'normalize'])]
    public bool $confirmed;

    /** @var list<string> */
    #[Assert\NotBlank(normalizer: [self::class, 'normalize'])]
    public array $tags;

    #[Assert\NotBlank]
    public string $reference;

    #[Assert\NotBlank(normalizer: [self::class, 'normalize'])]
    #[Assert\Length(min: 2)]
    public string $code;

    #[Assert\NotBlank(normalizer: [self::class, 'normalize'])]
    #[Assert\Email]
    public string $contact;

    public static function normalize(string $value): string
    {
        return '' === trim($value) ? 'Untitled' : trim($value);
    }
}
