<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Intl\Data\Bundle\Reader;

use Symfony\Component\Intl\Data\Util\RecursiveArrayAccess;
use Symfony\Component\Intl\Exception\MissingResourceException;
use Symfony\Component\Intl\Exception\OutOfBoundsException;
use Symfony\Component\Intl\Exception\ResourceBundleNotFoundException;
use Symfony\Component\Intl\Locale;

/**
 * Default implementation of {@link BundleEntryReaderInterface}.
 *
 * @author Bernhard Schussek <bschussek@gmail.com>
 *
 * @see BundleEntryReaderInterface
 *
 * @internal
 */
class BundleEntryReader implements BundleEntryReaderInterface
{
    /**
     * A mapping of locale aliases to locales.
     */
    private array $localeAliases = [];

    /**
     * A mapping of locales to their parent locale.
     */
    private array $localeParents = [];

    /**
     * A cache of the fallback locales of locales that have several subtags.
     */
    private array $fallbackLocales = [];

    /**
     * Creates an entry reader based on the given resource bundle reader.
     */
    public function __construct(
        private readonly BundleReaderInterface $reader,
    ) {
    }

    /**
     * Stores a mapping of locale aliases to locales.
     *
     * This mapping is used when reading entries and merging them with their
     * fallback locales. If an entry is read for a locale alias (e.g. "mo")
     * that points to a locale with a fallback locale ("ro_MD"), the reader
     * can continue at the correct fallback locale ("ro").
     *
     * @param array $localeAliases A mapping of locale aliases to locales
     */
    public function setLocaleAliases(array $localeAliases): void
    {
        $this->localeAliases = $localeAliases;
    }

    /**
     * Stores a mapping of locales to their parent locale.
     *
     * ICU does not always derive the parent locale by removing the last subtag
     * of a locale: "nb" inherits from "no" and "en_GB" from "en_001". This
     * mapping is used when merging an entry with its fallback locales, so that
     * the reader continues at the right locale.
     *
     * A parent of "root" is ignored, as the root locale carries no localized
     * names. Such locales keep using the default fallback chain.
     *
     * @param array $localeParents A mapping of locales to their parent locale
     */
    public function setLocaleParents(array $localeParents): void
    {
        $this->localeParents = array_filter($localeParents, static fn ($parent) => 'root' !== $parent);
    }

    public function read(string $path, string $locale): mixed
    {
        return $this->reader->read($path, $locale);
    }

    /**
     * @param bool $defaultFallback Whether to fall back to the default locale (e.g. "en" for "fr") once the parents of the locale are exhausted
     */
    public function readEntry(string $path, string $locale, array $indices, bool $fallback = true, bool $defaultFallback = true): mixed
    {
        $entry = null;
        $isMultiValued = false;
        $readSucceeded = false;
        $exception = null;
        $currentLocale = $locale;
        $testedLocales = [];

        while (null !== $currentLocale) {
            // Resolve any aliases to their target locales
            if (isset($this->localeAliases[$currentLocale])) {
                $currentLocale = $this->localeAliases[$currentLocale];
            }

            try {
                $data = $this->reader->read($path, $currentLocale);
                $currentEntry = RecursiveArrayAccess::get($data, $indices);
                $readSucceeded = true;

                $isCurrentTraversable = $currentEntry instanceof \Traversable;
                $isCurrentMultiValued = $isCurrentTraversable || \is_array($currentEntry);

                // Return immediately if fallback is disabled or we are dealing
                // with a scalar non-null entry
                if (!$fallback || (!$isCurrentMultiValued && null !== $currentEntry)) {
                    return $currentEntry;
                }

                // =========================================================
                // Fallback is enabled, entry is either multi-valued or NULL
                // =========================================================

                // If entry is multi-valued, convert to array
                if ($isCurrentTraversable) {
                    $currentEntry = iterator_to_array($currentEntry);
                }

                // If previously read entry was multi-valued too, merge them
                if ($isCurrentMultiValued && $isMultiValued) {
                    $currentEntry = array_replace($currentEntry, $entry);
                }

                // Keep the previous entry if the current entry is NULL
                if (null !== $currentEntry) {
                    $entry = $currentEntry;
                }

                // If this or the previous entry was multi-valued, we are dealing
                // with a merged, multi-valued entry now
                $isMultiValued = $isMultiValued || $isCurrentMultiValued;
            } catch (ResourceBundleNotFoundException $e) {
                // Continue if there is a fallback locale for the current
                // locale
                $exception = $e;
            } catch (OutOfBoundsException $e) {
                // Remember exception and rethrow if we cannot find anything in
                // the fallback locales either
                $exception = $e;
            }

            // Remember which locales we tried
            $testedLocales[] = $currentLocale;

            // Check whether fallback is allowed
            if (!$fallback) {
                break;
            }

            // Then determine fallback locale
            if (isset($this->localeParents[$currentLocale])) {
                $currentLocale = $this->localeParents[$currentLocale];
            } elseif (str_contains($currentLocale, '_')) {
                $currentLocale = $this->fallbackLocales[$currentLocale] ??= Locale::getFallback($currentLocale);
            } elseif ($defaultFallback) {
                $currentLocale = Locale::getFallback($currentLocale);
            } else {
                break;
            }
        }

        // Multi-valued entry was merged
        if ($isMultiValued) {
            return $entry;
        }

        // Entry is still NULL, but no read error occurred
        if ($readSucceeded) {
            return $entry;
        }

        // Entry is still NULL, read error occurred. Throw an exception
        // containing the detailed path and locale
        $errorMessage = \sprintf(
            'Couldn\'t read the indices [%s] for the locale "%s" in "%s".',
            implode('][', $indices),
            $locale,
            $path
        );

        // Append fallback locales, if any
        if (\count($testedLocales) > 1) {
            // Remove original locale
            array_shift($testedLocales);

            $errorMessage .= \sprintf(
                ' The indices also couldn\'t be found for the fallback locale(s) "%s".',
                implode('", "', $testedLocales)
            );
        }

        throw new MissingResourceException($errorMessage, 0, $exception);
    }
}
