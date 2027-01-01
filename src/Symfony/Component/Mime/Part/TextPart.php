<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Part;

use Symfony\Component\Mime\Encoder\Base64ContentEncoder;
use Symfony\Component\Mime\Encoder\ContentEncoderInterface;
use Symfony\Component\Mime\Encoder\EightBitContentEncoder;
use Symfony\Component\Mime\Encoder\QpContentEncoder;
use Symfony\Component\Mime\Exception\InvalidArgumentException;
use Symfony\Component\Mime\Exception\RuntimeException;
use Symfony\Component\Mime\Header\Headers;

/**
 * @author Fabien Potencier <fabien@symfony.com>
 */
class TextPart extends AbstractPart
{
    private const DEFAULT_ENCODERS = ['quoted-printable', 'base64', '8bit', 'binary'];
    // "binary" is missing on purpose: it became a default encoder late, so projects
    // that registered their own must keep being able to do so
    private const NON_OVERRIDABLE_ENCODERS = ['quoted-printable', 'base64', '8bit'];

    private static array $encoders = [];

    /** @var resource|string|File */
    private $body;
    private ?string $charset;
    private string $subtype;
    private ?string $disposition = null;
    private ?string $name = null;
    private ?string $encoding;
    private ?bool $seekable = null;
    private bool $readFailed;

    /**
     * @param resource|string|File $body Use a File instance to defer loading the file until rendering
     */
    public function __construct($body, ?string $charset = 'utf-8', string $subtype = 'plain', ?string $encoding = null)
    {
        parent::__construct();

        if (!\is_string($body) && !\is_resource($body) && !$body instanceof File) {
            throw new \TypeError(\sprintf('The body of "%s" must be a string, a resource, or an instance of "%s" (got "%s").', self::class, File::class, get_debug_type($body)));
        }

        if ($body instanceof File) {
            $path = $body->getPath();
            if ((is_file($path) && !is_readable($path)) || is_dir($path)) {
                throw new InvalidArgumentException(\sprintf('Path "%s" is not readable.', $path));
            }
        }

        $this->body = $body;
        $this->charset = $charset;
        $this->subtype = $subtype;
        $this->seekable = \is_resource($body) ? stream_get_meta_data($body)['seekable'] && 0 === fseek($body, 0, \SEEK_CUR) : null;

        if (null !== $encoding && !\in_array($encoding, self::DEFAULT_ENCODERS, true) && !\array_key_exists($encoding, self::$encoders)) {
            throw new InvalidArgumentException(\sprintf('The encoding must be one of "%s" ("%s" given).', implode('", "', array_unique(array_merge(self::DEFAULT_ENCODERS, array_keys(self::$encoders)))), $encoding));
        }

        // null means that the encoding is chosen from the disposition and the charset when rendering
        $this->encoding = $encoding;
    }

    public function getMediaType(): string
    {
        return 'text';
    }

    public function getMediaSubtype(): string
    {
        return $this->subtype;
    }

    /**
     * @param string $disposition one of attachment, inline, or form-data
     *
     * @return $this
     */
    public function setDisposition(string $disposition): static
    {
        $this->disposition = $disposition;

        return $this;
    }

    /**
     * @return ?string null or one of attachment, inline, or form-data
     */
    public function getDisposition(): ?string
    {
        return $this->disposition;
    }

    /**
     * Sets the name of the file (used by FormDataPart).
     *
     * @return $this
     */
    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /**
     * Gets the name of the file.
     */
    public function getName(): ?string
    {
        return $this->name;
    }

    public function getBody(): string
    {
        if ($this->body instanceof File) {
            if (false === $ret = @file_get_contents($this->body->getPath())) {
                throw new InvalidArgumentException(error_get_last()['message']);
            }

            return $ret;
        }

        if (null === $this->seekable) {
            return $this->body;
        }

        $this->rewindBody();

        $body = '';
        while ('' !== $chunk = fread($this->body, 16372)) {
            if (false === $chunk) {
                throw new RuntimeException('Unable to read the content stream.');
            }
            $body .= $chunk;
        }
        if (!feof($this->body)) {
            throw new RuntimeException('Unable to read the content stream.');
        }

        return $body;
    }

    public function bodyToString(): string
    {
        return $this->getEncoder()->encodeString($this->getBody(), $this->charset);
    }

    public function bodyToIterable(): iterable
    {
        if ($this->body instanceof File) {
            $path = $this->body->getPath();
            if (false === $handle = @fopen($path, 'r', false)) {
                throw new InvalidArgumentException(\sprintf('Unable to open path "%s".', $path));
            }

            yield from $this->getEncoder()->encodeByteStream($handle);
        } elseif (null !== $this->seekable) {
            $this->rewindBody();
            yield from $this->getEncoder()->encodeByteStream($this->body);
        } elseif (($encoder = $this->getEncoder()) instanceof Base64ContentEncoder) {
            // encode whole lines of 57 bytes by chunks, as the next steps copy them several times
            for ($i = 0; $i < \strlen($this->body); $i += 16416) {
                yield ($i ? "\r\n" : '').$encoder->encodeString(substr($this->body, $i, 16416));
            }
        } else {
            yield $encoder->encodeString($this->body);
        }
    }

