CHANGELOG
=========

8.3
---

 * Make `AbstractBrowser::setMaxRedirects()` allow the given number of redirects instead of one more
 * Enforce cookie prefixes, `SameSite=None` security and secure-cookie overwrite protection when receiving cookies
 * Receive and send `Secure` cookies over HTTP on `localhost`, its subdomains and loopback IP addresses

8.2
---

 * Make `CookieJar` ignore a cookie whose `Domain` attribute does not match the host of the response
 * Add `Cookie::isHostOnly()`
 * Make `CookieJar` send a cookie set without a `Domain` attribute only to the host that set it

8.0
---

 * Remove `AbstractBrowser::useHtml5Parser()`; the native HTML5 parser is used unconditionally

7.4
---

 * Add `isFirstPage()` and `isLastPage()` methods to the History class for checking navigation boundaries
 * Add PHPUnit constraints: `BrowserHistoryIsOnFirstPage` and `BrowserHistoryIsOnLastPage`
 * Deprecate `AbstractBrowser::useHtml5Parser()`; Symfony 8 will unconditionally use the native HTML5 parser
 * Add `AbstractBrowser::wrapContent()` method to wrap response content and give proper context when fetching fragments

6.4
---

 * Add argument `$serverParameters` to `AbstractBrowser::click()` and `AbstractBrowser::clickLink()`

6.3
---

 * Add `AbstractBrowser::useHtml5Parser()`

6.1
---

 * Add `toArray` method to `Response`

5.3
---

 * Added `jsonRequest` method to `AbstractBrowser`
 * Allowed sending a body with GET requests when a content-type is defined

5.2.0
-----

 * [BC BREAK] Request parameters are now casted to string in `Request::__construct()`.

4.3.0
-----

 * Added PHPUnit constraints: `BrowserCookieValueSame` and `BrowserHasCookie`
 * Added `HttpBrowser`, an implementation of a browser with the HttpClient component
 * Renamed `Client` to `AbstractBrowser`
 * Marked `Response` final.
 * Deprecated `Response::buildHeader()`
 * Deprecated `Response::getStatus()`, use `Response::getStatusCode()` instead

4.2.0
-----

 * The method `Client::submit()` will have a new `$serverParameters` argument
   in version 5.0, not defining it is deprecated
 * Added ability to read the "samesite" attribute of cookies using `Cookie::getSameSite()`

3.4.0
-----

 * [BC BREAK] Client will skip redirects during history navigation
   (back and forward calls) according to W3C Browsers recommendation

3.3.0
-----

 * [BC BREAK] The request method is dropped from POST to GET when the response
   status code is 301.

3.2.0
-----

 * Client HTTP user agent has been changed to 'Symfony BrowserKit'

2.3.0
-----

 * [BC BREAK] `Client::followRedirect()` won't redirect responses with
   a non-3xx Status Code and `Location` header anymore, as per
   http://tools.ietf.org/html/rfc2616#section-14.30

 * added `Client::getInternalRequest()` and `Client::getInternalResponse()` to
   have access to the BrowserKit internal request and response objects

2.1.0
-----

 * [BC BREAK] The CookieJar internals have changed to allow cookies with the
   same name on different sub-domains/sub-paths
