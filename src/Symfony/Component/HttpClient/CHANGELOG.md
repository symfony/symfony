CHANGELOG
=========

8.3
---

 * Allow `CURLOPT_HTTPAUTH` in `extra.curl` for authentication methods without a dedicated HttpClient option
 * Add the `max_response_size` option, also in the `http_client` configuration, to limit the response body in bytes after decoding
 * Add the `retry_skipped_reason` response info, set by `RetryableHttpClient` when the retry budget is exhausted or when the request body cannot be sent again
 * Allow an integer in the `extra.trace_content` option, to limit the bytes of each response content that `TraceableHttpClient` keeps
 * Add an optional `$retryBudget` limiter to `RetryableHttpClient` to limit retries across requests, configurable via `retry_failed.rate_limiter`
 * Deprecate sending credentials from the default options to an origin other than the one of the default `base_uri` option
 * Deprecate setting the `Authorization` and `Cookie` headers in the `http_client.default_options` configuration
 * Mask the values of sensitive query parameters (`token`, `key`, `api_key`, `password`, etc.) in the URLs written to exception messages and logs
 * Add the query parameters of signed AWS S3, Google Cloud Storage and Azure SAS URLs (`X-Amz-Signature`, `X-Amz-Credential`, `X-Amz-Security-Token`, `AWSAccessKeyId`, `Signature`, `sig`, `X-Goog-Signature`) to the ones `DefaultRedactor` masks

8.2
---

 * Resolve env vars at compile time in bundle options used to build the container
 * Limit read-ahead for active responses in `CurlHttpClient`, `AmpHttpClient` and `NativeHttpClient`
 * Default the `http_client.recorder.enabled` option to `true` when `framework.test` is enabled
 * Add `HttpClientBundle`, which provides the `http_client` configuration and the services previously provided by `FrameworkBundle` under `framework.http_client`
 * Add the `max_connect_duration` option to the `http_client` configuration
 * Add the `retry_failed.base_uris` option of scoped clients to retry a failed request against the next URI in the list
 * Add `RecorderHttpClient` to record HTTP exchanges into HAR files and replay them
 * Make `HarFileResponseFactory` replay repeated entries in the order they were recorded
 * Add the `extra.cache_policy` option to `CachingHttpClient` to tag cached responses and force their lifetime
 * [BC BREAK] Allow passing a stream or a closure to `HttpOptions::buffer()`
 * Add `QUERY` to the list of cacheable HTTP methods in `CachingHttpClient`
 * Add `ScopingHttpClient::forBaseUris()` to scope a client to several base URIs at once
 * Collect the duration and the transferred sizes of each request in `HttpClientDataCollector`, and add `HttpClientDataCollector::getTotalTime()`
 * Add the `trailers` response info
 * Add support for the `on_trailers` request option to `GuzzleHttpHandler`
 * Allow passing the `query` and `body` options as lists of single-entry arrays to repeat a field
 * Make `http_version: 2.0` use HTTP/2 with prior knowledge on `http://` URLs in `CurlHttpClient` and `AmpHttpClient`
 * Stop following redirects from `https://` to `http://` URLs
 * Make `AmpHttpClient`, `CurlHttpClient`, `DnsResolvingHttpClient`, `HttplugClient`, `NoPrivateNetworkHttpClient`, `Psr18Client` and `TraceableHttpClient` implement `ShutdownInterface`
 * Add argument `$shutdown` to `reset()` in `DecoratorTrait`, `ScopingHttpClient` and `ThrottlingHttpClient`
 * Close the idle connections of `CurlHttpClient` and `AmpHttpClient` when `reset(true)` is called at shutdown

8.1
---

 * Add support for the `max_connect_duration` option
 * Add option `extra.use_persistent_connections` to `CurlHttpClient` to control the use of persistent connections introduced in PHP 8.5
 * Add `GuzzleHttpHandler` that allows using Symfony HttpClient as a Guzzle handler
 * Add `$allowList` argument to `NoPrivateNetworkHttpClient` to allow specific hosts (e.g. a local proxy) to bypass the private-network filter
 * Add `DnsResolvingHttpClient` decorator to resolve host names using a custom resolver, including on redirects
 * Change `$maxTtl` argument of `CachingHttpClient` to default to `86400` (24h) instead of `null`
 * Deprecate passing `null` as `$maxTtl` to `CachingHttpClient`, pass a positive integer instead
 * Make `CachingHttpClient` implement `Psr\Log\LoggerAwareInterface` to log when a stale cached response is served because the upstream call failed (`stale-if-error` fallback)

8.0
---

 * Remove support for passing an instance of `StoreInterface` as `$cache` argument to `CachingHttpClient` constructor, use a `TagAwareCacheInterface` instead
 * Remove support for amphp/http-client < 5
 * Remove setLogger() methods on decorators; configure the logger on the wrapped client directly instead

