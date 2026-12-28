<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Bridge\Loco;

use Psr\Log\LoggerInterface;
use Symfony\Component\Translation\CatalogueMetadataAwareInterface;
use Symfony\Component\Translation\Exception\InvalidResourceException;
use Symfony\Component\Translation\Exception\ProviderException;
use Symfony\Component\Translation\Loader\LoaderInterface;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\Provider\ProviderInterface;
use Symfony\Component\Translation\TranslatorBag;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * @author Mathieu Santostefano <msantostefano@protonmail.com>
 *
 * In Loco:
 *  * Tags refers to Symfony's translation domains
 *  * Assets refers to Symfony's translation keys
 *  * Translations refers to Symfony's translated messages
 */
final class LocoProvider implements ProviderInterface
{
    public function __construct(
        private HttpClientInterface $client,
        private LoaderInterface $loader,
        private LoggerInterface $logger,
        private string $defaultLocale,
        private string $endpoint,
        private ?TranslatorBagInterface $translatorBag = null,
        private ?string $restrictToStatus = null,
    ) {
    }

    public function __toString(): string
    {
        if ($this->restrictToStatus) {
            return \sprintf('loco://%s?status=%s', $this->endpoint, $this->restrictToStatus);
        }

        return \sprintf('loco://%s', $this->endpoint);
    }

    public function write(TranslatorBagInterface $translatorBag): void
    {
        $catalogue = $translatorBag->getCatalogue($this->defaultLocale);

        $assetsToTag = [];
        foreach ($catalogue->all() as $domain => $messages) {
            if ($createdIds = $this->createAssets(array_keys($messages), $domain)) {
                $assetsToTag[$domain] = $createdIds;
            }
        }
        if ($assetsToTag) {
            $this->tagsAssets($assetsToTag);
        }

        foreach ($translatorBag->getCatalogues() as $catalogue) {
            $locale = $catalogue->getLocale();

            if (!\in_array($locale, $this->getLocales(), true)) {
                $this->createLocale($locale);
            }

            foreach ($catalogue->all() as $domain => $messages) {
                $keysIdsMap = [];

                foreach ($this->getAssetsIds($domain) as $id) {
                    $keysIdsMap[$this->retrieveKeyFromId($id, $domain)] = $id;
                }

                $assets = [];
                foreach ($keysIdsMap as $key => $id) {
                    if (isset($messages[$key])) {
                        $assets[$id] = $messages[$key];
                    }
                }

                $this->translateAssets($assets, $locale);
            }
        }
    }

    public function read(array $domains, array $locales): TranslatorBag
    {
        $domains = $domains ?: ['*'];
        $translatorBag = new TranslatorBag();
        $responses = new \SplObjectStorage();

        foreach ($locales as $locale) {
            foreach ($domains as $domain) {
                $previousCatalogue = $this->translatorBag?->getCatalogue($locale);

                $response = $this->client->request('GET', \sprintf('export/locale/%s.xlf', rawurlencode($locale)), [
                    'query' => [
                        'filter' => '*' !== $domain ? $domain : '',
                        'status' => $this->restrictToStatus ?? 'translated,blank-translation',
                    ],
                    'headers' => [
                        'If-Modified-Since' => $previousCatalogue instanceof CatalogueMetadataAwareInterface ? $previousCatalogue->getCatalogueMetadata('last-modified', $domain) : null,
                    ],
                ]);
                $responses[$response] = [
                    'locale' => $locale,
                    'domain' => $domain,
                    'previousCatalogue' => $previousCatalogue,
                ];
            }
        }

        foreach ($this->client->stream($responses) as $response => $chunk) {
            ['locale' => $locale, 'domain' => $domain, 'previousCatalogue' => $previousCatalogue] = $responses[$response];

            if ($chunk->isFirst()) {
                if (404 === $response->getStatusCode()) {
                    $this->logger->warning(\sprintf('Locale "%s" for domain "%s" does not exist in Loco.', $locale, $domain));

                    $response->cancel();

                    continue;
                }

                if (304 === $response->getStatusCode()) {
                    $this->logger->info(\sprintf('No modifications found for locale "%s" and domain "%s" in Loco.', $locale, $domain));

                    $catalogue = new MessageCatalogue($locale);
                    $previousMessages = $previousCatalogue->all($domain);

                    if (!str_ends_with($domain, $catalogue::INTL_DOMAIN_SUFFIX)) {
                        $previousMessages = array_diff_key($previousMessages, $previousCatalogue->all($domain.$catalogue::INTL_DOMAIN_SUFFIX));
                    }
                    foreach ($previousMessages as $key => $message) {
                        $catalogue->set($this->retrieveKeyFromId($key, $domain), $message, $domain);
                    }

                    foreach ($previousCatalogue->getCatalogueMetadata('', $domain) as $key => $value) {
                        $catalogue->setCatalogueMetadata($key, $value, $domain);
                    }

                    $translatorBag->addCatalogue($catalogue);

                    $response->cancel();
                }
            } elseif ($chunk->isLast()) {
                $responseContent = $response->getContent(false);

                if (200 !== $response->getStatusCode()) {
                    throw new ProviderException('Unable to read the Loco response: '.$responseContent, $response);
                }

                if (!str_starts_with($responseContent, '<?xml')) {
                    throw new InvalidResourceException(\sprintf('Loco did not return XLIFF content for locale "%s" and domain "%s".', $locale, $domain));
                }

                $locoCatalogue = $this->loader->load($responseContent, $locale, $domain);
                $catalogue = new MessageCatalogue($locale);

                foreach ($locoCatalogue->all($domain) as $key => $message) {
                    $catalogue->set($this->retrieveKeyFromId($key, $domain), $message, $domain);
                }

                if ($previousCatalogue instanceof CatalogueMetadataAwareInterface) {
                    foreach ($previousCatalogue->getCatalogueMetadata('', $domain) ?? [] as $key => $value) {
                        $catalogue->setCatalogueMetadata($key, $value, $domain);
                    }
                }

                if (null !== $lastModified = $response->getHeaders()['last-modified'][0] ?? null) {
                    $catalogue->setCatalogueMetadata('last-modified', $lastModified, $domain);
                }

                $translatorBag->addCatalogue($catalogue);
            }
        }

        return $translatorBag;
    }

