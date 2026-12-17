<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\WebProfilerBundle\Twig;

use Symfony\Component\Mime\Exception\InvalidArgumentException;
use Symfony\Component\Mime\Exception\LogicException;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\Part\AbstractPart;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\VarDumper\Cloner\Data;
use Symfony\Component\VarDumper\Dumper\HtmlDumper;
use Twig\Environment;
use Twig\Extension\ProfilerExtension;
use Twig\Profiler\Profile;
use Twig\Runtime\EscaperRuntime;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * Twig extension for the profiler.
 *
 * @author Fabien Potencier <fabien@symfony.com>
 *
 * @internal
 */
class WebProfilerExtension extends ProfilerExtension
{
    private readonly HtmlDumper $dumper;

    /**
     * @var resource
     */
    private $output;

    private int $stackLevel = 0;

    public function __construct(?HtmlDumper $dumper = null)
    {
        $this->dumper = $dumper ?? new HtmlDumper();
        $this->dumper->setOutput($this->output = fopen('php://memory', 'r+'));
    }

    public function enter(Profile $profile): void
    {
        ++$this->stackLevel;
    }

    public function leave(Profile $profile): void
    {
        if (0 === --$this->stackLevel) {
            $this->dumper->setOutput($this->output = fopen('php://memory', 'r+'));
        }
    }

    public function reset(): void
    {
        $this->stackLevel = 0;
        $this->dumper->setOutput($this->output = fopen('php://memory', 'r+'));
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('profiler_dump', $this->dumpData(...), ['is_safe' => ['html'], 'needs_environment' => true]),
            new TwigFunction('profiler_dump_log', $this->dumpLog(...), ['is_safe' => ['html'], 'needs_environment' => true]),
            new TwigFunction('profiler_mailer_body', $this->mailerBody(...)),
            new TwigFunction('profiler_mailer_body_part', $this->mailerBodyPart(...)),
            new TwigFunction('profiler_mailer_as_string', $this->mailerAsString(...)),
        ];
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('profiler_format_bytes', $this->formatBytes(...)),
        ];
    }

    /**
     * Returns null when the part refers to a file that cannot be read anymore.
     */
    public function mailerBody(DataPart $part): ?string
    {
        try {
            return $part->getBody();
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Returns null when the message has no body.
     */
    public function mailerBodyPart(Message $message): ?AbstractPart
    {
        try {
            return $message->getBody();
        } catch (LogicException) {
            return null;
        }
    }

    /**
     * Returns null when the message cannot be generated, for instance without a body or a sender, or when a file it refers to cannot be read anymore.
     */
    public function mailerAsString(RawMessage|AbstractPart $message): ?string
    {
        try {
            return $message->toString();
        } catch (InvalidArgumentException|LogicException) {
            return null;
        }
    }

    /**
     * Formats a number of bytes using decimal units, the convention for transferred and stored sizes.
     */
    public function formatBytes(int|float $bytes): string
    {
        if ($bytes < 1000) {
            return $bytes.' bytes';
        }

        $units = ['kB', 'MB', 'GB', 'TB', 'PB'];
        $exponent = max(1, min((int) log($bytes, 1000), \count($units)));

        return number_format($bytes / 1000 ** $exponent, 2).' '.$units[$exponent - 1];
    }

    public function dumpData(Environment $env, Data $data, int $maxDepth = 0): string
    {
        $this->dumper->setCharset($env->getCharset());
        $this->dumper->dump($data, null, [
            'maxDepth' => $maxDepth,
        ]);

        $dump = stream_get_contents($this->output, -1, 0);
        rewind($this->output);
        ftruncate($this->output, 0);

        return str_replace("\n</pre", '</pre', rtrim($dump));
    }

    public function dumpLog(Environment $env, string $message, ?Data $context = null): string
    {
        $message = self::escape($env, $message);
        $message = preg_replace('/&quot;(.*?)&quot;/', '&quot;<b>$1</b>&quot;', $message);

        $replacements = [];
        foreach ($context ?? [] as $k => $v) {
            $k = '{'.self::escape($env, $k).'}';
            if (str_contains($message, $k)) {
                $replacements[$k] = $v;
            }
        }

        if (!$replacements) {
            return '<span class="dump-inline">'.$message.'</span>';
        }

        foreach ($replacements as $k => $v) {
            $replacements['&quot;<b>'.$k.'</b>&quot;'] = $replacements['&quot;'.$k.'&quot;'] = $replacements[$k] = $this->dumpData($env, $v);
        }

        return '<span class="dump-inline">'.strtr($message, $replacements).'</span>';
    }

    public function getName(): string
    {
        return 'profiler';
    }

    private static function escape(Environment $env, string $s): string
    {
        return $env->getRuntime(EscaperRuntime::class)->escape($s);
    }
}