7.4
---

 * Add RFC 9111–based caching support to `CachingHttpClient`
 * Add option `auto_upgrade_http_version` to control how the request HTTP version is handled in `HttplugClient` and `Psr18Client`
 * Add QUERY to the list of retriable HTTP methods
 * Deprecate using amphp/http-client < 5
 * Deprecate passing an instance of `StoreInterface` as `$cache` argument to `CachingHttpClient` constructor

7.3
---

 * Add IPv6 support to `NativeHttpClient`
 * Allow using HTTP/3 with the `CurlHttpClient`

7.2
---

 * Add support for amphp/http-client v5 on PHP 8.4+

7.1
---

 * Add `HttpOptions::setHeader()` to add or replace a single header
 * Allow mocking `start_time` info in `MockResponse`
 * Add `MockResponse::fromFile()` and `JsonMockResponse::fromFile()` methods to help using fixtures files
 * Add `ThrottlingHttpClient` to enable limiting the number of requests within a certain period
 * Deprecate the `setLogger()` methods of the `NoPrivateNetworkHttpClient`, `TraceableHttpClient` and `ScopingHttpClient` classes, configure the logger of the wrapped clients directly instead

7.0
---

 * Remove implementing `Http\Message\RequestFactory` from `HttplugClient`

6.4
---

 * Add `HarFileResponseFactory` testing utility, allow to replay responses from `.har` files
 * Add `max_retries` option to `RetryableHttpClient` to adjust the retry logic on a per request level
 * Add `PingWehookMessage` and `PingWebhookMessageHandler`
 * Enable using EventSourceHttpClient::connect() for both GET and POST

6.3
---

 * Add option `crypto_method` to set the minimum TLS version and make it default to v1.2
 * Add `UriTemplateHttpClient` to use URI templates as specified in the RFC 6570
 * Add `ServerSentEvent::getArrayData()` to get the Server-Sent Event's data decoded as an array when it's a JSON payload
 * Allow array of urls as `base_uri` option value in `RetryableHttpClient` to retry on a new url each time
 * Add `JsonMockResponse`, a `MockResponse` shortcut that automatically encodes the passed body to JSON and sets the content type to `application/json` by default
 * Support file uploads by nesting resource streams in option "body"

6.2
---

 * Make `HttplugClient` implement `Psr\Http\Message\RequestFactoryInterface`, `StreamFactoryInterface` and `UriFactoryInterface`
 * Deprecate implementing `Http\Message\RequestFactory`, `StreamFactory` and `UriFactory` on `HttplugClient`
 * Add `withOptions()` to `HttplugClient` and `Psr18Client`

6.1
---

 * Allow yielding `Exception` from MockResponse's `$body` to mock transport errors
 * Remove credentials from requests redirected to same host but different port

5.4
---

 * Add `MockHttpClient::setResponseFactory()` method to be able to set response factory after client creating

5.3
---

 * Implement `HttpClientInterface::withOptions()` from `symfony/contracts` v2.4
 * Add `DecoratorTrait` to ease writing simple decorators

5.2.0
-----

 * added `AsyncDecoratorTrait` to ease processing responses without breaking async
 * added support for pausing responses with a new `pause_handler` callable exposed as an info item
 * added `StreamableInterface` to ease turning responses into PHP streams
 * added `MockResponse::getRequestMethod()` and `getRequestUrl()` to allow inspecting which request has been sent
 * added `EventSourceHttpClient` a Server-Sent events stream implementing the [EventSource specification](https://www.w3.org/TR/eventsource/#eventsource)
 * added option "extra.curl" to allow setting additional curl options in `CurlHttpClient`
 * added `RetryableHttpClient` to automatically retry failed HTTP requests.
 * added `extra.trace_content` option to `TraceableHttpClient` to prevent it from keeping the content in memory

5.1.0
-----

 * added `NoPrivateNetworkHttpClient` decorator
 * added `AmpHttpClient`, a portable HTTP/2 implementation based on Amp
 * added `LoggerAwareInterface` to `ScopingHttpClient` and `TraceableHttpClient`
 * made `HttpClient::create()` return an `AmpHttpClient` when `amphp/http-client` is found but curl is not or too old

4.4.0
-----

 * added `canceled` to `ResponseInterface::getInfo()`
 * added `HttpClient::createForBaseUri()`
 * added `HttplugClient` with support for sync and async requests
 * added `max_duration` option
 * added support for NTLM authentication
 * added `StreamWrapper` to cast any `ResponseInterface` instances to PHP streams.
 * added `$response->toStream()` to cast responses to regular PHP streams
 * made `Psr18Client` implement relevant PSR-17 factories and have streaming responses
 * added `TraceableHttpClient`, `HttpClientDataCollector` and `HttpClientPass` to integrate with the web profiler
 * allow enabling buffering conditionally with a Closure
 * allow option "buffer" to be a stream resource
 * allow arbitrary values for the "json" option

4.3.0
-----

 * added the component
