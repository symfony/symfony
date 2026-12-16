<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime;

use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\MessageIDValidation;
use Egulias\EmailValidator\Validation\RFCValidation;
use Symfony\Component\Mime\Encoder\IdnAddressEncoder;
use Symfony\Component\Mime\Exception\InvalidArgumentException;
use Symfony\Component\Mime\Exception\LogicException;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * An addr-spec as defined by RFC 5322 (3.4.1), updated by RFC 6532 for the non-ASCII characters.
 *
 * The transport restrictions of RFC 5321 are deliberately not enforced here: the local part is
 * not limited to 64 octets (4.5.3.1) and it is not restricted to a Dot-string or a Quoted-string
 * (4.1.2). Deciding what an SMTP session accepts is up to the envelope and the transport.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class Address
{
    /**
     * A regex that matches a structure like 'Name <email@address.com>'.
     * It matches anything between the first < and last > as email address.
     * This allows to use a single string to construct an Address, which can be convenient to use in
     * config, and allows to have more readable config.
     * This does not try to cover all edge cases for address.
     */
    private const FROM_STRING_PATTERN = '~(?<displayName>[^<]*)<(?<addrSpec>.*)>[^>]*~';

    /**
     * Dot-atoms of letters, digits, "_", "+" and "-", with domain labels of up to 30 characters and
     * domains of up to 63 characters: all supported versions of egulias/email-validator accept them.
     */
    private const SIMPLE_ADDR_SPEC_PATTERN = '/^(?=[^@]{1,64}@[^@]{1,63}$)[a-zA-Z0-9_+-]++(?:\.[a-zA-Z0-9_+-]++)*+@(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,28}[a-zA-Z0-9])?\.)++[a-zA-Z](?:[a-zA-Z0-9-]{0,28}[a-zA-Z0-9])?$/D';

    /**
     * Specials (RFC 5322, 3.2.3) other than "." and the "@" separator can only appear in quoted strings,
     * comments and a domain-literal.
     */
    private const ADDR_SPEC_STRUCTURE_PATTERN = '/^
        (?(DEFINE)(?<comment>\((?:[^()\\\\]++|\\\\.)*+\)))
        (?:"(?:[^"\\\\]++|\\\\.)*+"|(?&comment)|[^"()<>\[\]@,;:\\\\]++)++
        @
        (?:(?:(?&comment)|[^"()<>\[\]@,;:\\\\]++)++|(?:(?&comment)|[ ])*+\[[^\[\]\\\\]*+\](?:(?&comment)|[ ])*+)
    $/xD';

    private static EmailValidator $validator;
    private static IdnAddressEncoder $encoder;

    private string $address;
    private string $name;

    public function __construct(string $address, string $name = '')
    {
        if (!class_exists(EmailValidator::class)) {
            throw new LogicException(\sprintf('The "%s" class cannot be used as it needs "%s". Try running "composer require egulias/email-validator".', __CLASS__, EmailValidator::class));
        }

        self::$validator ??= new EmailValidator();

        $this->address = trim($address);
        $this->name = trim(preg_replace('/[\x00-\x08\x0A-\x1F\x7F]/', '', $name));

        if (preg_match('/[\x00-\x1F\x7F]/', $this->address)) {
            throw new InvalidArgumentException('Email address contains control characters.');
        }

        if (!self::isValidAddrSpec($this->address)) {
            throw new RfcComplianceException(\sprintf('Email "%s" does not comply with addr-spec of RFC 5322.', $address));
        }
    }

    public function getAddress(): string
    {
        return $this->address;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getEncodedAddress(): string
    {
        self::$encoder ??= new IdnAddressEncoder();

        return self::$encoder->encodeString($this->address);
    }

    public function toString(): string
    {
        return ($n = $this->getEncodedName()) ? $n.' <'.$this->getEncodedAddress().'>' : $this->getEncodedAddress();
    }

    public function getEncodedName(): string
    {
        if ('' === $this->getName()) {
            return '';
        }

        return \sprintf('"%s"', preg_replace('/["\\\\]/', '\\\\$0', $this->getName()));
    }

    public static function create(self|string $address): self
    {
        if ($address instanceof self) {
            return $address;
        }

        if (!str_contains($address, '<')) {
            return new self($address);
        }

        // a quoted display name, as written by toString(), is unquoted and its \" and \\ escapes are removed
        if (preg_match('~^\s*+"(?<displayName>(?:[^"\\\\]++|\\\\.)*+)"\s*+<(?<addrSpec>.*)>~', $address, $matches)) {
            return new self($matches['addrSpec'], preg_replace('/\\\\(["\\\\])/', '$1', $matches['displayName']));
        }

        if (!preg_match(self::FROM_STRING_PATTERN, $address, $matches)) {
            throw new InvalidArgumentException(\sprintf('Could not parse "%s" to a "%s" instance.', $address, self::class));
        }

        // an addr-spec can hold "<" and ">" in a quoted string, a comment or a domain-literal, but never ends with ">"
        if ('>' !== substr(rtrim($address), -1) && substr_count($address, '@') !== substr_count($matches['addrSpec'], '@')) {
            return new self($address);
        }

        return new self($matches['addrSpec'], trim($matches['displayName'], ' \'"'));
    }

    /**
     * @param array<Address|string> $addresses
     *
     * @return Address[]
     */
    public static function createArray(array $addresses): array
    {
        $addrs = [];
        foreach ($addresses as $address) {
            $addrs[] = self::create($address);
        }

        return $addrs;
    }

    /**
     * Returns true if this address' localpart contains at least one
     * non-ASCII character, and false if it is only ASCII (or empty).
     *
     * This is a helper for Envelope, which has to decide whether to
     * the SMTPUTF8 extensions (RFC 6530 and following) for any given
     * message.
     *
     * The SMTPUTF8 extension is strictly required if any address
     * contains a non-ASCII character in its localpart. If non-ASCII
     * is only used in domains (e.g. horst@freiherr-von-mühlhausen.de)
     * then it is possible to send the message using IDN encoding
     * instead of SMTPUTF8. The most common software will display the
     * message as intended.
     */
    public function hasUnicodeLocalpart(): bool
    {
        return (bool) preg_match('/[\x80-\xFF].*@/', $this->address);
    }

    private static function isValidAddrSpec(string $address): bool
    {
        // the validator parses addresses one character at a time, which makes it the main cost of building simple emails
        if (preg_match(self::SIMPLE_ADDR_SPEC_PATTERN, $address)) {
            return true;
        }

        if (!preg_match(self::ADDR_SPEC_STRUCTURE_PATTERN, $address)) {
            return false;
        }

        // the message id validation is needed as this class also holds the ids of the Message-ID,
        // In-Reply-To and References headers, but it accepts an unquoted "@" in the local part
        if (!self::$validator->isValid($address, class_exists(MessageIDValidation::class) ? new MessageIDValidation() : new RFCValidation())) {
            return false;
        }

        // an address that already complies with the addr-spec needs no further check: the extra
        // "@" then belongs to the domain, e.g. inside a domain-literal (RFC 5322, 3.4.1)
        if (substr_count($address, '@') < 2 || self::$validator->isValid($address, new RFCValidation())) {
            return true;
        }

        return self::$validator->isValid(substr($address, 0, strrpos($address, '@')).'@example.com', new RFCValidation());
    }
}