    public function getPreparedHeaders(): Headers
    {
        $headers = parent::getPreparedHeaders();

        $headers->setHeaderBody('Parameterized', 'Content-Type', $this->getMediaType().'/'.$this->getMediaSubtype());
        if ($this->charset) {
            $headers->setHeaderParameter('Content-Type', 'charset', $this->charset);
        }
        if (isset($this->name[0]) && 'form-data' !== $this->disposition) {
            $headers->setHeaderParameter('Content-Type', 'name', $this->name);
        }
        $headers->setHeaderBody('Text', 'Content-Transfer-Encoding', $this->encoding ?? $this->chooseEncoding());

        if (!$headers->has('Content-Disposition') && null !== $this->disposition) {
            $headers->setHeaderBody('Parameterized', 'Content-Disposition', $this->disposition);
            if (isset($this->name[0])) {
                $headers->setHeaderParameter('Content-Disposition', 'name', $this->name);
            }
        }

        return $headers;
    }

    public function asDebugString(): string
    {
        $str = parent::asDebugString();
        if (null !== $this->charset) {
            $str .= ' charset: '.$this->charset;
        }
        if (null !== $this->disposition) {
            $str .= ' disposition: '.$this->disposition;
        }

        return $str;
    }

    private function getEncoder(): ContentEncoderInterface
    {
        $encoding = $this->encoding ?? $this->chooseEncoding();

        return self::$encoders[$encoding] ??= match ($encoding) {
            '8bit', 'binary' => new EightBitContentEncoder(),
            'quoted-printable' => new QpContentEncoder(),
            'base64' => new Base64ContentEncoder(),
        };
    }

    public static function addEncoder(ContentEncoderInterface $encoder): void
    {
        if (\in_array($encoder->getName(), self::NON_OVERRIDABLE_ENCODERS, true)) {
            throw new InvalidArgumentException('You are not allowed to change the default encoders ("quoted-printable", "base64", and "8bit").');
        }

        self::$encoders[$encoder->getName()] = $encoder;
    }

    private function chooseEncoding(): string
    {
        if ('form-data' === $this->disposition) {
            return '8bit';
        }

        if (null === $this->charset) {
            return 'base64';
        }

        return 'quoted-printable';
    }

    private function rewindBody(): void
    {
        if (!$this->seekable && 'form-data' !== $this->disposition) {
            $copy = fopen('php://temp', 'r+');
            $readFailed = $this->readFailed ?? false;
            while (!$readFailed && !feof($this->body)) {
                $readFailed = false === ($data = fread($this->body, 16372)) || \strlen($data) !== fwrite($copy, $data);
            }
            if ($readFailed) {
                // the bytes read before the failure are lost, so the next attempts must fail too
                $this->readFailed = true;

                throw new RuntimeException('Unable to copy the message body stream.');
            }
            $this->body = $copy;
            $this->seekable = true;
        }

        if ($this->seekable && !rewind($this->body)) {
            throw new RuntimeException('Unable to rewind the content stream.');
        }
    }

    public function __serialize(): array
    {
        // convert resources to strings for serialization
        if (null !== $this->seekable) {
            $this->body = $this->getBody();
            $this->seekable = null;
        }

        return [
            '_headers' => $this->getHeaders(),
            'body' => $this->body,
            'charset' => $this->charset,
            'subtype' => $this->subtype,
            'disposition' => $this->disposition,
            'name' => $this->name,
            'encoding' => $this->encoding ?? $this->chooseEncoding(),
            'explicitEncoding' => null !== $this->encoding,
        ];
    }

    public function __unserialize(array $data): void
    {
        foreach (['charset' => true, 'subtype' => false, 'disposition' => true, 'name' => true, 'encoding' => false] as $prop => $nullable) {
            $value = $data[$prop] ?? $data["\0".self::class."\0".$prop] ?? $data["\0*\0".$prop] ?? null;

            if (!\is_string($value) && (!$nullable || null !== $value)) {
                throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
            }
        }

        if ($headers = $data['_headers'] ?? $data["\0*\0_headers"] ?? null) {
            parent::__unserialize(['headers' => $headers]);
        }

        $this->body = $data['body'] ?? $data["\0".self::class."\0body"];
        $this->charset = $data['charset'] ?? $data["\0".self::class."\0charset"] ?? null;
        $this->subtype = $data['subtype'] ?? $data["\0".self::class."\0subtype"];
        $this->disposition = $data['disposition'] ?? $data["\0".self::class."\0disposition"] ?? null;
        $this->name = $data['name'] ?? $data["\0".self::class."\0name"] ?? null;
        $this->encoding = $data['encoding'] ?? $data["\0".self::class."\0encoding"];

        // the resolved encoding is serialized for older versions, and payloads created
        // before Symfony 8.2 have no "explicitEncoding" key: treat the default as implicit
        if (true !== ($data['explicitEncoding'] ?? false) && $this->encoding === $this->chooseEncoding()) {
            $this->encoding = null;
        }

        if (!\is_string($this->body) && !$this->body instanceof File) {
            throw new \BadMethodCallException('Cannot unserialize '.__CLASS__);
        }
    }
}
