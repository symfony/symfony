<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Validator\Constraints;

use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\InvalidArgumentException;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * @author Mokhtar Tlili <tlili.mokhtar@gmail.com>
 */
class XmlValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof Xml) {
            throw new UnexpectedTypeException($constraint, Xml::class);
        }

        if (null === $value || '' === $value) {
            return;
        }

        if (!\is_scalar($value) && !$value instanceof \Stringable) {
            throw new UnexpectedValueException($value, 'string');
        }

        $value = (string) $value;

        if (\strlen($value) > $constraint->maxSize) {
            $this->context->buildViolation($constraint->tooLargeMessage)
                ->setParameter('{{ size }}', (string) \strlen($value))
                ->setParameter('{{ limit }}', (string) $constraint->maxSize)
                ->setCode(Xml::TOO_LARGE_ERROR)
                ->addViolation();

            return;
        }

        $previousUseErrors = libxml_use_internal_errors(true);

        try {
            // First, check if XML is well-formed
            if ((\LIBXML_VERSION < 21200 && self::hasMarkupDeclarations($value)) || false === $doc = simplexml_load_string($value, \SimpleXMLElement::class, \LIBXML_NONET)) {
                $this->context->buildViolation($constraint->formatMessage)
                    ->setParameter('{{ value }}', $this->formatValue($value))
                    ->setCode(Xml::INVALID_XML_ERROR)
                    ->addViolation();

                libxml_clear_errors();

                return;
            }

            // Second, validate against XML Schema if schemaPath provided
            if ($schemaPath = $constraint->schemaPath) {
                $dom = dom_import_simplexml($doc)->ownerDocument;
                libxml_clear_errors();
                $schemaPath = realpath($schemaPath) ?: $schemaPath;

                if (@$dom->schemaValidate($schemaPath, $constraint->schemaFlags | \LIBXML_NONET)) {
                    return;
                }
                $errors = libxml_get_errors();
                libxml_clear_errors();
                $schemaPathNormalized = str_replace(\DIRECTORY_SEPARATOR, '/', $schemaPath);

                foreach ($errors as $error) {
                    if ($schemaPathNormalized && str_ends_with($error->file, $schemaPathNormalized)) {
                        throw new InvalidArgumentException(\sprintf('The XSD schema file "%s" is not valid.', $schemaPath));
                    }
                    $schemaPathNormalized = false;
                    $this->context->buildViolation($constraint->schemaMessage)
                        ->setParameter('{{ error }}', $error->message)
                        ->setParameter('{{ line }}', $error->line)
                        ->setCode(Xml::INVALID_SCHEMA_ERROR)
                        ->addViolation();
                }
            }
        } finally {
            libxml_use_internal_errors($previousUseErrors);
        }
    }

    /**
     * Before libxml 2.11 for entities and 2.12 for attribute defaults, the declarations of an internal subset make the
     * cost of parsing a document and of reading its values grow much faster than the document itself. They are looked
     * for in the text that libxml decodes, and a document whose encoding is ambiguous or can't be decoded is refused.
     */
    private static function hasMarkupDeclarations(string $value): bool
    {
        if (str_starts_with($value, "\x4C\x6F\xA7\x94")) {
            return true; // EBCDIC
        }

        // in UTF-16 and UTF-32, ASCII characters become single bytes once NUL bytes are removed, and some decoders skip byte order marks anywhere
        $texts = str_contains($value, "\0") ? [str_replace(["\0", "\xFE", "\xFF"], '', $value)] : [];
        $encoding = null;

        if (str_starts_with($value, "\xEF\xBB\xBF")) {
            $value = substr($value, 3);
        } elseif (str_starts_with($value, "\xFE\xFF") || str_starts_with($value, "\xFF\xFE")) {
            $encoding = "\xFE" === $value[0] ? 'UTF-16BE' : 'UTF-16LE';
            $value = substr($value, 2);
        } else {
            $encoding = ["\0<\0?" => 'UTF-16BE', "<\0?\0" => 'UTF-16LE', "\0\0\0<" => 'UTF-32BE', "<\0\0\0" => 'UTF-32LE'][substr($value, 0, 4)] ?? null;
        }

        if (null !== $encoding && null === $value = self::decode($value, $encoding)) {
            return true;
        }

        $texts[] = $value;
        preg_match('/^<\?xml[^>]*+/', $value, $declaration);
        preg_match_all('/encoding\s*=\s*["\']([a-z][\w.-]*+)/i', $declaration[0] ?? '', $names);

        foreach ($names[1] as $name) {
            if (null !== $encoding) {
                // depending on its version, libxml ignores another declared encoding or switches to it anywhere
                if (!\in_array(strtoupper($name), ['UTF-8', substr($encoding, 0, 6), $encoding], true)) {
                    return true;
                }
            } elseif (!preg_match('/^utf-?8$/i', $name)) {
                // libxml may decode what follows with the declared encoding, which must then read the declaration as is
                if (null === ($text = self::decode($value, $name)) || !str_starts_with($text, $declaration[0])) {
                    return true;
                }
                $texts[] = $text;
            }
        }

        foreach ($texts as $text) {
            if (str_contains($text, '<!DOCTYPE') && (str_contains($text, '<!ENTITY') || str_contains($text, '<!ATTLIST'))) {
                return true;
            }
        }

        return false;
    }

    private static function decode(string $content, string $encoding): ?string
    {
        return \function_exists('iconv') && false !== ($content = @iconv($encoding, 'UTF-8', $content)) ? $content : null;
    }
}
