Symfony PSR-6 implementation for caching
========================================

The Cache component provides extended
[PSR-6](https://www.php-fig.org/psr/psr-6/) implementations for adding cache to
your applications. It is designed to have a low overhead so that caching is
fastest. It ships with adapters for the most widespread caching backends.
It also provides a [PSR-16](https://www.php-fig.org/psr/psr-16/) adapter,
and implementations for [symfony/cache-contracts](https://github.com/symfony/cache-contracts)'
`CacheInterface` and `TagAwareCacheInterface`.

`CacheBundle` configures `cache.default_marshaller` to sign values with HMAC-SHA256 when
`kernel.secret` is not empty. The signing key is derived from that secret. Use the
`cache.signing_secret` option to sign with another secret. To rotate secrets, list the new
secret first. The first secret signs new values, and all the listed secrets verify existing ones.
List `null` to also accept unsigned values, for example while you enable signing. Values are not
protected while `null` is listed. The signing decorates the other decorators of
`cache.default_marshaller`, so values are verified before they are decrypted or decompressed.

`SigningMarshaller` signs the values of the marshaller that it decorates, with a key of at least
32 bytes:

```php
$marshaller = new SigningMarshaller($signingKey, new DefaultMarshaller());

// the first key signs, all keys verify
$marshaller = new SigningMarshaller([$newKey, $oldKey], new DefaultMarshaller());
```

Each signature is bound to the key of the cache item. The marshaller verifies it before the
decorated marshaller decodes values. Unsigned entries, entries signed with another key and
entries copied from another cache item are cache misses.

Sponsor
-------

This package is looking for a [backer][1].

Help Symfony by [sponsoring][3] its development!

Resources
---------

 * [Documentation](https://symfony.com/doc/current/components/cache.html)
 * [Contributing](https://symfony.com/doc/current/contributing/index.html)
 * [Report issues](https://github.com/symfony/symfony/issues) and
   [send Pull Requests](https://github.com/symfony/symfony/pulls)
   in the [main Symfony repository](https://github.com/symfony/symfony)

[1]: https://symfony.com/backers
[3]: https://symfony.com/sponsor
