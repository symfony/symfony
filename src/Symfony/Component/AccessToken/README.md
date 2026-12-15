AccessToken Component
=====================

The AccessToken component manages the lifetime of access tokens for remote services.
Use the OAuth 2.0 client credentials fetcher or implement `TokenFetcherInterface` for another token issuer.

Create one `AccessTokenManager` per fetcher configuration.
Give it a stable, non-secret cache key that identifies the configuration, including its identity and scopes.
Choose a new key or clear the pool when the issuer, credentials or scopes change.
Use a trusted cache pool because the pool holds the token value.
Processes that share tokens also need to share the lock store.
Choose a lock lifetime long enough to fetch a token and perform the cache operations during renewal.
The default is 30 seconds.
The manager refreshes the lock before writing to the cache.
If the lock expires during a write, that write can overwrite a token published by another process.

`getToken()` returns a token from the pool while it is usable and fetches one when needed.
The manager caches tokens with a known expiration.
It attempts renewal before expiration, using the configured leeway or half the token's remaining lifetime, whichever is shorter.
During early renewal, a `TransientTokenFetchException` allows the manager to return the cached token while it is still valid.
In this case, the next attempt follows the issuer's `Retry-After` time or defaults to five seconds later.
The delay is at least one second and never extends past the token's expiration.
If there is no usable token, the manager propagates the failure, including any `Retry-After` time.
When a service rejects a token, pass that token to `renewAfterRejection()`.
The manager returns a valid replacement already cached by another process.
It remembers the rejected token's fingerprint until the latest known expiration of that value, even after it caches a replacement.
The caller decides whether to retry its request.

Use `TokenFetchException` to handle issuer failures and unusable tokens.
`TransientTokenFetchException` identifies failures that may succeed later, such as a transport failure or HTTP 429 or 503.
`TokenCacheException` and `TokenLockException` identify failures of the respective backends.
Invalid arguments passed directly to the component raise `InvalidArgumentException`.

For OAuth 2.0, install `symfony/http-client` and give `ClientCredentialsTokenFetcher` a client dedicated to the HTTPS token endpoint.
Keep credentials and token responses out of transport tracing and recording.
Use a client without credentials configured through transport-specific options.
HTTP Basic authentication is the default.
Set the fetcher's `$useBasicAuth` argument to `false` for an endpoint that expects credentials in the form body.

Symfony configuration
---------------------

Register the bundle in `config/bundles.php`.

```php
Symfony\Component\AccessToken\AccessTokenBundle::class => ['all' => true],
```

Declare an OAuth client with its HTTPS endpoint and credentials.

```yaml
# config/packages/access_tokens.yaml
access_token:
    managers:
        partner_api:
            oauth2:
                token_endpoint: '%env(PARTNER_API_TOKEN_ENDPOINT)%'
                client_id: '%env(PARTNER_API_CLIENT_ID)%'
                client_secret: '%env(PARTNER_API_CLIENT_SECRET)%'
```

The bundle creates a dedicated HTTP client with a five-second maximum request duration.
It uses a dedicated pool backed by `cache.app`, the application's `lock.factory`, and a cache key derived from the manager name.
For applications that share tokens across hosts, configure the cache and lock backends accordingly.

Set `client_authentication: client_secret_post` under `oauth2` for an endpoint that expects credentials in the form body.
When the application already configures an HTTPS base URI, set `base_uri` and supply a root-relative `token_endpoint`.
The optional `http_client` accepts a service ID for a dedicated client with different transport settings.
Use a client excluded from profiler and transport tracing, since transport debug information can contain authorization headers.

The configuration registers `access_token.manager.partner_api`. Inject that service in the consumer.

```php
use Symfony\Component\AccessToken\AccessTokenManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

final class PartnerApi
{
    public function __construct(
        #[Autowire(service: 'access_token.manager.partner_api')]
        private readonly AccessTokenManager $tokens,
    ) {
    }
}
```

Pass `$this->tokens->getToken()->getValue()` as the HTTP client's `auth_bearer` option.
If the consumer handles token rejection, keep the `AccessToken` object to pass it to `renewAfterRejection()`.

Set a manager's `fetcher` to the service ID of any `TokenFetcherInterface` implementation to configure a custom issuer.
Each manager can override `cache_pool`, `lock_factory`, `expiry_leeway` and `lock_ttl`.
Set `cache_key_suffix` to append a stable, non-secret suffix to the key derived from the manager name.
In a standalone application, instantiate `AccessTokenManager` with that fetcher, a PSR-6 pool and a Symfony `LockFactory`.
