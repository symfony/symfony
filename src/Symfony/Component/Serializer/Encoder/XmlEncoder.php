<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Serializer\Encoder;

use Symfony\Component\Serializer\Exception\BadMethodCallException;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerAwareTrait;

/**
 * @author Jordi Boggiano <j.boggiano@seld.be>
 * @author John Wards <jwards@whiteoctober.co.uk>
 * @author Fabian Vogler <fabian@equivalence.ch>
 * @author Kévin Dunglas <dunglas@gmail.com>
 * @author Dany Maillard <danymaillard93b@gmail.com>
 */
class XmlEncoder implements EncoderInterface, DecoderInterface, NormalizationAwareInterface, SerializerAwareInterface
{
    use SerializerAwareTrait;

    public const FORMAT = 'xml';

    public const AS_COLLECTION = 'as_collection';

    /**
     * An array of XML tags that should always be treated as a collection, even when there is only one occurrence.
     */
    public const FORCE_COLLECTION = 'force_collection';

    /**
     * An array of ignored XML node types while decoding, each one of the DOM Predefined XML_* constants.
     */
    public const DECODER_IGNORED_NODE_TYPES = 'decoder_ignored_node_types';

    /**
     * An array of ignored XML node types while encoding, each one of the DOM Predefined XML_* constants.
     */
    public const ENCODER_IGNORED_NODE_TYPES = 'encoder_ignored_node_types';
    public const ENCODING = 'xml_encoding';
    public const FORMAT_OUTPUT = 'xml_format_output';

    /**
     * A bit field of LIBXML_* constants for loading XML documents.
     */
    public const LOAD_OPTIONS = 'load_options';

    /**
     * A bit field of LIBXML_* constants for saving XML documents.
     */
    public const SAVE_OPTIONS = 'save_options';

    public const REMOVE_EMPTY_TAGS = 'remove_empty_tags';
    public const ROOT_NODE_NAME = 'xml_root_node_name';
    public const STANDALONE = 'xml_standalone';
    public const TYPE_CAST_ATTRIBUTES = 'xml_type_cast_attributes';
    public const BIGINT_AS_STRING = 'xml_bigint_as_string';
    public const VERSION = 'xml_version';
    public const CDATA_WRAPPING = 'cdata_wrapping';
    public const CDATA_WRAPPING_NAME_PATTERN = 'cdata_wrapping_name_pattern';
    public const CDATA_WRAPPING_PATTERN = 'cdata_wrapping_pattern';
    public const IGNORE_EMPTY_ATTRIBUTES = 'ignore_empty_attributes';
    public const PRESERVE_NUMERIC_KEYS = 'preserve_numeric_keys';

    /**
     * A two-element list with the strings representing true and false when encoding,
     * e.g. ['true', 'false'] or ['yes', 'no']. Booleans are encoded as 1/0 by default.
     */
    public const BOOLEAN_REPR = 'xml_boolean_repr';

    private array $defaultContext = [
        self::AS_COLLECTION => false,
        self::DECODER_IGNORED_NODE_TYPES => [\XML_PI_NODE, \XML_COMMENT_NODE],
        self::ENCODER_IGNORED_NODE_TYPES => [],
        self::LOAD_OPTIONS => \LIBXML_NONET | \LIBXML_NOBLANKS,
        self::SAVE_OPTIONS => 0,
        self::REMOVE_EMPTY_TAGS => false,
        self::ROOT_NODE_NAME => 'response',
        self::TYPE_CAST_ATTRIBUTES => true,
        self::BIGINT_AS_STRING => false,
        self::CDATA_WRAPPING => true,
        self::CDATA_WRAPPING_NAME_PATTERN => false,
        self::CDATA_WRAPPING_PATTERN => '/[<>&]/',
        self::IGNORE_EMPTY_ATTRIBUTES => false,
        self::PRESERVE_NUMERIC_KEYS => false,
        self::BOOLEAN_REPR => null,
        self::FORCE_COLLECTION => [],
    ];

    public function __construct(array $defaultContext = [])
    {
        $this->defaultContext = array_merge($this->defaultContext, $defaultContext);
    }

