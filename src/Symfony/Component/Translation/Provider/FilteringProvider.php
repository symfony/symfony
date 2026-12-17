<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Provider;

use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\TranslatorBag;
use Symfony\Component\Translation\TranslatorBagInterface;

/**
 * Filters domains and locales between the Translator config values and those specific to each provider.
 *
 * @author Mathieu Santostefano <msantostefano@protonmail.com>
 */
class FilteringProvider implements ProviderInterface
{
    public function __construct(
        private readonly ProviderInterface $provider,
        private array $locales,
        private readonly array $domains = [],
    ) {
        $this->locales = array_filter($locales);
    }

    public function __toString(): string
    {
        return (string) $this->provider;
    }

    public function write(TranslatorBagInterface $translatorBag): void
    {
        $this->provider->write($translatorBag);
    }

    public function read(array $domains, array $locales): TranslatorBag
    {
        if ($this->locales && !$locales = $locales ? array_intersect($this->locales, $locales) : $this->locales) {
            return new TranslatorBag();
        }

        if ($this->domains && !$domains = $domains ? array_intersect($this->domains, $domains) : $this->domains) {
            $translatorBag = new TranslatorBag();

            foreach ($locales as $locale) {
                $translatorBag->addCatalogue(new MessageCatalogue($locale));
            }

            return $translatorBag;
        }

        return $this->provider->read($domains, $locales);
    }

    public function delete(TranslatorBagInterface $translatorBag): void
    {
        $this->provider->delete($translatorBag);
    }

    public function getDomains(): array
    {
        return $this->domains;
    }
}
