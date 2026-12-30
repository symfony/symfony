<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Tui\Ansi;

/**
 * Text wrapping with ANSI code preservation.
 *
 * @experimental
 *
 * @author Fabien Potencier <fabien@symfony.com>
 */
final class TextWrapper
{
    // Unicode line breaking allows a break between any two characters of these scripts
    private const CJK_PATTERN = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Bopomofo}]/u';
    // The same, and the full-width punctuation written with them
    private const CJK_BREAK_PATTERN = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Bopomofo}\x{3001}-\x{301F}\x{3030}\x{30FB}！（），．：；？［］｛｝｟-･]/u';
    // What can't start a line next to them: closing punctuation, percent signs, iteration and prolonged sound marks, small kana, and characters that glue
    private const NO_BREAK_BEFORE_PATTERN = '/^[\p{Pe}\p{Pf},.!?:;%％‥…、。，．：；！？・｡､･〜～゠々〻ゝゞヽヾーｰぁぃぅぇぉっゃゅょゎゕゖァィゥェォッャュョヮヵヶㇰ-ㇿｧ-ｯ\x{A0}\x{202F}\x{2060}\x{FEFF}]/u';
    // What can't end one: opening punctuation, currency signs, and characters that glue
    private const NO_BREAK_AFTER_PATTERN = '/^[\p{Ps}\p{Pi}\p{Sc}\x{A0}\x{202F}\x{2060}\x{FEFF}]/u';
    // SGR codes that only turn attributes off, like \e[0m, \e[24m or \e[39;49m
    private const SGR_OFF_PATTERN = '/^(?:\e\[(?:0|2[2-57-9]|[345]9|4:0)?(?:;(?:0|2[2-57-9]|[345]9|4:0)?)*m)+/';
    // Soft hyphens outside string sequences, like the target of a hyperlink
    private const SOFT_HYPHEN_PATTERN = '/\e[P\]_\^X][^\x07\e]*+(*SKIP)(*FAIL)|\xC2\xAD/';
    // The same, and the positions after a zero-width space. After such a space, preg_split() goes on one character later, so past the ESC of a sequence that follows
    private const BREAK_PATTERN = '/(?<=\xE2\x80\x8B)|(?:\e|(?<=\e))[P\]_\^X][^\x07\e]*+(*SKIP)(*FAIL)|\xC2\xAD/';

    /**
     * Wrap a single line into chunks with position tracking.
     *
     * Unlike wrapTextWithAnsi(), each chunk carries its start/end position
     * in the original line, allowing callers to map cursor positions
     * accurately through word-wrap boundaries.
     *
     * The chunk text may include trailing whitespace; callers that need
     * trimmed display text can rtrim() themselves.
     *
     * @param string $line  A single line of text (no newlines)
     * @param int    $width Maximum visible width per chunk
     *
     * @return list<array{text: string, start_index: int, end_index: int}>
     */
    public static function wrapLineIntoChunks(string $line, int $width): array
    {
        if ('' === $line) {
            return [['text' => '', 'start_index' => 0, 'end_index' => 0]];
        }

        if ($width <= 0) {
            return [['text' => $line, 'start_index' => 0, 'end_index' => \strlen($line)]];
        }

        $isAscii = !preg_match('/[^\x20-\x7E]/', $line);
        $lineWidth = $isAscii ? \strlen($line) : AnsiUtils::visibleWidth($line);
        if ($lineWidth <= $width) {
            return [['text' => $line, 'start_index' => 0, 'end_index' => \strlen($line)]];
        }

        $chunks = [];
        if (false === $graphemes = ($isAscii ? $line : grapheme_str_split($line))) {
            return [['text' => $line, 'start_index' => 0, 'end_index' => \strlen($line)]];
        }

        $currentWidth = 0;
        $chunkStart = 0;

        // Wrap opportunity: the byte position after the last whitespace
        // before a non-whitespace grapheme (where a line break is allowed).
        $wrapOppIndex = -1;
        $wrapOppWidth = 0;

        $byteOffset = 0;
        $count = $isAscii ? \strlen($line) : \count($graphemes);
        $hasCjk = !$isAscii && preg_match(self::CJK_PATTERN, $line);

        for ($i = 0; $i < $count; ++$i) {
            $grapheme = $graphemes[$i];
            $graphemeBytes = \strlen($grapheme);
            $gWidth = $isAscii ? 1 : AnsiUtils::visibleWidth($grapheme);
            $isWs = ' ' === $grapheme || "\t" === $grapheme;

            // Overflow: current grapheme would exceed the width limit.
            if ($currentWidth + $gWidth > $width) {
                if ($wrapOppIndex >= 0) {
                    // Backtrack to last wrap opportunity (word boundary).
                    $chunks[] = [
                        'text' => substr($line, $chunkStart, $wrapOppIndex - $chunkStart),
                        'start_index' => $chunkStart,
                        'end_index' => $wrapOppIndex,
                    ];
                    $chunkStart = $wrapOppIndex;
                    $currentWidth -= $wrapOppWidth;
                }

                if ($currentWidth + $gWidth > $width && $chunkStart < $byteOffset) {
                    // No word boundary available, or the word still does not fit on its own line: force-break at current position.
                    $chunks[] = [
                        'text' => substr($line, $chunkStart, $byteOffset - $chunkStart),
                        'start_index' => $chunkStart,
                        'end_index' => $byteOffset,
                    ];
                    $chunkStart = $byteOffset;
                    $currentWidth = 0;
                }
                $wrapOppIndex = -1;
            }

            // Advance past this grapheme.
            $currentWidth += $gWidth;
            $byteOffset += $graphemeBytes;

            // Record wrap opportunity: whitespace followed by non-whitespace.
            // Multiple consecutive spaces group together; the break point is
            // after the last space, at the start of the next word.
            if ($isWs && $i + 1 < $count && ' ' !== $graphemes[$i + 1] && "\t" !== $graphemes[$i + 1]) {
                $wrapOppIndex = $byteOffset; // byte position of the next grapheme
                $wrapOppWidth = $currentWidth;
            } elseif ($hasCjk && !$isWs && $i + 1 < $count && ' ' !== $graphemes[$i + 1] && "\t" !== $graphemes[$i + 1]
                && self::canBreakBetween($grapheme, $graphemes[$i + 1])) {
                $wrapOppIndex = $byteOffset;
                $wrapOppWidth = $currentWidth;
            }
        }

        // Push the final chunk.
        $chunks[] = [
            'text' => substr($line, $chunkStart),
            'start_index' => $chunkStart,
            'end_index' => \strlen($line),
        ];

        return $chunks;
    }

    /**
     * Wrap text with ANSI codes preserved.
     *
     * Only does word wrapping - no padding, no background colors.
     * Returns lines where each line is <= width visible chars.
     * Active ANSI codes are preserved across line breaks.
     *
     * @param string $text  Text to wrap (may contain ANSI codes and newlines)
     * @param int    $width Maximum visible width per line
     *
     * @return string[] Array of wrapped lines (not padded to width)
     */
    public static function wrapTextWithAnsi(string $text, int $width): array
    {
        if ('' === $text) {
            return [''];
        }

        // Guard against invalid width - return text as-is split by newlines
        if ($width <= 0) {
            return self::splitLines($text);
        }

        // Fast path: single line (no newlines), skip explode/tracker overhead
        if (!str_contains($text, "\n") && !str_contains($text, "\r")) {
            return self::wrapSingleLine($text, $width);
        }

        // Handle newlines by processing each line separately
        // Track ANSI state across lines so styles carry over after literal newlines
        $inputLines = self::splitLines($text);
        $result = [];
        $tracker = new AnsiCodeTracker();

        foreach ($inputLines as $inputLine) {
            // The previous line gets the line end reset, like a wrapped line
            if ($result && '' !== $lineEndReset = $tracker->getLineEndReset()) {
                $result[array_key_last($result)] .= $lineEndReset;
            }

            // Prepend active ANSI codes from previous lines (except for first line)
            $prefix = $result ? $tracker->getActiveCodes() : '';
            $wrapped = self::wrapSingleLine($prefix.$inputLine, $width);
            array_push($result, ...$wrapped);

            // Update tracker with codes from this line for next iteration
            // (skip the scan entirely when no escape sequences are present).
            if (str_contains($inputLine, "\x1b")) {
                $tracker->processText($inputLine);
            }
        }

        return $result ?: [''];
    }

    /**
     * Wrap a single line of text.
     *
     * @return string[]
     */
    private static function wrapSingleLine(string $line, int $width): array
    {
        if ('' === $line) {
            return [''];
        }

        // A soft hyphen is only drawn where the line breaks. It is removed elsewhere, as terminals do not agree on its width
        $hasSoftHyphen = str_contains($line, "\u{AD}");
        $unbrokenLine = $hasSoftHyphen ? preg_replace(self::SOFT_HYPHEN_PATTERN, '', $line) ?? $line : $line;
        if (AnsiUtils::visibleWidth($unbrokenLine) <= $width) {
            return [$unbrokenLine];
        }

        $wrapped = [];
        $tracker = new AnsiCodeTracker();
        $tokens = self::splitIntoTokensWithAnsi($line);
        if ($hasSoftHyphen || str_contains($line, "\u{200B}")) {
            $tokens = self::splitAtBreakOpportunities($tokens);
        }

        $currentLine = '';
        $currentVisibleLength = 0;
        $afterSoftHyphen = false;

        foreach ($tokens as $token) {
            $tokenText = $token['text'];
            $tokenVisibleLength = $token['width'];
            $isWhitespace = $token['is_whitespace'];
            // What to add to the current line if it breaks before this token
            $hyphen = $afterSoftHyphen && $currentVisibleLength < $width ? '-' : '';
            $afterSoftHyphen = $token['before_soft_hyphen'] ?? false;

            // Token itself is too long - break it character by character
            if ($tokenVisibleLength > $width && !$isWhitespace) {
                $lineStart = '';
                if ($currentVisibleLength > 0) {
                    // Trim before adding the reset, which would keep the trailing spaces from being trimmed
                    $wrapped[] = self::trimLineEnd($currentLine).$hyphen.$tracker->getLineEndReset();
                    $currentLine = '';
                    $currentVisibleLength = 0;
                } elseif ($currentLine !== $tracker->getActiveCodes()) {
                    // Only zero-width spaces and codes so far: the word starts on this line
                    $lineStart = $currentLine;
                }

                // Break long token
                $broken = self::breakLongWord($tokenText, $width, $tracker);
                $brokenLines = $broken['lines'];
                $brokenLines[0] = $lineStart.($brokenLines[0] ?? '');
                $lastIndex = \count($brokenLines) - 1;
                for ($i = 0; $i < $lastIndex; ++$i) {
                    $wrapped[] = rtrim($brokenLines[$i]);
                }
                $currentLine = $brokenLines[$lastIndex] ?? '';
                $currentVisibleLength = $broken['last_width'];
                continue;
            }

            // Check if adding this token, and the hyphen it may need, would exceed width
            $totalNeeded = $currentVisibleLength + $tokenVisibleLength + ($afterSoftHyphen ? 1 : 0);

            if ($totalNeeded > $width && $currentVisibleLength > 0) {
                // The codes of this whitespace can end the style of the previous word, so they end this line
                $ending = '';
                if ($isWhitespace && $token['has_ansi']) {
                    $tracker->processText($tokenText);
                    $token['has_ansi'] = false;
                    $ending = str_replace([' ', "\t"], '', $tokenText);
                }

                // Trim trailing whitespace, then add the line end reset
                $lineToWrap = self::trimLineEnd($currentLine).$hyphen.$ending;
                if ('' !== $lineEndReset = $tracker->getLineEndReset()) {
                    $lineToWrap .= $lineEndReset;
                }
                $wrapped[] = $lineToWrap;

                if ($isWhitespace) {
                    // Don't start new line with whitespace: the active codes are added with the next token, if any
                    $currentLine = '';
                    $currentVisibleLength = 0;
                } else {
                    $currentLine = $tracker->getActiveCodes().$tokenText;
                    $currentVisibleLength = $tokenVisibleLength;
                }
            } else {
                // Add to current line
                $currentLine .= '' === $currentLine ? $tracker->getActiveCodes().$tokenText : $tokenText;
                $currentVisibleLength += $tokenVisibleLength;
            }

            if ($token['has_ansi']) {
                $tracker->processText($tokenText);
            }
        }

        if ('' !== $currentLine) {
            $wrapped[] = rtrim($currentLine);
        }

        // Trailing whitespace kept before an ANSI reset (e.g. from a highlighted
        // blank line) can push a line past the requested width; clamp each line.
        return $wrapped ? array_map(static fn (string $line): string => AnsiUtils::truncateToWidth($line, $width, ''), $wrapped) : [''];
    }

    /**
     * Remove the whitespace and the zero-width spaces a line would end with at a break.
     */
    private static function trimLineEnd(string $line): string
    {
        return str_contains($line, "\u{200B}") ? preg_replace('/(?<![ \t])(?<!\xE2\x80\x8B)(?:[ \t]|\xE2\x80\x8B)++$/D', '', $line) ?? $line : rtrim($line);
    }

    /**
     * Split the words after each zero-width space and at each soft hyphen, removing the latter.
     *
     * @param array<int, array{text: string, width: int, is_whitespace: bool, has_ansi: bool}> $tokens
     *
     * @return list<array{text: string, width: int, is_whitespace: bool, has_ansi: bool, before_soft_hyphen?: bool}>
     */
    private static function splitAtBreakOpportunities(array $tokens): array
    {
        $splitTokens = [];
        foreach ($tokens as $token) {
            if ($token['is_whitespace'] || !preg_match(self::BREAK_PATTERN, $token['text'])) {
                $splitTokens[] = $token;
                continue;
            }

            $previous = null;
            foreach (preg_split(self::BREAK_PATTERN, $token['text'], -1, \PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
                $width = AnsiUtils::visibleWidth($piece);
                // A hyphen only shows between two parts of a word
                if (null !== $previous && $width > 0 && $splitTokens[$previous]['width'] > 0 && !str_ends_with($splitTokens[$previous]['text'], "\u{200B}")) {
                    $splitTokens[$previous]['before_soft_hyphen'] = true;
                }
                $previous = \count($splitTokens);
                $splitTokens[] = ['text' => $piece, 'width' => $width, 'is_whitespace' => false, 'has_ansi' => str_contains($piece, "\x1b")];
            }
        }

        return $splitTokens;
    }

    /**
     * Split text into tokens (words and whitespace runs) while keeping ANSI codes attached.
     *
     * @return array<int, array{text: string, width: int, is_whitespace: bool, has_ansi: bool}>
     */
    private static function splitIntoTokensWithAnsi(string $text): array
    {
        $tokens = [];
        $current = '';
        $pendingAnsi = '';
        $inWhitespace = false;
        $currentWidth = 0;
        $needsUnicodeWidth = false;
        $currentHasAnsi = false;
        $i = 0;
        $len = \strlen($text);

        while ($i < $len) {
            $char = $text[$i];

            // Only check for ANSI codes when we see an ESC byte
            if ("\x1b" === $char) {
                // Inline CSI fast path with strspn
                if ($i + 1 < $len && '[' === $text[$i + 1]) {
                    $j = $i + 2 + strspn($text, '0123456789:;<=>?', $i + 2);
                    if ($j < $len && \ord($text[$j]) >= 0x40 && \ord($text[$j]) <= 0x7E) {
                        $pendingAnsi .= substr($text, $i, $j + 1 - $i);
                        $i = $j + 1;
                        continue;
                    }
                }
                $ansi = AnsiUtils::extractAnsiCode($text, $i);
                if (null !== $ansi) {
                    $pendingAnsi .= $ansi['code'];
                    $i += $ansi['length'];
                    continue;
                }
            }

            $charIsSpace = ' ' === $char || "\t" === $char;

            if ($charIsSpace !== $inWhitespace && '' !== $current) {
                // Switching between whitespace and non-whitespace, push current token
                /* @var int $currentWidth */
                $tokens[] = [
                    'text' => $current,
                    'width' => $needsUnicodeWidth ? AnsiUtils::visibleWidth($current) : $currentWidth,
                    'is_whitespace' => $inWhitespace,
                    'has_ansi' => $currentHasAnsi,
                ];
                $current = '';
                $currentWidth = 0;
                $needsUnicodeWidth = false;
                $currentHasAnsi = false;
            }

            // Attach any pending ANSI codes to this visible character
            if ('' !== $pendingAnsi) {
                $current .= $pendingAnsi;
                $pendingAnsi = '';
                $currentHasAnsi = true;
            }

            $inWhitespace = $charIsSpace;

            // Bulk-consume consecutive printable ASCII non-space chars or consecutive spaces
            if (!$needsUnicodeWidth && $char >= '!' && $char <= '~') {
                // Non-whitespace printable ASCII: scan ahead for a run
                $runStart = $i;
                $i += strspn($text, '!"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~', $i);
                $run = substr($text, $runStart, $i - $runStart);
                $current .= $run;
                $currentWidth += $i - $runStart;
                continue;
            }

            $current .= $char;

            if ("\t" === $char) {
                $currentWidth += 3;
            } elseif ($char >= ' ' && $char <= '~') {
                ++$currentWidth;
            } else {
                $needsUnicodeWidth = true;
            }

            ++$i;
        }

        // Handle any remaining pending ANSI codes (attach to last token)
        if ('' !== $pendingAnsi) {
            $current .= $pendingAnsi;
            $currentHasAnsi = true;
        }

        if ('' !== $current) {
            /* @var int $currentWidth */
            $tokens[] = [
                'text' => $current,
                'width' => $needsUnicodeWidth ? AnsiUtils::visibleWidth($current) : $currentWidth,
                'is_whitespace' => $inWhitespace,
                'has_ansi' => $currentHasAnsi,
            ];
        }

        if (!preg_match(self::CJK_PATTERN, $text)) {
            return $tokens;
        }

        $splitTokens = [];
        foreach ($tokens as $token) {
            array_push($splitTokens, ...($token['is_whitespace'] || !preg_match(self::CJK_PATTERN, $token['text']) ? [$token] : self::splitCjkToken($token['text'])));
        }

        return $splitTokens;
    }

    /**
     * Whether a line can break between two graphemes without a space, as it can around most CJK ones.
     */
    private static function canBreakBetween(string $before, string $after): bool
    {
        return (preg_match(self::CJK_BREAK_PATTERN, $before) || preg_match(self::CJK_BREAK_PATTERN, $after))
            && !preg_match(self::NO_BREAK_BEFORE_PATTERN, $after)
            && !preg_match(self::NO_BREAK_AFTER_PATTERN, $before);
    }

    /**
     * Split a word that has CJK graphemes where a line can break.
     *
     * @return list<array{text: string, width: int, is_whitespace: bool, has_ansi: bool}>
     */
    private static function splitCjkToken(string $word): array
    {
        $pieces = [];
        $current = '';
        $previous = null;
        $pendingAnsi = '';
        $length = \strlen($word);

        for ($i = 0; $i < $length;) {
            if ("\x1b" === $word[$i] && null !== $ansi = AnsiUtils::extractAnsiCode($word, $i)) {
                $pendingAnsi .= $ansi['code'];
                $i += $ansi['length'];
                continue;
            }

            $end = strpos($word, "\x1b", $i + 1);
            $end = false === $end ? $length : $end;
            $text = substr($word, $i, $end - $i);
            $i = $end;

            foreach (grapheme_str_split($text) ?: [$text] as $grapheme) {
                if (null !== $previous && self::canBreakBetween($previous, $grapheme)) {
                    $pieces[] = $current;
                    $current = '';
                }
                $current .= $pendingAnsi.$grapheme;
                $previous = $grapheme;
                $pendingAnsi = '';
            }
        }

        // Trailing ANSI codes stay attached to the last piece
        $pieces[] = $current.$pendingAnsi;

        // A style that ends between two pieces ends with the first one, as a line can break between them
        for ($k = 1, $count = \count($pieces); $k < $count; ++$k) {
            if (preg_match(self::SGR_OFF_PATTERN, $pieces[$k], $m)) {
                $pieces[$k - 1] .= $m[0];
                $pieces[$k] = substr($pieces[$k], \strlen($m[0]));
            }
        }

        return array_map(static fn (string $piece): array => [
            'text' => $piece,
            'width' => AnsiUtils::visibleWidth($piece),
            'is_whitespace' => false,
            'has_ansi' => str_contains($piece, "\x1b"),
        ], $pieces);
    }

    /**
     * Break a long word into multiple lines.
     *
     * @return array{lines: string[], last_width: int}
     */
    private static function breakLongWord(string $word, int $width, AnsiCodeTracker $tracker): array
    {
        $lines = [];
        $currentLine = $tracker->getActiveCodes();
        if ('' === $currentLine && !preg_match('/[^\x20-\x7E]/', $word)) {
            $lines = str_split($word, $width);

            return ['lines' => $lines, 'last_width' => \strlen($lines[array_key_last($lines)])];
        }

        $currentWidth = 0;

        $i = 0;
        $wordLen = \strlen($word);
        $segments = [];

        // First, separate ANSI codes from visible content
        while ($i < $wordLen) {
            $byte = $word[$i];

            // Only check for ANSI when we see an ESC byte
            if ("\x1b" === $byte && null !== $ansi = AnsiUtils::extractAnsiCode($word, $i)) {
                $segments[] = ['type' => 'ansi', 'value' => $ansi['code']];
                $i += $ansi['length'];
                continue;
            }

            // Find the next ESC byte or end of string for the text portion
            if (false === $end = strpos($word, "\x1b", $i + 1)) {
                $end = $wordLen;
            }

            // Segment this non-ANSI portion into graphemes
            $textPortion = substr($word, $i, $end - $i);
            $graphemes = grapheme_str_split($textPortion);
            foreach ($graphemes ?: [] as $grapheme) {
                $segments[] = ['type' => 'grapheme', 'value' => $grapheme];
            }
            $i = $end;
        }

        // Process segments
        $pendingAnsi = '';
        foreach ($segments as $seg) {
            if ('ansi' === $seg['type']) {
                $pendingAnsi .= $seg['value'];
                continue;
            }

            if ('' === $grapheme = $seg['value']) {
                continue;
            }

            $graphemeWidth = AnsiUtils::graphemeWidth($grapheme);

            if ($currentWidth + $graphemeWidth > $width) {
                // Codes that only turn styles off end this line, the others start the next one
                if (preg_match(self::SGR_OFF_PATTERN, $pendingAnsi, $m)) {
                    $currentLine .= $m[0];
                    $tracker->processText($m[0]);
                    $pendingAnsi = substr($pendingAnsi, \strlen($m[0]));
                }
                // Turn off the styles that would bleed into the padding
                if ('' !== $lineEndReset = $tracker->getLineEndReset()) {
                    $currentLine .= $lineEndReset;
                }
                $lines[] = $currentLine;
                $currentLine = $tracker->getActiveCodes();
                $currentWidth = 0;
            }

            $currentLine .= $pendingAnsi.$grapheme;
            $currentWidth += $graphemeWidth;
            $tracker->processText($pendingAnsi);
            $pendingAnsi = '';
        }

        $currentLine .= $pendingAnsi;
        $tracker->processText($pendingAnsi);

        if ('' !== $currentLine) {
            $lines[] = $currentLine;
        }

        if (!$lines) {
            return ['lines' => [''], 'last_width' => 0];
        }

        return ['lines' => $lines, 'last_width' => $currentWidth];
    }

    /**
     * Split text into lines at CRLF, CR and LF line endings.
     *
     * A CR left in a line would move the cursor back to the start of the row and let the rest of the line overwrite it.
     *
     * @return string[]
     */
    private static function splitLines(string $text): array
    {
        return preg_split('/\r\n|\r|\n/', $text) ?: [$text];
    }
}
