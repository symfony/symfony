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

use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Config\Util\XmlUtils;
use Symfony\Component\Translation\Exception\InvalidResourceException;
use Symfony\Component\Translation\Exception\NotFoundResourceException;
use Symfony\Component\Translation\Exception\RuntimeException;
use Symfony\Component\Translation\MessageCatalogue;

/**
 * QtFileLoader loads translations from QT Translations XML files.
 *
 * @author Benjamin Eberlei <kontakt@beberlei.de>
 */
class QtFileLoader implements LoaderInterface
{
    public function load(mixed $resource, string $locale, string $domain = 'messages'): MessageCatalogue
    {
        if (!class_exists(XmlUtils::class)) {
            throw new RuntimeException('Loading translations from the QT format requires the Symfony Config component.');
        }

        if (!stream_is_local($resource)) {
            throw new InvalidResourceException(\sprintf('This is not a local file "%s".', $resource));
        }

        if (!file_exists($resource)) {
            throw new NotFoundResourceException(\sprintf('File "%s" not found.', $resource));
        }

        $fileResource = class_exists(FileResource::class) ? new FileResource($resource) : null;

        if ('' === trim($content = (string) @file_get_contents($resource))) {
            throw new InvalidResourceException(\sprintf('Unable to load "%s".', $resource));
        }

        // Qt tools always write <!DOCTYPE TS>, which declares nothing and can be removed safely
        $content = preg_replace('/^(<\?xml[^>]*+>)?(\s*+)<!DOCTYPE\s++TS\s*+>/', '$1$2', $content, 1);

        try {
            $dom = XmlUtils::parse($content);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidResourceException(\sprintf('Unable to load "%s".', $resource), $e->getCode(), $e);
        }

        $internalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $xpath = new \DOMXPath($dom);

        // Qt writes control characters as <byte value="xN"/> because XML 1.0 does not allow them
        foreach ($xpath->query('//TS//byte[@value]') as $byte) {
            $value = $byte->getAttribute('value');
            $char = mb_chr(str_starts_with($value, 'x') ? \intval(substr($value, 1), 16) : (int) $value, 'UTF-8');
            $byte->parentNode->replaceChild($dom->createTextNode((string) $char), $byte);
        }

        $contexts = [];
        foreach ($xpath->query('//TS/context/name') as $name) {
            if ($name->textContent === $domain) {
                $contexts[] = $name->parentNode;
            }
        }

        $catalogue = new MessageCatalogue($locale);
        if (1 === \count($contexts)) {
            $translations = $xpath->query('message[not(translation[@type="obsolete" or @type="vanished"])]', $contexts[0]);
            foreach ($translations as $translation) {
                $translationValue = (string) $translation->getElementsByTagName('translation')->item(0)->nodeValue;

                if ('' !== $translationValue) {
                    $catalogue->set(
                        (string) $translation->getElementsByTagName('source')->item(0)->nodeValue,
                        $translationValue,
                        $domain
                    );
                }
            }

            if (null !== $fileResource) {
                $catalogue->addResource($fileResource);
            }
        }

        libxml_use_internal_errors($internalErrors);

        return $catalogue;
    }
}