    public function encode(mixed $data, string $format, array $context = []): string
    {
        $encoderIgnoredNodeTypes = $context[self::ENCODER_IGNORED_NODE_TYPES] ?? $this->defaultContext[self::ENCODER_IGNORED_NODE_TYPES];
        $ignorePiNode = \in_array(\XML_PI_NODE, $encoderIgnoredNodeTypes, true);
        if ($data instanceof \DOMDocument) {
            return $this->saveXml($data, $ignorePiNode ? $data->documentElement : null);
        }

        $xmlRootNodeName = $context[self::ROOT_NODE_NAME] ?? $this->defaultContext[self::ROOT_NODE_NAME];

        $dom = $this->createDomDocument($context);

        if (null !== $data && !\is_scalar($data)) {
            $root = $dom->createElement($xmlRootNodeName);
            $dom->appendChild($root);
            $this->buildXml($root, $data, $format, $context, $xmlRootNodeName);
        } else {
            $this->appendNode($dom, $data, $format, $context, $xmlRootNodeName);
        }

        return $this->saveXml($dom, $ignorePiNode ? $dom->documentElement : null, $context[self::SAVE_OPTIONS] ?? $this->defaultContext[self::SAVE_OPTIONS]);
    }

    public function decode(string $data, string $format, array $context = []): mixed
    {
        if ('' === trim($data)) {
            throw new NotEncodableValueException('Invalid XML data, it cannot be empty.');
        }

        $decoderIgnoredNodeTypes = $context[self::DECODER_IGNORED_NODE_TYPES] ?? $this->defaultContext[self::DECODER_IGNORED_NODE_TYPES];
        if (!\in_array(\XML_DOCUMENT_TYPE_NODE, $decoderIgnoredNodeTypes, true) && self::hasDocumentType($data)) {
            throw new NotEncodableValueException('Document types are not allowed.');
        }

        $internalErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();

        $dom = new \DOMDocument();
        $dom->loadXML($data, $context[self::LOAD_OPTIONS] ?? $this->defaultContext[self::LOAD_OPTIONS]);

        libxml_use_internal_errors($internalErrors);

        if ($error = libxml_get_last_error()) {
            libxml_clear_errors();

            throw new NotEncodableValueException($error->message);
        }

        $rootNode = null;
        foreach ($dom->childNodes as $child) {
            if (\in_array($child->nodeType, $decoderIgnoredNodeTypes, true)) {
                continue;
            }
            if (\XML_DOCUMENT_TYPE_NODE === $child->nodeType) {
                throw new NotEncodableValueException('Document types are not allowed.');
            }
            if (!$rootNode) {
                $rootNode = $child;
            }
        }

        if (!$rootNode) {
            throw new NotEncodableValueException('Invalid XML data, it does not contain a root node.');
        }

        if ($rootNode->hasChildNodes()) {
            $data = $this->parseXml($rootNode, $context);
            if (\is_array($data)) {
                $data = $this->addXmlNamespaces($data, $rootNode, $dom);
            }

            return $data;
        }

        if (!$rootNode->hasAttributes()) {
            return $rootNode->nodeValue;
        }

        $data = array_merge($this->parseXmlAttributes($rootNode, $context), ['#' => $rootNode->nodeValue]);

        return $this->addXmlNamespaces($data, $rootNode, $dom);
    }

    public function supportsEncoding(string $format): bool
    {
        return self::FORMAT === $format;
    }

    public function supportsDecoding(string $format): bool
    {
        return self::FORMAT === $format;
    }

    final protected function appendXMLString(\DOMNode $node, string $val): bool
    {
        if ('' !== $val) {
            $frag = $node->ownerDocument->createDocumentFragment();
            $frag->appendXML($val);
            $node->appendChild($frag);

            return true;
        }

        return false;
    }

    final protected function appendText(\DOMNode $node, string $val): bool
    {
        $nodeText = $node->ownerDocument->createTextNode($val);
        $node->appendChild($nodeText);

        return true;
    }

    final protected function appendCData(\DOMNode $node, string $val): bool
    {
        $nodeText = $node->ownerDocument->createCDATASection($val);
        $node->appendChild($nodeText);

        return true;
    }

