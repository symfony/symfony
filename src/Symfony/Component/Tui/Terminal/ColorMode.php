<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Terminal;

use Symfony\Component\Tui\Style\Color;

/**
 * The colors a terminal supports.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
enum ColorMode
{
    /** The 16 basic colors */
    case Ansi4;

    /** The palette of 256 colors */
    case Ansi8;

    /** True colors */
    case Ansi24;

    /**
     * Detects the color mode from the COLORTERM and TERM environment variables, 16 colors when they do not tell.
     *
     * @internal
     */
    public static function fromEnvironment(): self
    {
        foreach (['COLORTERM', 'TERM'] as $name) {
            $value = strtolower((string) getenv($name));

            if (str_contains($value, 'truecolor')) {
                return self::Ansi24;
            }

            if (str_contains($value, '256color')) {
                return self::Ansi8;
            }
        }

        return self::Ansi4;
    }

    /**
     * Replaces the colors that the terminal does not support by similar ones that it does, in the SGR sequences of an output.
     *
     * @internal
     */
    public function reduce(string $output): string
    {
        if (self::Ansi24 === $this || !preg_match('/[345]8[;:][25][;:]/', $output)) {
            return $output;
        }

        $sequences = [];

        return preg_replace_callback('/\e\[([\d;:]*[345]8[;:][25][;:][\d;:]*)m/', function (array $match) use (&$sequences): string {
            return $sequences[$match[1]] ??= "\e[".$this->reduceParameters($match[1]).'m';
        }, $output) ?? $output;
    }

    private function reduceParameters(string $parameters): string
    {
        $parameters = explode(';', $parameters);
        $reduced = [];

        for ($i = 0, $count = \count($parameters); $i < $count; ++$i) {
            // 38:5:N, 38:2:R:G:B and 38:2:ID:R:G:B are one parameter; 38;5;N and 38;2;R;G;B are several
            if ($hasColons = str_contains($parameters[$i], ':')) {
                $color = explode(':', $parameters[$i]);
                if ('2' === $color[1] && isset($color[5])) {
                    array_splice($color, 2, 1);
                }
            } else {
                $color = \array_slice($parameters, $i, '2' === ($parameters[$i + 1] ?? null) ? 5 : 3);
            }

            if (!\in_array($color[0], ['38', '48', '58'], true) || !match ($color[1] ?? null) {
                '2' => isset($color[4]),
                '5' => isset($color[2]),
                default => false,
            }) {
                $reduced[] = $parameters[$i];
                continue;
            }

            $index = '5' === $color[1] ? min(255, (int) $color[2]) : null;
            if (null !== $index && self::Ansi8 === $this) {
                $reduced[] = $hasColons ? $parameters[$i] : implode(';', $color);
            } else {
                $index = self::Ansi4 === $this && null !== $index && $index < 16 ? $index : $this->findClosest(...null !== $index ? array_values(Color::palette($index)->toRgb()) : array_map(static fn (string $value): int => min(255, (int) $value), \array_slice($color, 2, 3)));
                $reduced[] = match (true) {
                    // Underlines have no code for the basic colors
                    self::Ansi8 === $this, '58' === $color[0] => implode($hasColons ? ':' : ';', [$color[0], '5', $index]),
                    default => (string) ($index + ('38' === $color[0] ? 30 : 40) + ($index < 8 ? 0 : 52)),
                };
            }

            if (!$hasColons) {
                $i += \count($color) - 1;
            }
        }

        return implode(';', $reduced);
    }

    /**
     * @return int<0, 255> An index of the palette
     */
    private function findClosest(int $r, int $g, int $b): int
    {
        if (self::Ansi8 === $this) {
            // The closest of the 6x6x6 cube, whose levels are 0, 95, 135, 175, 215 and 255, and of the 24 shades of gray from 8 to 238
            $levels = array_map(static fn (int $value): int => $value < 48 ? 0 : ($value < 115 ? 1 : intdiv($value - 35, 40)), [$r, $g, $b]);
            $cube = 16 + 36 * $levels[0] + 6 * $levels[1] + $levels[2];
            $gray = 232 + max(0, min(23, (int) round((($r + $g + $b) / 3 - 8) / 10)));

            return self::distance($gray, $r, $g, $b) < self::distance($cube, $r, $g, $b) ? $gray : $cube;
        }

        // By hue, as terminals do not agree on the values of the basic colors; black, a gray or white when it hardly shows
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $delta = $max - $min;
        if ($max < 64) {
            return 0;
        }
        if ($min >= 192 || $delta < 32) {
            // By default, terminals draw bright black between #555555 and #7f7f7f, and white between #aaaaaa and #e5e5e5
            return $max < 160 ? 8 : ($min < 224 ? 7 : 15);
        }

        $hue = match ($max) {
            $r => ($g - $b) / $delta,
            $g => ($b - $r) / $delta + 2,
            default => ($r - $g) / $delta + 4,
        };

        // Magenta, red, yellow, green, cyan, blue, magenta
        return [5, 1, 3, 2, 6, 4, 5][(int) round($hue) + 1];
    }

    private static function distance(int $index, int $r, int $g, int $b): int
    {
        $color = Color::palette($index)->toRgb();

        return ($color['r'] - $r) ** 2 + ($color['g'] - $g) ** 2 + ($color['b'] - $b) ** 2;
    }
}