    public function delete(TranslatorBagInterface $translatorBag): void
    {
        $responses = new \SplObjectStorage();
        $deletedIds = [];

        foreach ($translatorBag->getCatalogues() as $catalogue) {
            foreach ($catalogue->all() as $domain => $messages) {
                foreach ($messages as $key => $message) {
                    $id = $domain.'__'.$key;
                    if (isset($deletedIds[$id])) {
                        continue;
                    }

                    $responses[$this->client->request('DELETE', \sprintf('assets/%s.json', rawurlencode($id)))] = $id;
                    $deletedIds[$id] = $id;
                }
            }
        }

        foreach ($this->client->stream($responses) as $response => $chunk) {
            if ($chunk->isFirst()) {
                if (403 === $statusCode = $response->getStatusCode()) {
                    $assetId = $responses[$response];
                    $this->logger->error(\sprintf('The API key used does not have sufficient permissions to delete asset "%s".', $assetId));
                    $response->cancel();

                    throw new ProviderException(\sprintf('Unable to delete translation key "%s" to Loco: forbidden.', $assetId), $response);
                }
                if (200 === $statusCode || 404 === $statusCode) {
                    $response->cancel();
                }
            } elseif ($chunk->isLast()) {
                $assetId = $responses[$response];

                $this->logger->error(\sprintf('Unable to delete translation key "%s" to Loco: "%s".', $assetId, $response->getContent(false)));

                if (500 <= $response->getStatusCode()) {
                    throw new ProviderException(\sprintf('Unable to delete translation key "%s" to Loco.', $assetId), $response);
                }
            }
        }
    }

    /**
     * Returns array of internal Loco's unique ids.
     */
    private function getAssetsIds(string $domain): array
    {
        $response = $this->client->request('GET', 'assets', ['query' => ['filter' => $domain]]);

        if (200 !== $statusCode = $response->getStatusCode()) {
            $this->logger->error(\sprintf('Unable to get assets from Loco: "%s".', $response->getContent(false)));

            if (500 <= $statusCode) {
                throw new ProviderException('Unable to get assets from Loco.', $response);
            }
        }

        return \array_map(static fn ($asset) => $asset['id'], $response->toArray(false));
    }

    private function createAssets(array $keys, string $domain): array
    {
        $responses = $createdIds = [];

        foreach ($keys as $key) {
            $responses[$key] = $this->client->request('POST', 'assets', [
                'body' => [
                    'id' => $domain.'__'.$key, // must be globally unique, not only per domain
                    'text' => $key,
                    'type' => 'text',
                    'default' => 'untranslated',
                ],
            ]);
        }

        foreach ($responses as $key => $response) {
            if (201 !== $statusCode = $response->getStatusCode()) {
                $this->logger->error(\sprintf('Unable to add new translation key "%s" to Loco: (status code: "%s") "%s".', $key, $statusCode, $response->getContent(false)));

                if (500 <= $statusCode) {
                    throw new ProviderException(\sprintf('Unable to add new translation key "%s" to Loco: (status code: "%s").', $key, $statusCode), $response);
                }
            } else {
                $createdIds[] = $response->toArray(false)['id'];
            }
        }

        return $createdIds;
    }