    final protected function appendDocumentFragment(\DOMNode $node, \DOMDocumentFragment $fragment): bool
    {
        $node->appendChild($fragment);

        return true;
    }

    final protected function appendComment(\DOMNode $node, string $data): bool
    {
        // comments are written as is: "-->" would end the comment and turn what follows into markup
        if (str_contains($data, '--') || str_ends_with($data, '-')) {
            throw new NotEncodableValueException('An XML comment cannot contain "--" nor end with "-".');
        }

        $node->appendChild($node->ownerDocument->createComment($data));

        return true;
    }

    /**
     * Checks the name is a valid xml element name.
     */
    final protected function isElementNameValid(string $name): bool
    {
        if (preg_match('#^[a-zA-Z_][a-zA-Z0-9._-]*(?::[a-zA-Z_][a-zA-Z0-9._-]*)?$#D', $name)) {
            return true;
        }

        // \pL also matches letters that XML names don't allow, like "µ"
        return preg_match('#^[\pL_][\pL0-9._:-]*$#ui', $name) && $this->canCreateElement(new \DOMDocument(), $name);
    }

    /**
     * Parse the input DOMNode into an array or a string.
     */
    private function parseXml(\DOMNode $node, array $context = []): array|string
    {
        $data = $this->parseXmlAttributes($node, $context);

        $value = $this->parseXmlValue($node, $context);

        if (!$data) {
            return $value;
        }

        if (!\is_array($value)) {
            $data['#'] = $value;

            return $data;
        }

        if (1 === \count($value) && key($value)) {
            $data[key($value)] = current($value);

            return $data;
        }

        foreach ($value as $key => $val) {
            $data[$key] = $val;
        }

        return $data;
    }

    /**
     * Parse the input DOMNode attributes into an array.
     */
    private function parseXmlAttributes(\DOMNode $node, array $context = []): array
    {
        if (!$node->hasAttributes()) {
            return [];
        }

        $data = [];
        $typeCastAttributes = (bool) ($context[self::TYPE_CAST_ATTRIBUTES] ?? $this->defaultContext[self::TYPE_CAST_ATTRIBUTES]);

        foreach ($node->attributes as $attr) {
            $value = $attr->nodeValue;

            if (!$typeCastAttributes || !is_numeric($value) || (isset($value[1]) && '0' === $value[0] && '.' !== $value[1])) {
                $data['@'.$attr->nodeName] = $value;

                continue;
            }

            if (false !== $val = filter_var($value, \FILTER_VALIDATE_INT)) {
                $data['@'.$attr->nodeName] = $val;

                continue;
            }

            $bigintAsString = $context[self::BIGINT_AS_STRING] ?? $this->defaultContext[self::BIGINT_AS_STRING];
            $data['@'.$attr->nodeName] = $bigintAsString && false === strpbrk($value, '.eE') ? $value : (float) $value;
        }

        return $data;
    }

    /**
     * Parse the input DOMNode value (content and children) into an array or a string.
     */
    private function parseXmlValue(\DOMNode $node, array $context = []): array|string
    {
        if (!$node->hasChildNodes()) {
            return $node->nodeValue;
        }

        $decoderIgnoredNodeTypes = $context[self::DECODER_IGNORED_NODE_TYPES] ?? $this->defaultContext[self::DECODER_IGNORED_NODE_TYPES];

        if (null !== $text = $this->parseXmlText($node, $decoderIgnoredNodeTypes)) {
            return $text;
        }

        $value = [];
        foreach ($node->childNodes as $subnode) {
            if (\in_array($subnode->nodeType, $decoderIgnoredNodeTypes, true)) {
                continue;
            }

            if ($this->continuesCdataSection($subnode)) {
                $value[$subnode->nodeName][array_key_last($value[$subnode->nodeName])] .= $subnode->nodeValue;

                continue;
            }

            $val = $this->parseXml($subnode, $context);

            if ('item' === $subnode->nodeName && $subnode instanceof \DOMElement && isset($val['@key'])) {
                $value[$subnode->getAttribute('key')] = 2 === \count($val) && isset($val['#']) ? $val['#'] : $val;
            } else {
                $value[$subnode->nodeName][] = $val;
            }
        }

        $asCollection = $context[self::AS_COLLECTION] ?? $this->defaultContext[self::AS_COLLECTION];
        $forceCollection = $context[self::FORCE_COLLECTION] ?? $this->defaultContext[self::FORCE_COLLECTION];
        foreach ($value as $key => $val) {
            if (!$asCollection && \is_array($val) && 1 === \count($val) && !\in_array($key, $forceCollection, true)) {
                $value[$key] = current($val);
            }
        }

        return $value;
    }

