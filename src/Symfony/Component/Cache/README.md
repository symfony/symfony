Symfony PSR-6 implementation for caching
========================================

The Cache component provides extended
[PSR-6](https://www.php-fig.org/psr/psr-6/) implementations for adding cache to
your applications. It is designed to have a low overhead so that caching is
fastest. It ships with adapters for the most widespread caching backends.
It also provides a [PSR-16](https://www.php-fig.org/psr/psr-16/) adapter,
and implementations for [symfony/cache-contracts](https://github.com/symfony/cache-contracts)'
`CacheInterface` and `TagAwareCacheInterface`.

Set the `cache.signing_secret` option of `CacheBundle` to sign the values of `cache.default_marshaller` with HMAC-SHA256:

```yaml
cache:
    signing_secret: '%env(APP_SECRET)%'
```

Existing unsigned entries become cache misses. To keep reading them until they expire, add `null` after the secret, as in `['%env(APP_SECRET)%', null]`.
Values are not protected while `null` is listed, so remove it after that.
For a rolling deploy, start with `[null, '%env(APP_SECRET)%']`. With it, processes read signed values but don't write them yet.
To rotate secrets, list the new one first: the first secret signs new values, and all the listed secrets verify existing ones.
Several apps that use the same cache pool must use the same secret.

`SigningMarshaller` signs the values of the marshaller that it decorates, with a key of at least 32 bytes:

```php
$marshaller = new SigningMarshaller($signingKey, new DefaultMarshaller());

// the first key signs, all keys verify
$marshaller = new SigningMarshaller([$newKey, $oldKey], new DefaultMarshaller());
```

The signature is verified before the decorated marshaller decrypts, decompresses or decodes the value.
Each signature is bound to the key of its cache item: unsigned entries, entries signed with another secret and entries copied from another key are cache misses.
Filesystem adapters don't include the namespace of the pool in that key.
Signatures don't cover the expiration time, and they don't detect that an older value of the same item was restored.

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
