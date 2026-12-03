<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\KeyManagement\Local;

use Symfony\Component\KeyManagement\DecrypterInterface;
use Symfony\Component\KeyManagement\Dsn;
use Symfony\Component\KeyManagement\EncrypterInterface;
use Symfony\Component\KeyManagement\Exception\UnsupportedSchemeException;
use Symfony\Component\KeyManagement\Factory\KmsFactoryInterface;
use Symfony\Component\KeyManagement\KeyLoader\KeyLoaderInterface;

/**
 * Builds a {@see XWingKms} from a DSN. Two schemes are supported:
 *
 *   - `sodium-xwing://?keys[id]=BASE64KEY1`  (in-memory keys)
 *   - `sodium-xwing+dir:///etc/keys?ext=.bin`  (filesystem keys)
 *
 * Each entry must be either a 1216-byte public key or a 32-byte secret key
 * encoded in base64url (in-memory) or written as raw bytes (filesystem). A
 * standard base64 key must be percent-encoded (`+` as `%2B`) since the query
 * string reads `+` as a space.
 * See {@see XWingKms} for the encrypt-only / full-mode semantics.
 *
 * Reading keys through Flysystem (S3, FTP, Azure Blob, ...) is provided by
 * `symfony/flysystem-key-management` under the `sodium-xwing+fly://` scheme.
 *
 * @author Joppe De Cuyper <hello@joppe.dev>
 *
 * @experimental
 */
final class XWingKmsFactory implements KmsFactoryInterface
{
    use DsnKeyLoaders;

    private const array SCHEMES = ['sodium-xwing', 'sodium-xwing+dir'];

    public function supports(#[\SensitiveParameter] Dsn $dsn): bool
    {
        return \in_array($dsn->scheme, self::SCHEMES, true);
    }

    public function create(#[\SensitiveParameter] Dsn $dsn): EncrypterInterface&DecrypterInterface
    {
        if (!$this->supports($dsn)) {
            throw new UnsupportedSchemeException($dsn, self::SCHEMES);
        }

        return new XWingKms($this->buildKeyLoader($dsn));
    }

    private function buildKeyLoader(#[\SensitiveParameter] Dsn $dsn): KeyLoaderInterface
    {
        return match ($dsn->scheme) {
            'sodium-xwing' => self::inMemoryLoader($dsn),
            'sodium-xwing+dir' => self::filesystemLoader($dsn),
            default => throw new UnsupportedSchemeException($dsn, self::SCHEMES),
        };
    }
}