    /**
     * Returns the text of a node that contains only text or only CDATA sections besides the ignored nodes, or null when it contains anything else.
     *
     * @param list<int> $ignoredNodeTypes
     */
    private function parseXmlText(\DOMNode $node, array $ignoredNodeTypes): ?string
    {
        $type = $text = null;
        foreach ($node->childNodes as $subnode) {
            if (\in_array($subnode->nodeType, [\XML_TEXT_NODE, \XML_CDATA_SECTION_NODE], true)) {
                $type ??= $subnode->nodeType;
                if ($type !== $subnode->nodeType) {
                    return null;
                }

                $text .= $subnode->nodeValue;
            } elseif (!\in_array($subnode->nodeType, $ignoredNodeTypes, true)) {
                return null;
            }
        }

        return $text;
    }

    /**
     * Checks if a CDATA section directly follows another one; libxml merged such sections before version 2.14.
     */
    private function continuesCdataSection(\DOMNode $node): bool
    {
        return \XML_CDATA_SECTION_NODE === $node->nodeType
            && \XML_CDATA_SECTION_NODE === $node->previousSibling?->nodeType;
    }

    private function addXmlNamespaces(array $data, \DOMNode $node, \DOMDocument $document): array
    {
        if (\extension_loaded('simplexml')) {
            // the "namespace::*" XPath query takes quadratic time in the number of declarations
            foreach (array_reverse(simplexml_import_dom($node)->getDocNamespaces(false, false), true) as $prefix => $uri) {
                // older versions of libxml keep "&" as "&#38;" in namespace URIs
                $data['' === $prefix ? '@xmlns' : '@xmlns:'.$prefix] = '' === $uri ? null : str_replace('&#38;', '&', $uri);
            }

            unset($data['@xmlns:xml']);

            return $data;
        }

        $xpath = new \DOMXPath($document);

        foreach ($xpath->query('namespace::*', $node) as $nsNode) {
            $data['@'.$nsNode->nodeName] = $nsNode->nodeValue;
        }

        unset($data['@xmlns:xml']);

        return $data;
    }

