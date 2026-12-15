<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Encoder;

use Symfony\Component\Mime\Exception\AddressEncoderException;

/**
 * An IDN email address encoder.
 *
 * Encodes the domain part of an address using IDN. This is compatible will all
 * SMTP servers.
 *
 * Note: It leaves the local part as is. In case there are non-ASCII characters
 * in the local part then it depends on the SMTP Server if this is supported.
 *
 * @author Christian Schmidt
 */
final class IdnAddressEncoder implements AddressEncoderInterface
{
    /**
     * Encodes the domain part of an address using IDN.
     */
    public function encodeString(string $address): string
    {
        // Only a non-ASCII byte after the last @ requires IDN conversion.
        if (preg_match('/@[^@\x80-\xff]*+[\x80-\xff][^@]*+\z/', $address)) {
            $i = strrpos($address, '@');
            $domain = substr($address, $i + 1);
            $domainAscii = idn_to_ascii($domain, \IDNA_DEFAULT | \IDNA_USE_STD3_RULES | \IDNA_CHECK_BIDI | \IDNA_CHECK_CONTEXTJ | \IDNA_NONTRANSITIONAL_TO_ASCII, \INTL_IDNA_VARIANT_UTS46);
            if (false === $domainAscii) {
                throw new AddressEncoderException(\sprintf('The domain "%s" contains invalid characters and cannot be converted to an ASCII representation.', $domain));
            }
            $address = \sprintf('%s@%s', substr($address, 0, $i), $domainAscii);
        }

        return $address;
    }
}
