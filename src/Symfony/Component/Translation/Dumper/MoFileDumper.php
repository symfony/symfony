<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Translation\Dumper;

use Symfony\Component\Translation\Loader\MoFileLoader;
use Symfony\Component\Translation\MessageCatalogue;

/**
 * MoFileDumper generates a gettext formatted string representation of a message catalogue.
 *
 * @author Stealth35
 */
class MoFileDumper extends FileDumper
{
    public function formatCatalogue(MessageCatalogue $messages, string $domain, array $options = []): string
    {
        $sources = $targets = $sourceOffsets = $targetOffsets = '';
        $messages = $messages->all($domain);
        // gettext looks messages up with a binary search
        ksort($messages, \SORT_STRING);
        $size = \count($messages);
        $sourcesSize = 0;
        foreach ($messages as $source => $target) {
            $sourcesSize += 1 + \strlen($source);
        }

        $header = [
            'magicNumber' => MoFileLoader::MO_LITTLE_ENDIAN_MAGIC,
            'formatRevision' => 0,
            'count' => $size,
            'offsetId' => MoFileLoader::MO_HEADER_SIZE,
            'offsetTranslated' => MoFileLoader::MO_HEADER_SIZE + (8 * $size),
            'sizeHashes' => 0,
            'offsetHashes' => MoFileLoader::MO_HEADER_SIZE + (16 * $size),
        ];

        $sourcesStart = $header['offsetHashes'];
        $targetsStart = $sourcesStart + $sourcesSize;

        foreach ($messages as $source => $target) {
            $sourceOffsets .= pack('V2', \strlen($source), $sourcesStart + \strlen($sources));
            $targetOffsets .= pack('V2', \strlen($target), $targetsStart + \strlen($targets));
            $sources .= $source."\0";
            $targets .= $target."\0";
        }

        return implode('', \array_map($this->writeLong(...), $header))
               .$sourceOffsets
               .$targetOffsets
               .$sources
               .$targets;
    }

    protected function getExtension(): string
    {
        return 'mo';
    }

    private function writeLong(mixed $str): string
    {
        return pack('V*', $str);
    }
}
