<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Question\Question;

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

$stream = fopen('php://memory', 'r+');
fwrite($stream, $argv[2]);
rewind($stream);

$input = new ArrayInput([]);
$input->setStream($stream);
$question = new Question('Name? ');

if ('hidden' === $argv[1]) {
    $question->setHidden(true);
} else {
    $question->setAutocompleterCallback(static fn (string $value) => 'a' === $value ? throw new RuntimeException('Failed.') : ['bar']);
}

$initialState = shell_exec('stty -g');

try {
    $result = ['answer' => (new QuestionHelper())->ask($input, new StreamOutput(fopen('php://memory', 'r+')), $question)];
} catch (RuntimeException $e) {
    $result = ['exception' => $e->getMessage()];
}

echo json_encode($result + ['restored' => $initialState === shell_exec('stty -g')]);