    private function translateAssets(array $translations, string $locale): void
    {
        $responses = [];

        foreach ($translations as $id => $message) {
            $responses[$id] = $this->client->request('POST', \sprintf('translations/%s/%s', rawurlencode($id), rawurlencode($locale)), [
                'body' => $message,
                'headers' => ['Content-Type' => 'text/plain'],
            ]);
        }

        foreach ($responses as $id => $response) {
            if (200 !== $statusCode = $response->getStatusCode()) {
                $this->logger->error(\sprintf('Unable to add translation for key "%s" in locale "%s" to Loco: "%s".', $id, $locale, $response->getContent(false)));

                if (500 <= $statusCode) {
                    throw new ProviderException(\sprintf('Unable to add translation for key "%s" in locale "%s" to Loco.', $id, $locale), $response);
                }
            }
        }
    }

    private function tagsAssets(array $idsByTags): void
    {
        if ($newTags = array_diff(array_keys($idsByTags), $this->getTags())) {
            $this->createTags($newTags);
        }

        $responses = new \SplObjectStorage();

        // Loco API allows to tag multiple assets at once by joining their IDs with commas.
        // That means IDs containing commas must be tagged individually.
        foreach ($idsByTags as $tag => $ids) {
            foreach ($ids as $i => $id) {
                if (!str_contains($id, ',')) {
                    continue;
                }

                $response = $this->client->request('POST', \sprintf('assets/%s/tags', rawurlencode($id)), [
                    'body' => ['name' => $tag],
                ]);
                $responses[$response] = [
                    'tag' => $tag,
                    'assetId' => $id,
                ];

                unset($idsByTags[$tag][$i]);
            }
        }

        foreach ($idsByTags as $tag => $ids) {
            if (!$ids) {
                continue;
            }

            $response = $this->client->request('POST', \sprintf('tags/%s.json', rawurlencode($tag)), [
                'body' => implode(',', $ids),
            ]);
            $responses[$response] = [
                'tag' => $tag,
                'assetId' => null,
            ];
        }

        foreach ($this->client->stream($responses) as $response => $chunk) {
            if ($chunk->isFirst() && 200 === $response->getStatusCode()) {
                $response->cancel();
            }
            if (!$chunk->isLast()) {
                continue;
            }

            ['tag' => $tag, 'assetId' => $assetId] = $responses[$response];

            $this->logger->error(\sprintf('Unable to tag asset%s with "%s" on Loco: "%s".', $assetId ? ' "'.$assetId.'"' : 's', $tag, $response->getContent(false)));

            if (500 <= $response->getStatusCode()) {
                throw new ProviderException(\sprintf('Unable to tag asset%s with "%s" on Loco.', $assetId ? ' "'.$assetId.'"' : 's', $tag), $response);
            }
        }
    }

    private function createTags(array $tags): void
    {
        $responses = new \SplObjectStorage();
        foreach ($tags as $tag) {
            $response = $this->client->request('POST', 'tags.json', [
                'body' => [
                    'name' => $tag,
                ],
            ]);
            $responses[$response] = $tag;
        }

        foreach ($this->client->stream($responses) as $response => $chunk) {
            if ($chunk->isFirst() && 201 === $response->getStatusCode()) {
                $response->cancel();
            }
            if (!$chunk->isLast()) {
                continue;
            }

            $tag = $responses[$response];
            $this->logger->error(\sprintf('Unable to create tag "%s" on Loco: "%s".', $tag, $response->getContent(false)));

            if (500 <= $response->getStatusCode()) {
                throw new ProviderException(\sprintf('Unable to create tag "%s" on Loco.', $tag), $response);
            }
        }
    }

    private function getTags(): array
    {
        $response = $this->client->request('GET', 'tags.json');
        $content = $response->toArray(false);

        if (200 !== $response->getStatusCode()) {
            throw new ProviderException(\sprintf('Unable to get tags on Loco: "%s".', $response->getContent(false)), $response);
        }

        return $content ?: [];
    }

    private function createLocale(string $locale): void
    {
        $response = $this->client->request('POST', 'locales', [
            'body' => [
                'code' => $locale,
            ],
        ]);

        if (201 !== $statusCode = $response->getStatusCode()) {
            $this->logger->error(\sprintf('Unable to create locale "%s" on Loco: "%s".', $locale, $response->getContent(false)));

            if (500 <= $statusCode) {
                throw new ProviderException(\sprintf('Unable to create locale "%s" on Loco.', $locale), $response);
            }
        }
    }

    private function getLocales(): array
    {
        $response = $this->client->request('GET', 'locales');
        $content = $response->toArray(false);

        if (200 !== $response->getStatusCode()) {
            throw new ProviderException(\sprintf('Unable to get locales on Loco: "%s".', $response->getContent(false)), $response);
        }

        return array_reduce($content, static function ($carry, $locale) {
            $carry[] = $locale['code'];

            return $carry;
        }, []);
    }

    private function retrieveKeyFromId(string $id, string $domain): string
    {
        if (str_starts_with($id, $domain.'__')) {
            return substr($id, \strlen($domain) + 2);
        }

        return $id;
    }
}
