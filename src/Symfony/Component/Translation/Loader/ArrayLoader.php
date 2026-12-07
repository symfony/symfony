<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Loader;

use Symfony\Component\Translation\MessageCatalogue;

/**
 * ArrayLoader loads translations from a PHP array.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class ArrayLoader implements LoaderInterface
{
    public function load(mixed $resource, string $locale, string $domain = 'messages'): MessageCatalogue
    {
        $messages = [];
        $this->flatten($resource, '', $messages);

        return new MessageCatalogue($locale, $messages ? [$domain => $messages] : []);
    }

    /**
     * Flattens an nested array of translations.
     *
     * The scheme used is:
     *   'key' => ['key2' => ['key3' => 'value']]
     * Becomes:
     *   'key.key2.key3' => 'value'
     */
    private function flatten(array $messages, string $prefix, array &$result): void
    {
        foreach ($messages as $key => $value) {
            if (\is_array($value)) {
                $this->flatten($value, $prefix.$key.'.', $result);
            } elseif (null !== $value) {
                $result[$prefix.$key] = $value;
            }
        }
    }
}
