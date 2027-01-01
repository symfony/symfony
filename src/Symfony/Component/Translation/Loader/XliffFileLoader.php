<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Loader;

use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Config\Util\Exception\InvalidXmlException;
use Symfony\Component\Config\Util\Exception\XmlParsingException;
use Symfony\Component\Config\Util\XmlUtils;
use Symfony\Component\Translation\Exception\InvalidResourceException;
use Symfony\Component\Translation\Exception\NotFoundResourceException;
use Symfony\Component\Translation\Exception\RuntimeException;
use Symfony\Component\Translation\MessageCatalogue;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\Util\XliffUtils;

/**
 * XliffFileLoader loads translations from XLIFF files.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
class XliffFileLoader implements LoaderInterface
{
    /**
     * @var string[]
     */
    private array $skipValidationDirs = [];

    /**
     * @param string[] $skipValidationDirs Directories holding XLIFF files that are known to be valid, which are loaded without validating them against the XLIFF schema
     */
    public function __construct(array $skipValidationDirs = [])
    {
        $this->skipValidationDirs = $skipValidationDirs;
    }

    public function load(mixed $resource, string $locale, string $domain = 'messages'): MessageCatalogue
    {
        if (!class_exists(XmlUtils::class)) {
            throw new RuntimeException('Loading translations from the Xliff format requires the Symfony Config component.');
        }

        if (!$this->isXmlString($resource)) {
            if (!stream_is_local($resource)) {
                throw new InvalidResourceException(\sprintf('This is not a local file "%s".', $resource));
            }

            if (!file_exists($resource)) {
                throw new NotFoundResourceException(\sprintf('File "%s" not found.', $resource));
            }

            if (!is_file($resource)) {
                throw new InvalidResourceException(\sprintf('This is neither a file nor an XLIFF string "%s".', $resource));
            }
        }

        $fileResource = is_file($resource) && class_exists(FileResource::class) ? new FileResource($resource) : null;

        try {
            if ($this->isXmlString($resource)) {
                $dom = XmlUtils::parse($resource);
            } else {
                $dom = XmlUtils::loadFile($resource);
            }
        } catch (\InvalidArgumentException|XmlParsingException|InvalidXmlException $e) {
            throw new InvalidResourceException(\sprintf('Unable to load "%s": ', $resource).$e->getMessage(), $e->getCode(), $e);
        }

        $this->validate($dom, $resource);

        $catalogue = new MessageCatalogue($locale);
        $this->extract($dom, $catalogue, $domain);

        if (null !== $fileResource) {
            $catalogue->addResource($fileResource);
        }

        return $catalogue;
    }

    private function validate(\DOMDocument $dom, string $resource): void
    {
        if (!$this->isXmlString($resource)) {
            foreach ($this->skipValidationDirs as $dir) {
                if (str_starts_with($resource, $dir.'/') || str_starts_with($resource, $dir.\DIRECTORY_SEPARATOR)) {
                    return;
                }
            }
        }

        if ($errors = XliffUtils::validateSchema($dom)) {
            throw new InvalidResourceException(\sprintf('Invalid resource provided: "%s"; Errors: ', $resource).XliffUtils::getErrorsAsString($errors));
        }
    }

    private function extract(\DOMDocument $dom, MessageCatalogue $catalogue, string $domain): void
    {
        $xliffVersion = XliffUtils::getVersionNumber($dom);

        if ('1.2' === $xliffVersion) {
            $this->extractXliff1($dom, $catalogue, $domain);
        }

        if (\in_array($xliffVersion, ['2.0', '2.1', '2.2'], true)) {
            $this->extractXliff2($dom, $catalogue, $domain);
        }
    }

    /**
     * Extract messages and metadata from DOMDocument into a MessageCatalogue.
     */
    private function extractXliff1(\DOMDocument $dom, MessageCatalogue $catalogue, string $domain): void
    {
        $xml = simplexml_import_dom($dom);
        $encoding = $dom->encoding ? strtoupper($dom->encoding) : null;

        $namespace = 'urn:oasis:names:tc:xliff:document:1.2';
        $xml->registerXPathNamespace('xliff', $namespace);

        $messages = [];
        foreach ($xml->xpath('//xliff:file') as $file) {
            $original = (string) $file->attributes()['original'];

            $file->registerXPathNamespace('xliff', $namespace);

            foreach ($file->xpath('.//xliff:prop') as $prop) {
                $catalogue->setCatalogueMetadata($prop->attributes()['prop-type'], (string) $prop, $domain);
            }

            foreach ($file->xpath('.//xliff:trans-unit') as $unit) {
                $attributes = $unit->attributes();
                $translation = $unit->children($namespace);

                if (!(isset($attributes['resname']) || isset($translation->source))) {
                    continue;
                }

                $sourceText = isset($translation->source) ? $this->getText($translation->source) : '';
                $source = isset($attributes['resname']) && $attributes['resname'] ? (string) $attributes['resname'] : $sourceText;
                $targetNode = $translation->target ?? null;
                $targetAttributes = $targetNode?->attributes();

                // If the xlf file has another encoding specified, try to convert it because
                // simple_xml will always return utf-8 encoded values
                $target = $this->utf8ToCharset(null !== $targetNode ? $this->getText($targetNode) : $sourceText, $encoding);
                $untranslated = null !== $targetNode
                    && 'needs-translation' === (string) $targetAttributes['state']
                    && \in_array($this->getText($targetNode), [$source, $sourceText], true);

                if (!$untranslated) {
                    $messages[$source] = $target;
                } elseif (isset($messages[$source])) {
                    continue;
                }

                $metadata = [
                    'source' => $sourceText,
                    'file' => [
                        'original' => $original,
                    ],
                ];
                if ($notes = $this->parseNotesMetadata($translation->note, $encoding)) {
                    $metadata['notes'] = $notes;
                }

                if ($targetAttributes) {
                    $metadata['target-attributes'] = [];
                    foreach ($targetAttributes as $key => $value) {
                        $metadata['target-attributes'][$key] = (string) $value;
                    }
                }

                if (isset($attributes['id'])) {
                    $metadata['id'] = (string) $attributes['id'];
                }

                if ($untranslated) {
                    // the message is not part of the catalogue, this allows writing it back to the file
                    $metadata['untranslated-target'] = $target;
                }

                $catalogue->setMetadata($source, $metadata, $domain);
            }
        }

        $catalogue->add($messages, $domain);
    }

    private function extractXliff2(\DOMDocument $dom, MessageCatalogue $catalogue, string $domain): void
    {
        $xml = simplexml_import_dom($dom);
        $encoding = $dom->encoding ? strtoupper($dom->encoding) : null;

        $xml->registerXPathNamespace('mda', 'urn:oasis:names:tc:xliff:metadata:2.0');

        foreach ($xml->xpath('//mda:meta') as $meta) {
            $catalogue->setCatalogueMetadata($meta->attributes()['type'] ?? '', (string) $meta, $domain);
        }

        $namespace = $dom->documentElement->namespaceURI;
        $messages = [];
        foreach ($dom->getElementsByTagNameNS($namespace, 'unit') as $element) {
            $unit = simplexml_import_dom($element);
            $children = $unit->children($namespace);

            if (null !== $pgsSwitch = $unit->attributes('urn:oasis:names:tc:xliff:pgs:1.0')['switch'] ?? null) {
                // the unit goes to the ICU domain, which removes its id from $domain: keep the order of both writes
                $catalogue->add($messages, $domain);
                $messages = [];
                $this->extractXliff2PgsUnit($unit, $children, $catalogue, $domain, (string) $pgsSwitch, $encoding);
                continue;
            }

            $name = $unit->attributes()['name'];
            foreach ($children->segment as $segment) {
                $targetNode = $segment->target ?? null;
                if (null !== $name) {
                    [$sourceText, $target] = $this->getUnitTexts($children);
                } else {
                    $sourceText = isset($segment->source) ? $this->getText($segment->source) : '';
                    $target = null !== $targetNode ? $this->getText($targetNode) : $sourceText;
                }
                $source = (string) ($name ?? $sourceText);

                // If the xlf file has another encoding specified, try to convert it because
                // simple_xml will always return utf-8 encoded values
                $messages[$source] = $this->utf8ToCharset($target, $encoding);

                $metadata = [
                    'source' => $sourceText,
                ];
                if ($segmentAttributes = $segment->attributes()) {
                    $metadata['segment-attributes'] = [];
                    foreach ($segmentAttributes as $key => $value) {
                        $metadata['segment-attributes'][$key] = (string) $value;
                    }
                }

                if (null !== $targetNode && $targetAttributes = $targetNode->attributes()) {
                    $metadata['target-attributes'] = [];
                    foreach ($targetAttributes as $key => $value) {
                        $metadata['target-attributes'][$key] = (string) $value;
                    }
                }

                if (isset($children->notes)) {
                    $metadata['notes'] = [];
                    foreach ($children->notes->note as $noteNode) {
                        $note = [];
                        foreach ($noteNode->attributes() as $key => $value) {
                            $note[$key] = (string) $value;
                        }
                        $note['content'] = (string) $noteNode;
                        $metadata['notes'][] = $note;
                    }
                }

                $catalogue->setMetadata($source, $metadata, $domain);

                if (null !== $name) {
                    break;
                }
            }
        }

        $catalogue->add($messages, $domain);
    }

    /**
     * Joins the segments of an XLIFF 2 unit, e.g. its sentences, and the ignorable content between them.
     *
     * @return array{string, string} The source and the target
     */
    private function getUnitTexts(\SimpleXMLElement $children): array
    {
        $source = '';
        $targets = [];
        $position = 0;
        foreach ($children as $name => $part) {
            if ('segment' === $name || 'ignorable' === $name) {
                ++$position;
                $source .= $sourceText = isset($part->source) ? $this->getText($part->source) : '';
                $targets[] = [(int) ($part->target->attributes()['order'] ?? $position), isset($part->target) ? $this->getText($part->target) : $sourceText];
            }
        }
        usort($targets, static fn ($a, $b) => $a[0] <=> $b[0]);

        return [$source, implode('', array_column($targets, 1))];
    }

    private function extractXliff2PgsUnit(\SimpleXMLElement $unit, \SimpleXMLElement $children, MessageCatalogue $catalogue, string $domain, string $pgsSwitch, ?string $encoding): void
    {
        $switches = $this->parsePgsSwitch($pgsSwitch);
        $attributes = $unit->attributes();
        $source = (string) ($attributes['name'] ?? $attributes['id']);

        $cases = [];
        foreach ($children->segment as $segment) {
            if (null === $pgsCase = $segment->attributes('urn:oasis:names:tc:xliff:pgs:1.0')['case'] ?? null) {
                continue;
            }

            $cases[(string) $pgsCase] = $this->extractPgsSegmentText($segment->target ?? $segment->source, $switches);
        }

        $intlDomain = $domain.MessageCatalogueInterface::INTL_DOMAIN_SUFFIX;
        $catalogue->set($source, $this->utf8ToCharset($this->buildIcuMessage($switches, $cases), $encoding), $intlDomain);

        $metadata = ['pgs-switch' => $pgsSwitch];
        if (isset($children->notes)) {
            $metadata['notes'] = [];
            foreach ($children->notes->note as $noteNode) {
                $note = [];
                foreach ($noteNode->attributes() as $key => $value) {
                    $note[$key] = (string) $value;
                }
                $note['content'] = (string) $noteNode;
                $metadata['notes'][] = $note;
            }
        }

        $catalogue->setMetadata($source, $metadata, $intlDomain);
    }

    private function parsePgsSwitch(string $pgsSwitch): array
    {
        $trimmed = trim($pgsSwitch);
        if ('' === $trimmed) {
            throw new InvalidResourceException('The pgs:switch attribute must not be empty.');
        }

        $switches = [];
        foreach (preg_split('/\s+/', $trimmed) as $item) {
            $parts = explode(':', $item, 2);
            if (2 !== \count($parts) || '' === $parts[0] || '' === $parts[1]) {
                throw new InvalidResourceException(\sprintf('The pgs:switch token "%s" must use the "type:variable" form.', $item));
            }
            $switches[] = ['type' => $parts[0], 'variable' => $parts[1]];
        }

        return $switches;
    }

    private function extractPgsSegmentText(\SimpleXMLElement $element, array $switches): string
    {
        $pluralVariables = [];
        foreach ($switches as $switch) {
            if ('plural' === $switch['type'] || 'ordinal' === $switch['type']) {
                $pluralVariables[$switch['variable']] = true;
            }
        }

        return $this->collectPgsText(dom_import_simplexml($element), $pluralVariables);
    }

    private function collectPgsText(\DOMNode $node, array $pluralVariables): string
    {
        $text = '';
        foreach ($node->childNodes as $child) {
            if (\XML_TEXT_NODE === $child->nodeType || \XML_CDATA_SECTION_NODE === $child->nodeType) {
                $text .= $child->textContent;
                continue;
            }

            if (\XML_ELEMENT_NODE !== $child->nodeType) {
                continue;
            }

            if ('ph' === $child->localName) {
                $disp = $child->getAttribute('disp');
                if ('' !== $disp && isset($pluralVariables[$disp])) {
                    $text .= '#';
                } elseif ('' !== $disp) {
                    $text .= '{'.$disp.'}';
                }
                continue;
            }

            if (\in_array($child->localName, ['pc', 'mrk'], true)) {
                $text .= $this->collectPgsText($child, $pluralVariables);
                continue;
            }

            if ('cp' === $child->localName) {
                $hex = $child->getAttribute('hex');
                if ('' !== $hex && ctype_xdigit($hex)) {
                    $codepoint = hexdec($hex);
                    if ($codepoint <= 0x10FFFF && ($codepoint < 0xD800 || $codepoint > 0xDFFF)) {
                        $text .= mb_chr($codepoint, 'UTF-8');
                    }
                }
                continue;
            }

            if (\in_array($child->localName, ['sc', 'ec', 'sm', 'em'], true)) {
                continue;
            }

            $text .= $this->collectPgsText($child, $pluralVariables);
        }

        return $text;
    }

    private function buildIcuMessage(array $switches, array $cases): string
    {
        if (1 === \count($switches)) {
            $switch = $switches[0];
            $icuType = $this->getIcuType($switch['type']);

            $icuCases = [];
            foreach ($cases as $caseValue => $text) {
                $icuCases[] = $this->formatIcuCase($caseValue, $switch['type']).' {'.$text.'}';
            }

            return '{'.$switch['variable'].', '.$icuType.', '.implode(' ', $icuCases).'}';
        }

        $outerSwitch = $switches[0];
        $innerSwitches = \array_slice($switches, 1);
        $icuType = $this->getIcuType($outerSwitch['type']);

        $grouped = [];
        foreach ($cases as $caseKey => $text) {
            $caseParts = explode(' ', $caseKey, 2);
            $grouped[$caseParts[0]][$caseParts[1] ?? 'other'] = $text;
        }

        $icuCases = [];
        foreach ($grouped as $caseValue => $innerCases) {
            $icuCases[] = $this->formatIcuCase($caseValue, $outerSwitch['type']).' {'.$this->buildIcuMessage($innerSwitches, $innerCases).'}';
        }

        return '{'.$outerSwitch['variable'].', '.$icuType.', '.implode(' ', $icuCases).'}';
    }

    private function getIcuType(string $pgsType): string
    {
        return match ($pgsType) {
            'plural' => 'plural',
            'ordinal' => 'selectordinal',
            default => 'select',
        };
    }

    private function formatIcuCase(int|string $caseValue, string $switchType): string
    {
        return (\in_array($switchType, ['plural', 'ordinal'], true) && is_numeric($caseValue) ? '=' : '').$caseValue;
    }

    /**
     * Gets the text of an element, including the text inside its inline elements (e.g. <g>, <mrk> or <pc>).
     */
    private function getText(\SimpleXMLElement $element): string
    {
        return dom_import_simplexml($element)->textContent;
    }

    /**
     * Convert a UTF8 string to the specified encoding.
     */
    private function utf8ToCharset(string $content, ?string $encoding = null): string
    {
        if ('UTF-8' !== $encoding && $encoding) {
            return mb_convert_encoding($content, $encoding, 'UTF-8');
        }

        return $content;
    }

    private function parseNotesMetadata(?\SimpleXMLElement $noteElement = null, ?string $encoding = null): array
    {
        $notes = [];

        if (null === $noteElement) {
            return $notes;
        }

        /** @var \SimpleXMLElement $xmlNote */
        foreach ($noteElement as $xmlNote) {
            $noteAttributes = $xmlNote->attributes();
            $note = ['content' => $this->utf8ToCharset((string) $xmlNote, $encoding)];
            if (isset($noteAttributes['priority'])) {
                $note['priority'] = (int) $noteAttributes['priority'];
            }

            if (isset($noteAttributes['from'])) {
                $note['from'] = (string) $noteAttributes['from'];
            }

            $notes[] = $note;
        }

        return $notes;
    }

    private function isXmlString(string $resource): bool
    {
        return str_starts_with($resource, '<?xml');
    }
}
