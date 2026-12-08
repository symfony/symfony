<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Notifier\Bridge\Trello\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Notifier\Bridge\Trello\TrelloOptions;

/**
 * @author https://github.com/kevinonthebit
 */
final class TrelloOptionsTest extends TestCase
{
    public function testToArrayWithAllOptions()
    {
        $options = new TrelloOptions()
            ->name('A')
            ->desc('B')
            ->pos('C')
            ->due('D')
            ->start('E')
            ->dueComplete(false)
            ->idList('F')
            ->idMembers(['G'])
            ->idLabels(['H'])
            ->urlSource('I')
            ->idCardSource('L')
            ->keepFromSource('M')
            ->address('N')
            ->locationName('O')
            ->coordinates('P')
            ->cardRole('Q');

        $expectedOptions = [
            'name' => 'A',
            'desc' => 'B',
            'pos' => 'C',
            'due' => 'D',
            'start' => 'E',
            'dueComplete' => false,
            'idList' => 'F',
            'idMembers' => ['G'],
            'idLabels' => ['H'],
            'urlSource' => 'I',
            'idCardSource' => 'L',
            'keepFromSource' => 'M',
            'address' => 'N',
            'locationName' => 'O',
            'coordinates' => 'P',
            'cardRole' => 'Q',
        ];

        $this->assertSame('F', $options->getRecipientId());
        $this->assertSame($expectedOptions, $options->toArray());
    }

    public function testToArrayWithoutOptions()
    {
        $options = new TrelloOptions();

        $this->assertEmpty($options->toArray());
    }

    public function testPosAsInteger()
    {
        $options = new TrelloOptions()->pos(1);

        $this->assertSame(['pos' => 1], $options->toArray());
    }

    public function testPosAsFloat()
    {
        $options = new TrelloOptions()->pos(1.5);

        $this->assertSame(['pos' => 1.5], $options->toArray());
    }
}
