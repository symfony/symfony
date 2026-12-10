<?php

use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Question\Question;

$vendor = __DIR__;
while (!file_exists($vendor.'/vendor')) {
    $vendor = \dirname($vendor);
}
require $vendor.'/vendor/autoload.php';

$codepage = 65001;
$codepages = [];
$autoloaded = [];

function sapi_windows_cp_get(?string $kind = null): int
{
    return 'oem' === $kind ? 852 : $GLOBALS['codepage'];
}

function sapi_windows_cp_set(int $codepage): bool
{
    $GLOBALS['codepage'] = $GLOBALS['codepages'][] = $codepage;

    return true;
}

function sapi_windows_cp_conv(int|string $inCodepage, int|string $outCodepage, string $subject): string
{
    return iconv('CP852', 'UTF-8', $subject);
}

spl_autoload_register(static function (string $class) {
    if (852 === $GLOBALS['codepage']) {
        $GLOBALS['autoloaded'][] = $class;
    }
}, true, true);

if ('tty' === ($argv[2] ?? null)) {
    (new ReflectionProperty(QuestionHelper::class, 'stdinIsInteractive'))->setValue(null, true);
}

$input = new ArrayInput([]);
$input->setStream(\STDIN);
$question = new Question('Name? ');
$question->setMultiline('multi' === ($argv[1] ?? 'single'));

try {
    $result = ['answer' => (new QuestionHelper())->ask($input, new StreamOutput(fopen('php://memory', 'r+')), $question)];
} catch (MissingInputException $e) {
    $result = ['exception' => $e->getMessage()];
}

echo json_encode($result + ['codepages' => $codepages, 'autoloaded' => $autoloaded]);
