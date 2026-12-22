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

class NestedConstraints
{
    /** @var list<string> */
    #[Assert\All([new Assert\NotBlank(), new Assert\Length(max: 10)])]
    public array $tags;

    /** @var array<string, int> */
    #[Assert\All(new Assert\Range(min: 1, max: 5))]
    public array $ratingsByReviewer;

    /** @var list<string|null>|null */
    #[Assert\All(new Assert\NotNull())]
    public ?array $aliases = null;

    /** @var list<Author> */
    #[Assert\All(new Assert\NotNull())]
    public array $authors;

    /** @var list<Author> */
    #[Assert\All(new Assert\Blank())]
    public array $blankAuthors;

    /** @var list<list<Author>> */
    #[Assert\All(new Assert\All(new Assert\Blank()))]
    public array $blankAuthorGroups;

    /** @var array{name: string} */
    #[Assert\All(new Assert\Length(max: 10))]
    public array $sealedShape;

    /** @var array{name: string, ...<string, string>} */
    #[Assert\All(new Assert\Length(max: 10))]
    public array $openShape;

    /** @var list<list<string>> */
    #[Assert\All(new Assert\All(new Assert\Length(max: 3)))]
    public array $matrix;

    #[Assert\AtLeastOneOf([new Assert\Length(max: 3), new Assert\Email()])]
    public string $handle;

    #[Assert\AtLeastOneOf([new Assert\Length(max: 3), new Assert\Callback(callback: 'strlen')])]
    public string $undescribableHandle;

    #[Assert\AtLeastOneOf([new Assert\IsNull(groups: ['Other']), new Assert\Range(min: 1)])]
    public ?int $groupedAtLeastOneOf = null;

    #[Assert\AtLeastOneOf([new Assert\NotNull(), new Assert\Email()])]
    public ?string $optionalHandle = null;

    #[Assert\AtLeastOneOf([new Assert\EqualTo('x'), new Assert\EqualTo('y')])]
    public ?string $eitherValue = null;

    #[Assert\AtLeastOneOf([new Assert\Type('string'), new Assert\Type('int')])]
    public ?Author $typedAuthor = null;

    #[Assert\AtLeastOneOf([new Assert\Sequentially([new Assert\Regex('/^a$/', groups: ['Other'])], groups: ['Default', 'Other']), new Assert\Regex('/^b$/')])]
    public string $emptyAtLeastOneOf;

    /** @var array<string, int> */
    #[Assert\AtLeastOneOf([new Assert\All(new Assert\Positive()), new Assert\Count(min: 2)])]
    public array $mapAtLeastOneOf;

    /** @var array<string, string> */
    #[Assert\Collection(
        fields: [
            'street' => new Assert\Length(min: 3),
            'city' => [new Assert\NotNull(), new Assert\Length(max: 50)],
            'zip' => new Assert\Optional(new Assert\Length(max: 10)),
        ],
    )]
    public array $address;

    /** @var array<string, string>|null */
    #[Assert\Collection(fields: ['label' => new Assert\Length(max: 5)], allowExtraFields: true, allowMissingFields: true)]
    public ?array $openCollection = null;

    /** @var array{name: string, nickname?: string} */
    #[Assert\Collection(fields: ['name' => new Assert\Length(min: 1), 'nickname' => new Assert\Optional(), 'age' => new Assert\Optional()])]
    public array $shapeCollection;

    /** @var list<string> */
    #[Assert\Collection(fields: ['name' => new Assert\Length(min: 1)])]
    public array $listCollection;

    #[Assert\Collection(fields: ['name' => new Assert\Length(min: 1)])]
    public array $untypedCollection;

    /** @var array<string, list<string>> */
    #[Assert\Collection(fields: ['tags' => new Assert\All(new Assert\Length(max: 3))])]
    public array $nestedCollection;

    /** @var array{author: Author} */
    #[Assert\Collection(fields: ['author' => new Assert\IsNull()])]
    public array $referenceCollection;

    #[Assert\Type('string')]
    public mixed $anything;

    #[Assert\Type(['int', 'string'])]
    public mixed $intOrString;

    #[Assert\Type('string'), Assert\NotNull]
    public mixed $requiredString;

    #[Assert\Type('int')]
    public float $wholeNumber;

    #[Assert\Type('numeric')]
    public ?int $numericInt = null;

    #[Assert\Type(\DateTimeInterface::class)]
    public mixed $date;

    #[Assert\Type('object')]
    public mixed $object;

    #[Assert\Type('null')]
    public mixed $nothing;

    #[Assert\Type('bool')]
    public int $mismatched;
}