    /**
     * Parse the data and convert it to DOMElements.
     *
     * @throws NotEncodableValueException
     */
    private function buildXml(\DOMNode $parentNode, mixed $data, string $format, array $context, ?string $xmlRootNodeName = null): bool
    {
        $append = true;
        $removeEmptyTags = $context[self::REMOVE_EMPTY_TAGS] ?? $this->defaultContext[self::REMOVE_EMPTY_TAGS] ?? false;
        $preserveNumericKeys = $context[self::PRESERVE_NUMERIC_KEYS] ?? $this->defaultContext[self::PRESERVE_NUMERIC_KEYS] ?? false;
        $encoderIgnoredNodeTypes = $context[self::ENCODER_IGNORED_NODE_TYPES] ?? $this->defaultContext[self::ENCODER_IGNORED_NODE_TYPES];

        if (\is_array($data) || ($data instanceof \Traversable && (null === $this->serializer || !$this->serializer->supportsNormalization($data, $format)))) {
            foreach ($data as $key => $data) {
                // Ah this is the magic @ attribute types.
                if (str_starts_with($key, '@') && $this->isElementNameValid($attributeName = substr($key, 1))) {
                    if (null !== $data && !\is_scalar($data)) {
                        if (null === $this->serializer) {
                            throw new BadMethodCallException(\sprintf('The serializer needs to be set to allow "%s()" to be used with object data.', __METHOD__));
                        }

                        $data = $this->serializer->normalize($data, $format, $context);
                    }
                    if (\is_bool($data)) {
                        $data = null !== ($booleanRepr = $this->getBooleanRepr($context)) ? $booleanRepr[$data ? 0 : 1] : (int) $data;
                    }

                    if ($context[self::IGNORE_EMPTY_ATTRIBUTES] ?? $this->defaultContext[self::IGNORE_EMPTY_ATTRIBUTES]) {
                        if (null === $data || '' === $data) {
                            continue;
                        }
                    }

                    if (\is_string($data) && str_contains($data, "\0")) {
                        throw new NotEncodableValueException('An XML attribute value cannot contain a null byte.');
                    }

                    $parentNode->setAttribute($attributeName, $data ?? '');
                } elseif ('#' === $key) {
                    $append = $this->selectNodeType($parentNode, $data, $format, $context);
                } elseif ('#comment' === $key) {
                    if (!\in_array(\XML_COMMENT_NODE, $encoderIgnoredNodeTypes, true)) {
                        foreach (\is_array($data) ? $data : [$data] as $comment) {
                            $append = $this->appendComment($parentNode, $comment);
                        }
                    }
                } elseif (\is_array($data) && !is_numeric($key) && ($this->isElementNameValid($key) || $this->canCreateElement($parentNode->ownerDocument, $key))) {
                    // Is this array fully numeric keys?
                    if (!$preserveNumericKeys && $data && null === array_find_key($data, static fn ($v, $k) => \is_string($k))) {
                        /*
                         * Create nodes to append to $parentNode based on the $key of this array
                         * Produces <xml><item>0</item><item>1</item></xml>
                         * From ["item" => [0,1]];.
                         */
                        foreach ($data as $subData) {
                            $append = $this->appendNode($parentNode, $subData, $format, $context, $key);
                        }
                    } else {
                        $append = $this->appendNode($parentNode, $data, $format, $context, $key);
                    }
                } elseif (is_numeric($key) || !$this->isElementNameValid($key)) {
                    $append = $this->appendNode($parentNode, $data, $format, $context, 'item', $key);
                } elseif (null !== $data || !$removeEmptyTags) {
                    $append = $this->appendNode($parentNode, $data, $format, $context, $key);
                }
            }

            return $append;
        }

        if (\is_object($data)) {
            if (null === $this->serializer) {
                throw new BadMethodCallException(\sprintf('The serializer needs to be set to allow "%s()" to be used with object data.', __METHOD__));
            }

            $data = $this->serializer->normalize($data, $format, $context);
            if (null !== $data && !\is_scalar($data)) {
                return $this->buildXml($parentNode, $data, $format, $context, $xmlRootNodeName);
            }

            // top level data object was normalized into a scalar
            if (!$parentNode->parentNode->parentNode) {
                $root = $parentNode->parentNode;
                $root->removeChild($parentNode);

                return $this->appendNode($root, $data, $format, $context, $xmlRootNodeName);
            }

            return $this->appendNode($parentNode, $data, $format, $context, 'data');
        }

        throw new NotEncodableValueException('An unexpected value could not be serialized: '.(!\is_resource($data) ? var_export($data, true) : '"'.get_resource_type($data).'" resource'));
    }

    /**
     * Selects the type of node to create and appends it to the parent.
     */
    private function appendNode(\DOMNode $parentNode, mixed $data, string $format, array $context, string $nodeName, ?string $key = null): bool
    {
        $dom = $parentNode instanceof \DOMDocument ? $parentNode : $parentNode->ownerDocument;
        $node = $dom->createElement($nodeName);
        if (null !== $key) {
            $node->setAttribute('key', $key);
        }
        $appendNode = $this->selectNodeType($node, $data, $format, $context);
        // we may have decided not to append this node, either in error or if its $nodeName is not valid
        if ($appendNode) {
            $parentNode->appendChild($node);
        }

        return $appendNode;
    }

