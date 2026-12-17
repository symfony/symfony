<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Form\Extension\Core\DataTransformer;

use Symfony\Component\Form\Exception\TransformationFailedException;

/**
 * Transforms between a normalized format and a localized money string.
 *
 * @author Bernhard Schussek <bschussek@gmail.com>
 * @author Florian Eckerstorfer <florian@eckerstorfer.org>
 */
class MoneyToLocalizedStringTransformer extends NumberToLocalizedStringTransformer
{
    private readonly int $divisor;

    public function __construct(
        ?int $scale = 2,
        ?bool $grouping = true,
        ?int $roundingMode = \NumberFormatter::ROUND_HALFUP,
        ?int $divisor = 1,
        ?string $locale = null,
        private readonly string $input = 'float',
    ) {
        parent::__construct($scale ?? 2, $grouping ?? true, $roundingMode, $locale);

        $this->divisor = $divisor ?? 1;
    }

    public function transform(mixed $value): string
    {
        if (null !== $value && '' !== $value && 1 !== $this->divisor) {
            if (!is_numeric($value)) {
                throw new TransformationFailedException('Expected a numeric.');
            }
            $value /= $this->divisor;
        }

        return parent::transform($value);
    }

    public function reverseTransform(mixed $value): int|float|null
    {
        $value = parent::reverseTransform($value);
        if (null !== $value) {
            $amount = $value;
            $value *= $this->divisor;

            if (1 !== $this->divisor && abs($value) < 1e15) {
                // keep 15 significant digits to avoid rounding errors, similar to bcmul()
                $value = (float) \sprintf('%.15H', $value);
            } elseif ('integer' === $this->input && 1 !== $this->divisor && \is_float($value)) {
                // Before PHP 8.4, round() leaves values of this magnitude unchanged.
                $rounded = $value > 0 ? ceil($value) : floor($value);
                if ($rounded / $this->divisor === $amount) {
                    $value = $rounded;
                }
            }

            if ('integer' !== $this->input) {
                return (float) $value;
            }

            if (\is_float($value) && ($value >= \PHP_INT_MAX || $value < \PHP_INT_MIN)) {
                throw new TransformationFailedException(\sprintf('Cannot cast "%s" to an integer. Try setting the input to "float" instead.', $value));
            }

            $value = (int) $value;
        }

        return $value;
    }
}
