<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\HttpClient\Attribute;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireInline;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Exception\LogicException;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpClient\ScopingHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[\Attribute(\Attribute::TARGET_PARAMETER)]
class AutowireHttpClient extends AutowireInline
{
    /**
     * @param string|null $baseUri The URI to resolve relative URLs against; when set, the options apply only to the URLs that start with it
     * @param array       $options The default options of the client, applied to every request when $baseUri is null
     * @param string      $client  The id of the HTTP client service to derive the client from
     *
     * @stable-parameter-names
     */
    public function __construct(?string $baseUri = null, array $options = [], string $client = 'http_client')
    {
        if (\array_key_exists('base_uri', $options)) {
            throw new LogicException('#[AutowireHttpClient] attribute cannot have a "base_uri" option, use $baseUri instead.');
        }

        Autowire::__construct([new Reference($client), $baseUri, $options]);
    }

    public function buildDefinition(mixed $value, ?string $type, \ReflectionParameter $parameter): Definition
    {
        [$client, $baseUri, $options] = $value;

        if (null === $baseUri) {
            return new Definition(HttpClientInterface::class, [$options])
                ->setFactory([$client, 'withOptions']);
        }

        return new Definition(ScopingHttpClient::class, $value)
            ->setFactory([ScopingHttpClient::class, 'forBaseUri']);
    }
}