    /**
     * Checks if a value contains any characters which would require CDATA wrapping.
     *
     * @param array<string, mixed> $context
     */
    private function needsCdataWrapping(string $name, string $val, array $context): bool
    {
        // Parsers replace carriage returns with line feeds and CDATA sections can't contain references to keep them
        return !str_contains($val, "\r")
                && ($context[self::CDATA_WRAPPING] ?? $this->defaultContext[self::CDATA_WRAPPING])
                && (preg_match($context[self::CDATA_WRAPPING_PATTERN] ?? $this->defaultContext[self::CDATA_WRAPPING_PATTERN], $val)
                || (($context[self::CDATA_WRAPPING_NAME_PATTERN] ?? $this->defaultContext[self::CDATA_WRAPPING_NAME_PATTERN]) && preg_match($context[self::CDATA_WRAPPING_NAME_PATTERN] ?? $this->defaultContext[self::CDATA_WRAPPING_NAME_PATTERN], $name))
                );
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function getBooleanRepr(array $context): ?array
    {
        $booleanRepr = \array_key_exists(self::BOOLEAN_REPR, $context) ? $context[self::BOOLEAN_REPR] : $this->defaultContext[self::BOOLEAN_REPR];

        if (null === $booleanRepr) {
            return null;
        }

        if (!\is_array($booleanRepr) || [0, 1] !== array_keys($booleanRepr) || '' === $booleanRepr[0] || '' === $booleanRepr[1] || !\is_string($booleanRepr[0]) || !\is_string($booleanRepr[1])) {
            throw new InvalidArgumentException(\sprintf('The "%s" context option must be a list of the two non-empty strings representing true and false, e.g. ["true", "false"].', self::BOOLEAN_REPR));
        }

        return [$booleanRepr[0], $booleanRepr[1]];
    }

    /**
     * Tests the value being passed and decide what sort of element to create.
     *
     * @throws NotEncodableValueException
     */
    private function selectNodeType(\DOMNode $node, mixed $val, string $format, array $context): bool
    {
        if (\is_array($val)) {
            return $this->buildXml($node, $val, $format, $context);
        } elseif ($val instanceof \SimpleXMLElement) {
            $child = $node->ownerDocument->importNode(dom_import_simplexml($val), true);
            $node->appendChild($child);
        } elseif ($val instanceof \Traversable && (!$this->serializer instanceof NormalizerInterface || !$this->serializer->supportsNormalization($val, $format))) {
            $this->buildXml($node, $val, $format, $context);
        } elseif ($val instanceof \DOMNode) {
            $child = $node->ownerDocument->importNode($val, true);
            $node->appendChild($child);
        } elseif (\is_object($val)) {
            if (null === $this->serializer) {
                throw new BadMethodCallException(\sprintf('The serializer needs to be set to allow "%s()" to be used with object data.', __METHOD__));
            }

            return $this->selectNodeType($node, $this->serializer->normalize($val, $format, $context), $format, $context);
        } elseif (\is_string($val) && str_contains($val, "\0")) {
            throw new NotEncodableValueException('XML text cannot contain a null byte.');
        } elseif (is_numeric($val)) {
            return $this->appendText($node, is_nan($val) ? 'NAN' : (string) $val);
        } elseif (\is_string($val) && $this->needsCdataWrapping($node->nodeName, $val, $context)) {
            return $this->appendCData($node, $val);
        } elseif (\is_string($val)) {
            return $this->appendText($node, $val);
        } elseif (\is_bool($val)) {
            if (null !== $booleanRepr = $this->getBooleanRepr($context)) {
                return $this->appendText($node, $booleanRepr[$val ? 0 : 1]);
            }

            return $this->appendText($node, (int) $val);
        }

        return true;
    }

    /**
     * Tells whether libxml could parse a document type in the document, since it processes its internal subset before it can be refused.
     */
    private static function hasDocumentType(string $data): bool
    {
        // in UTF-16 and UCS-4, ASCII characters become single bytes once NUL bytes are removed, and some decoders skip byte order marks anywhere
        $text = ($wide = str_contains($data, "\0")) ? str_replace(["\0", "\xFE", "\xFF"], '', $data) : $data;
        $text = preg_replace('/^(?:\xEF\xBB\xBF|\xFE\xFF|\xFF\xFE)/', '', $text);

        if (!preg_match('/^[ \t\r\n]*+</', $text)) {
            return str_starts_with($text, "\x4C\x6F\xA7\x94"); // EBCDIC
        }

        $offset = 0;
        $factor = 1;
        if (preg_match('/^<\?xml[ \t\r\n]/', $text)) {
            // libxml also reads the encoding of declarations that it reports as malformed
            if (!preg_match('/^<\?xml[ \t\r\n]++version[ \t\r\n]*+=[ \t\r\n]*+(["\'])1\.\d++\1(?:[ \t\r\n]++encoding[ \t\r\n]*+=[ \t\r\n]*+(["\'])([A-Za-z][A-Za-z0-9._-]*+)\2)?(?:[ \t\r\n]*+standalone[ \t\r\n]*+=[ \t\r\n]*+(["\'])(?:yes|no)\4)?[ \t\r\n]*+\?>/', $text, $m)) {
                return true;
            }
            $offset = \strlen($m[0]);

            if ('' !== ($m[3] ?? '') && !preg_match('/^(?:utf-?(?:8|16(?:[bl]e)?)|(?:us-)?ascii|iso-8859-\d++|windows-125\d)$/i', $m[3])) {
                // libxml reads what follows the declaration with the declared encoding
                if ($wide || !\function_exists('iconv') || false === $decoded = @iconv($m[3], 'UTF-8', $text)) {
                    return true;
                }
                $text .= "\n".$decoded;
                $wide = true;
            }

            if (!preg_match('/^(?:utf-?8|(?:us-)?ascii)?$/i', $m[3] ?? '')) {
                // libxml applies its limits to the decoded content, where a byte of the document can take three
                $factor = 3;
            }
        }

        if (!str_contains($text, '<!DOCTYPE')) {
            return false;
        }

        // a document type can only follow the XML declaration, comments, processing instructions and white space;
        // libxml gives up the ones that exceed its limits and reads their content as markup, hence the limit on their length
        return $wide || !preg_match('/\G(?:[ \t\r\n]++|<!--(?:[^-\0-\x08\x0B\x0C\x0E-\x1F]++|-[^-\0-\x08\x0B\x0C\x0E-\x1F])*+-->|<\?(?![xX][mM][lL][ \t\r\n?])[A-Za-z_:\x80-\xFF][\w.:\x80-\xFF-]*+(?:[ \t\r\n](?:[^?\0-\x08\x0B\x0C\x0E-\x1F]++|\?(?!>))*+)?\?>)*+<[A-Za-z_:\x80-\xFF]/', $text, $m, 0, $offset) || 50000 < $factor * \strlen($m[0]);
    }

    /**
     * Create a DOM document, taking serializer options into account.
     */
    private function createDomDocument(array $context): \DOMDocument
    {
        $document = new \DOMDocument();

        // Set an attribute on the DOM document specifying, as part of the XML declaration,
        $xmlOptions = [
            // nicely formats output with indentation and extra space
            self::FORMAT_OUTPUT => 'formatOutput',
            // the version number of the document
            self::VERSION => 'xmlVersion',
            // the encoding of the document
            self::ENCODING => 'encoding',
            // whether the document is standalone
            self::STANDALONE => 'xmlStandalone',
        ];
        foreach ($xmlOptions as $xmlOption => $documentProperty) {
            if ($contextOption = $context[$xmlOption] ?? $this->defaultContext[$xmlOption] ?? false) {
                $document->$documentProperty = $contextOption;
            }
        }

        return $document;
    }

    /**
     * @throws NotEncodableValueException
     */
    private function saveXml(\DOMDocument $document, ?\DOMNode $node = null, ?int $options = null): string
    {
        $prevErrorHandler = set_error_handler(static function ($type, $message, $file, $line, $context = []) use (&$prevErrorHandler) {
            if (\E_ERROR === $type || \E_WARNING === $type) {
                throw new NotEncodableValueException($message);
            }

            return $prevErrorHandler ? $prevErrorHandler($type, $message, $file, $line, $context) : false;
        });
        try {
            return $document->saveXML($node, $options);
        } finally {
            restore_error_handler();
        }
    }

    private function canCreateElement(\DOMDocument $document, string $name): bool
    {
        // decode() rejects names that are not qualified names, like ":a", "a:" or "a:1"
        if (!preg_match('#^[^:]+(?::[^:\-.0-9\x{B7}\x{300}-\x{36F}\x{203F}\x{2040}][^:]*)?$#Du', $name)) {
            return false;
        }

        try {
            $document->createElement($name);

            return true;
        } catch (\DOMException) {
            return false;
        }
    }
}
