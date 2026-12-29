<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Extension\Core\DataMapper;

use Symfony\Component\Form\DataMapperInterface;
use Symfony\Component\Form\Exception\UnexpectedTypeException;

/**
 * Maps choices to/from checkbox forms.
 *
 * A {@link ChoiceListInterface} implementation is used to find the
 * corresponding string values for the choices. Each checkbox form whose "value"
 * option corresponds to any of the selected values is marked as selected.
 *
 * @author Bernhard Schussek <bschussek@gmail.com>
 */
class CheckboxListMapper implements DataMapperInterface
{
    public function mapDataToForms(mixed $choices, \Traversable $checkboxes): void
    {
        if (!\is_array($choices ??= [])) {
            throw new UnexpectedTypeException($choices, 'array');
        }

        $stringChoices = [];
        $intChoices = [];
        $otherChoices = [];
        foreach ($choices as $choice) {
            if (\is_string($choice)) {
                $stringChoices[$choice] = true;
            } elseif (\is_int($choice)) {
                $intChoices[$choice] = true;
            } else {
                $otherChoices[] = $choice;
            }
        }

        foreach ($checkboxes as $checkbox) {
            $value = $checkbox->getConfig()->getOption('value');
            $checkbox->setData(match (true) {
                \is_string($value) => isset($stringChoices[$value]),
                \is_int($value) => isset($intChoices[$value]),
                default => \in_array($value, $otherChoices, true),
            });
        }
    }

    public function mapFormsToData(\Traversable $checkboxes, mixed &$choices): void
    {
        if (!\is_array($choices)) {
            throw new UnexpectedTypeException($choices, 'array');
        }

        $values = [];

        foreach ($checkboxes as $checkbox) {
            if ($checkbox->getData()) {
                // construct an array of choice values
                $values[] = $checkbox->getConfig()->getOption('value');
            }
        }

        $choices = $values;
    }
}
