<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Tests\Fixtures\AsFormType;

use Symfony\Component\Form\Attribute\AsFormType;
use Symfony\Component\Form\Attribute\FormField;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\FormInterface;

#[AsFormType(options: [
    'empty_data' => static function (FormInterface $form): PaletteData {
        $palette = new PaletteData();
        $palette->name = 'Untitled';

        return $palette;
    },
])]
class PaletteData
{
    #[FormField]
    public ?string $name = null;

    #[FormField(ChoiceType::class, [
        'choices' => ['red', 'blue'],
        'choice_label' => static function (string $choice): string {
            return strtoupper($choice);
        },
    ])]
    public ?string $primary = null;

    #[FormField(CollectionType::class, [
        'entry_type' => ChoiceType::class,
        'entry_options' => [
            'choices' => ['red', 'blue'],
            'choice_label' => static function (string $choice): string {
                return ucfirst($choice);
            },
        ],
    ])]
    public array $accents = [];
}
