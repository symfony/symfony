<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Dotenv\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Dotenv\Exception\FormatException;
use Symfony\Component\Dotenv\Exception\PathException;
use Symfony\Component\Dotenv\Exception\VariableCircularReferenceException;

class DotenvTest extends TestCase
{
    #[DataProvider('getEnvDataWithFormatErrors')]
    public function testParseWithFormatError($data, $error)
    {
        $dotenv = new Dotenv();

        try {
            $dotenv->parse($data);
            $this->fail('Should throw a FormatException');
        } catch (FormatException $e) {
            $this->assertStringMatchesFormat($error, $e->getMessage());
        }
    }

    public static function getEnvDataWithFormatErrors()
    {
        $tests = [
            ['FOO=BAR BAZ', "A value containing spaces must be surrounded by quotes in \".env\" at line 1.\n...FOO=BAR BAZ...\n             ^ line 1 offset 11"],
            ['FOO BAR=BAR', "Whitespace characters are not supported after the variable name in \".env\" at line 1.\n...FOO BAR=BAR...\n     ^ line 1 offset 3"],
            ['FOO', "Missing = in the environment variable declaration in \".env\" at line 1.\n...FOO...\n     ^ line 1 offset 3"],
            ['FOO="foo', "Missing quote to end the value in \".env\" at line 1.\n...FOO=\"foo...\n          ^ line 1 offset 8"],
            ['FOO=\'foo', "Missing quote to end the value in \".env\" at line 1.\n...FOO='foo...\n          ^ line 1 offset 8"],
            ["FOO=\"foo\nBAR=\"bar\"", "Missing quote to end the value in \".env\" at line 2.\n...FOO=\"foo\\nBAR=\"bar\"...\n                     ^ line 2 offset 18"],
            ["FOO=\"a\\\\\\\"b\nBAR=\"c\"", "Missing quote to end the value in \".env\" at line 2.\n...FOO=\"a\\\\\\\"b\\nBAR=\"c\"...\n                      ^ line 2 offset 19"],
            ['FOO=\'foo'."\n", "Missing quote to end the value in \".env\" at line 1.\n...FOO='foo\\n...\n            ^ line 1 offset 9"],
            ["FOO='foo\nbar'\nBAR=baz qux", "A value containing spaces must be surrounded by quotes in \".env\" at line 3.\n...foo\\nbar'\\nBAR=baz qux...\n                        ^ line 3 offset 25"],
            ["FOO=\"foo\nbar\"\nBAR=baz qux", "A value containing spaces must be surrounded by quotes in \".env\" at line 3.\n...foo\\nbar\"\\nBAR=baz qux...\n                        ^ line 3 offset 25"],
            ["FOO=\"foo\r\nbar\"\r\nBAR=baz qux", "A value containing spaces must be surrounded by quotes in \".env\" at line 3.\n...foo\\nbar\"\\nBAR=baz qux...\n                        ^ line 3 offset 25"],
            ["FOO='foo\n\nbar'baz qux", "A value containing spaces must be surrounded by quotes in \".env\" at line 3.\n...OO='foo\\n\\nbar'baz qux...\n                        ^ line 3 offset 21"],
            ['FOO="foo\nbar"'."\nBAR=baz qux", "A value containing spaces must be surrounded by quotes in \".env\" at line 2.\n...oo\\nbar\"\\nBAR=baz qux...\n                       ^ line 2 offset 26"],
            ['export FOO', "Unable to unset an environment variable in \".env\" at line 1.\n...export FOO...\n            ^ line 1 offset 10"],
            ['FOO=${FOO', "Unclosed braces on variable expansion in \".env\" at line 1.\n...FOO=\${FOO...\n           ^ line 1 offset 9"],
            ['FOO= BAR', "Whitespace are not supported before the value in \".env\" at line 1.\n...FOO= BAR...\n      ^ line 1 offset 4"],
            ['Стасян', "Invalid character in variable name in \".env\" at line 1.\n...Стасян...\n  ^ line 1 offset 0"],
            ['FOO!', "Missing = in the environment variable declaration in \".env\" at line 1.\n...FOO!...\n     ^ line 1 offset 3"],
            ['FOO=$(echo foo', "Missing closing parenthesis. in \".env\" at line 1.\n...FOO=$(echo foo...\n                ^ line 1 offset 14"],
            ['FOO=$(echo foo'."\n", "Missing closing parenthesis. in \".env\" at line 1.\n...FOO=$(echo foo\\n...\n                ^ line 1 offset 14"],
            ['FOO=$(', "Missing closing parenthesis. in \".env\" at line 1.\n...FOO=$(...\n        ^ line 1 offset 6"],
            ['FOO=$((', "Missing closing parenthesis. in \".env\" at line 1.\n...FOO=$((...\n         ^ line 1 offset 7"],
            ['FOO=$(echo $(', "Missing closing parenthesis. in \".env\" at line 1.\n...FOO=$(echo $(...\n               ^ line 1 offset 13"],
            ["FOO='foo'\$((1+(", "Missing closing parenthesis. in \".env\" at line 1.\n...FOO='foo'\$((1+(...\n                 ^ line 1 offset 15"],
            ["FOO=\nBAR=\${FOO:-\'a{a}a}", "Unsupported character \"'\" found in the default value of variable \"\$FOO\". in \".env\" at line 2.\n...\\nBAR=\${FOO:-\'a{a}a}...\n                       ^ line 2 offset 24"],
            ["FOO=\nBAR=\${FOO:-a\$a}", "Unsupported character \"\$\" found in the default value of variable \"\$FOO\". in \".env\" at line 2.\n...FOO=\\nBAR=\${FOO:-a\$a}...\n                       ^ line 2 offset 20"],
            ["FOO=\nBAR=\${FOO:-\${A}}", "Unsupported character \"\$\" found in the default value of variable \"\$FOO\". in \".env\" at line 2.\n...OO=\\nBAR=\${FOO:-\${A}}...\n                       ^ line 2 offset 21"],
            ['FOO=${FOO:-'.str_repeat('${', 30), "Unclosed braces on variable expansion in \".env\" at line 1.\n...\${\${\${\${\${\${\${\${\${\${...\n                      ^ line 1 offset 71"],
            ["FOO=\nBAR=\${FOO:-a\"a}", "Missing quote to end the value in \".env\" at line 2.\n...FOO=\\nBAR=\${FOO:-a\"a}...\n                       ^ line 2 offset 20"],
            ['_=FOO', "Invalid character in variable name in \".env\" at line 1.\n..._=FOO...\n  ^ line 1 offset 0"],
        ];

        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $tests[] = ['FOO=$((1dd2))', "Issue expanding a command (%s\n) in \".env\" at line 1.\n...FOO=$((1dd2))...\n               ^ line 1 offset 13"];
        }

        return $tests;
    }

    #[DataProvider('getEnvData')]
    public function testParse($data, $expected)
    {
        $dotenv = new Dotenv();
        $this->assertSame($expected, $dotenv->parse($data));
    }

    public static function getEnvData()
    {
        putenv('LOCAL=local');
        $_ENV['LOCAL'] = 'local';
        $_ENV['REMOTE'] = 'remote';
        $_SERVER['SERVERVAR'] = 'servervar';

        $tests = [
            // backslashes
            ['FOO=foo\\\\bar', ['FOO' => 'foo\\bar']],
            ["FOO='foo\\\\bar'", ['FOO' => 'foo\\\\bar']],
            ['FOO="foo\\\\bar"', ['FOO' => 'foo\\bar']],
            ['FOO="foo\\\\nbar"', ['FOO' => 'foo\\nbar']],
            ['FOO="foo\\\\rbar"', ['FOO' => 'foo\\rbar']],
            ['FOO="foo\\\\\\nbar"', ['FOO' => "foo\\\nbar"]],

            // escaped backslash in front of variable
            ["BAR=bar\nFOO=foo\\\\\$BAR", ['BAR' => 'bar', 'FOO' => 'foo\\bar']],
            ["BAR=bar\nFOO='foo\\\\\$BAR'", ['BAR' => 'bar', 'FOO' => 'foo\\\\$BAR']],
            ["BAR=bar\nFOO=\"foo\\\\\$BAR\"", ['BAR' => 'bar', 'FOO' => 'foo\\bar']],

            ['FOO=foo\\\\\\$BAR', ['FOO' => 'foo\\$BAR']],
            ['FOO=\'foo\\\\\\$BAR\'', ['FOO' => 'foo\\\\\\$BAR']],
            ['FOO="foo\\\\\\$BAR"', ['FOO' => 'foo\\$BAR']],

            // spaces
            ['FOO=bar', ['FOO' => 'bar']],
            [' FOO=bar ', ['FOO' => 'bar']],
            ['FOO=', ['FOO' => '']],
            ["FOO=\n\n\nBAR=bar", ['FOO' => '', 'BAR' => 'bar']],
            ['FOO=  ', ['FOO' => '']],
            ["FOO=\nBAR=bar", ['FOO' => '', 'BAR' => 'bar']],

            // newlines
            ["\n\nFOO=bar\r\n\n", ['FOO' => 'bar']],
            ["FOO=bar\r\nBAR=foo", ['FOO' => 'bar', 'BAR' => 'foo']],
            ["FOO=bar\rBAR=foo", ['FOO' => 'bar', 'BAR' => 'foo']],
            ["FOO=bar\nBAR=foo", ['FOO' => 'bar', 'BAR' => 'foo']],

            // quotes
            ["FOO=\"bar\"\n", ['FOO' => 'bar']],
            ["FOO=\"bar'foo\"\n", ['FOO' => 'bar\'foo']],
            ["FOO='bar'\n", ['FOO' => 'bar']],
            ["FOO='bar\"foo'\n", ['FOO' => 'bar"foo']],
            ["FOO=\"bar\\\"foo\"\n", ['FOO' => 'bar"foo']],
            ['FOO="foo\\\\\\"bar"', ['FOO' => 'foo\\"bar']],
            ['FOO="foo\\\\\\\\"', ['FOO' => 'foo\\\\']],
            ['FOO="bar\nfoo"', ['FOO' => "bar\nfoo"]],
            ['FOO="bar\rfoo"', ['FOO' => "bar\rfoo"]],
            ['FOO=\'bar\nfoo\'', ['FOO' => 'bar\nfoo']],
            ['FOO=\'bar\rfoo\'', ['FOO' => 'bar\rfoo']],
            ["FOO='bar\nfoo'", ['FOO' => "bar\nfoo"]],
            ['FOO=" FOO "', ['FOO' => ' FOO ']],
            ['FOO="  "', ['FOO' => '  ']],
            ['PATH="c:\\\\"', ['PATH' => 'c:\\']],
            ["FOO=\"bar\nfoo\"", ['FOO' => "bar\nfoo"]],
            ['FOO=BAR\\"', ['FOO' => 'BAR"']],
            ["FOO=BAR\\'BAZ", ['FOO' => "BAR'BAZ"]],
            ['FOO=\\"BAR', ['FOO' => '"BAR']],
            ['FOO=c:\\\\"foo bar"', ['FOO' => 'c:\\foo bar']],
            ["FOO=c:\\\\'foo bar'", ['FOO' => 'c:\\foo bar']],
            ['FOO=foo\\\\\\"bar', ['FOO' => 'foo\\"bar']],

            // concatenated values
            ["FOO='bar''foo'\n", ['FOO' => 'barfoo']],
            ["FOO='bar '' baz'", ['FOO' => 'bar  baz']],
            ["FOO=bar\nBAR='baz'\"\$FOO\"", ['FOO' => 'bar', 'BAR' => 'bazbar']],
            ["FOO='bar '\\'' baz'", ['FOO' => "bar ' baz"]],

            // comments
            ["#FOO=bar\nBAR=foo", ['BAR' => 'foo']],
            ["#FOO=bar # Comment\nBAR=foo", ['BAR' => 'foo']],
            ["FOO='bar foo' # Comment", ['FOO' => 'bar foo']],
            ["FOO='bar#foo' # Comment", ['FOO' => 'bar#foo']],
            ["# Comment\r\nFOO=bar\n# Comment\nBAR=foo", ['FOO' => 'bar', 'BAR' => 'foo']],
            ["FOO=bar # Another comment\nBAR=foo", ['FOO' => 'bar', 'BAR' => 'foo']],
            ["FOO=\n\n# comment\nBAR=bar", ['FOO' => '', 'BAR' => 'bar']],
            ['FOO=NOT#COMMENT', ['FOO' => 'NOT#COMMENT']],
            ['FOO=  # Comment', ['FOO' => '']],
            ["FOO=# Comment\nBAR=foo", ['FOO' => '', 'BAR' => 'foo']],
            ['FOO=#Several words', ['FOO' => '']],
            ["FOO=#Don't\nBAR=foo", ['FOO' => '', 'BAR' => 'foo']],
            ["FOO=#336699\nBAR=foo", ['FOO' => '#336699', 'BAR' => 'foo']],
            ["FOO=#336699 # Comment\nBAR=foo", ['FOO' => '#336699', 'BAR' => 'foo']],
            ["FOO=#\nBAR=foo", ['FOO' => '#', 'BAR' => 'foo']],

            // edge cases (no conversions, only strings as values)
            ['FOO=0', ['FOO' => '0']],
            ['FOO=false', ['FOO' => 'false']],
            ['FOO=null', ['FOO' => 'null']],

            // export
            ['export FOO=bar', ['FOO' => 'bar']],
            ['  export   FOO=bar', ['FOO' => 'bar']],

            // variable expansion
            ["FOO=BAR\nBAR=\$FOO", ['FOO' => 'BAR', 'BAR' => 'BAR']],
            ["FOO=BAR\nBAR=\"\$FOO\"", ['FOO' => 'BAR', 'BAR' => 'BAR']],
            ["FOO=BAR\nBAR='\$FOO'", ['FOO' => 'BAR', 'BAR' => '$FOO']],
            ["FOO_BAR9=BAR\nBAR=\$FOO_BAR9", ['FOO_BAR9' => 'BAR', 'BAR' => 'BAR']],
            ["FOO=BAR\nBAR=\${FOO}Z", ['FOO' => 'BAR', 'BAR' => 'BARZ']],
            ["FOO=BAR\nBAR=\"\$FOO\"_Z", ['FOO' => 'BAR', 'BAR' => 'BAR_Z']],
            ["FOO=BAR\nBAR=\$FOO\"_Z\"", ['FOO' => 'BAR', 'BAR' => 'BAR_Z']],
            ["FOO=BAR\nBAR=\$FOO'_Z'", ['FOO' => 'BAR', 'BAR' => 'BAR_Z']],
            ["FOO=BAR\nBAR=\"\$FOO\"''_Z", ['FOO' => 'BAR', 'BAR' => 'BAR_Z']],
            ["FOO=BAR\nBAR=\"\$FOO\"_Z\"\$FOO\"9", ['FOO' => 'BAR', 'BAR' => 'BAR_ZBAR9']],
            ["FOO=BAR\nBAR=\"\\\\\$FOO\"_Z", ['FOO' => 'BAR', 'BAR' => '\\BAR_Z']],
            ["FOO=BAR\nBAR=\"\\\$FOO\"_Z", ['FOO' => 'BAR', 'BAR' => '$FOO_Z']],
            ["FOO=BAR\nBAR='\$FOO'_Z", ['FOO' => 'BAR', 'BAR' => '$FOO_Z']],
            ["FOO=\nBAR=\"\$FOO\":-Z", ['FOO' => '', 'BAR' => ':-Z']],
            ["FOO=\nBAR=\${FOO:-\"Z\"}", ['FOO' => '', 'BAR' => 'Z']],
            ["FOO=BAR\nBAR=\${FOO:-\"pa$\"\"{Z}\"}", ['FOO' => 'BAR', 'BAR' => 'BAR']],
            ["FOO=BAR\nBAR=\"\${FOO}\$FOO\"_Z", ['FOO' => 'BAR', 'BAR' => 'BARBAR_Z']],
            ["FOO=BAR\nBAR=\"pa$\"FOO", ['FOO' => 'BAR', 'BAR' => 'pa$FOO']],
            ["FOO=BAR\nBAR=\"pa$\"'{FOO}'", ['FOO' => 'BAR', 'BAR' => 'pa${FOO}']],
            ["FOO=BAR\nBAR=\"pa$\"\"\$FOO\"", ['FOO' => 'BAR', 'BAR' => 'pa$BAR']],
            ["FOO=BAR\nBAR=\$FOO}", ['FOO' => 'BAR', 'BAR' => 'BAR}']],
            ["FOO=BAR\nBAR=\\\$FOO", ['FOO' => 'BAR', 'BAR' => '$FOO']],
            ['FOO=" \\$ "', ['FOO' => ' $ ']],
            ['FOO=" $ "', ['FOO' => ' $ ']],
            ['BAR=$LOCAL', ['BAR' => 'local']],
            ['BAR=$REMOTE', ['BAR' => 'remote']],
            ['BAR=$SERVERVAR', ['BAR' => 'servervar']],
            ['FOO=$NOTDEFINED', ['FOO' => '']],
            ["FOO=BAR\nBAR=\${FOO:-TEST}", ['FOO' => 'BAR', 'BAR' => 'BAR']],
            ["FOO=BAR\nBAR=\${NOTDEFINED:-TEST}", ['FOO' => 'BAR', 'BAR' => 'TEST']],
            ["FOO=\nBAR=\${FOO:-TEST}", ['FOO' => '', 'BAR' => 'TEST']],
            ["FOO=\nBAR=\$FOO:-TEST}", ['FOO' => '', 'BAR' => 'TEST}']],
            ["FOO=BAR\nBAR=\${FOO:=TEST}", ['FOO' => 'BAR', 'BAR' => 'BAR']],
            ["FOO=BAR\nBAR=\${NOTDEFINED:=TEST}", ['FOO' => 'BAR', 'NOTDEFINED' => 'TEST', 'BAR' => 'TEST']],
            ["FOO=\nBAR=\${FOO:=TEST}", ['FOO' => 'TEST', 'BAR' => 'TEST']],
            ["FOO=\nBAR=\$FOO:=TEST}", ['FOO' => 'TEST', 'BAR' => 'TEST}']],
            ["FOO=BAR\nBAR=\${FOO:-}", ['FOO' => 'BAR', 'BAR' => 'BAR']],
            ["FOO=BAR\nBAR=\${NOTDEFINED:-}", ['FOO' => 'BAR', 'BAR' => '']],
            ["FOO=\nBAR=\${FOO:-}", ['FOO' => '', 'BAR' => '']],
            ["FOO=\nBAR=\$FOO:-}", ['FOO' => '', 'BAR' => '}']],
            ["FOO=BAR\nBAR=\${FOO:-\${NOTDEFINED}}", ['FOO' => 'BAR', 'BAR' => 'BAR']],
            ["FOO=BAR\nBAR=\"\${FOO:-\${NOTDEFINED:-\${NOTDEFINED}}} \${FOO:-TEST}}\"", ['FOO' => 'BAR', 'BAR' => 'BAR BAR}']],
            ["FOO=BAR\nBAR=\${FOO:=\${NOTDEFINED}}", ['FOO' => 'BAR', 'BAR' => 'BAR']],
            ["FOO=BAR\nBAR=\${FOO:=}", ['FOO' => 'BAR', 'BAR' => 'BAR']],
            ["FOO=BAR\nBAR=\${NOTDEFINED:=}", ['FOO' => 'BAR', 'NOTDEFINED' => '', 'BAR' => '']],
            ["FOO=\nBAR=\${FOO:=}", ['FOO' => '', 'BAR' => '']],
            ["FOO=\nBAR=\$FOO:=}", ['FOO' => '', 'BAR' => '}']],
            ["FOO='foo\\\\bar'\nBAR=\${FOO}", ['FOO' => 'foo\\\\bar', 'BAR' => 'foo\\\\bar']],
            ["BAR=\${NOTDEFINED:=foo\\\\bar}\nFOO=\${NOTDEFINED}", ['NOTDEFINED' => 'foo\\bar', 'BAR' => 'foo\\bar', 'FOO' => 'foo\\bar']],
            ["BAR=\"\${NOTDEFINED:=foo\\\$bar}\"\nFOO=\${NOTDEFINED}", ['NOTDEFINED' => 'foo$bar', 'BAR' => 'foo$bar', 'FOO' => 'foo$bar']],
            ["FOO=foo\nFOOBAR=\${FOO}\${BAR}", ['FOO' => 'foo', 'FOOBAR' => 'foo']],
            ['FOO=pa$}ss', ['FOO' => 'pa$}ss']],
            ['FOO="pa$}ss"', ['FOO' => 'pa$}ss']],
            ['FOO=pa$:-ss', ['FOO' => 'pa$:-ss']],
            ['FOO="pa$:=ss"', ['FOO' => 'pa$:=ss']],
            ['FOO=pa${}ss', ['FOO' => 'pa${}ss']],
            ["BAR=bar\nFOO=\$:-\${BAR}", ['BAR' => 'bar', 'FOO' => '$:-bar']],
            ["BAR=bar\nFOO=\"x\$:-\${BAR}y\"", ['BAR' => 'bar', 'FOO' => 'x$:-bary']],

            // underscores
            ['_FOO=BAR', ['_FOO' => 'BAR']],
            ['_FOO_BAR=FOOBAR', ['_FOO_BAR' => 'FOOBAR']],
            ['__FOO_BAR=FOOBAR', ['__FOO_BAR' => 'FOOBAR']],
        ];

        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $tests = array_merge($tests, [
                // command expansion
                ['FOO=$(echo foo)', ['FOO' => 'foo']],
                ['FOO=$((1+2))', ['FOO' => '3']],
                ['FOO=FOO$((1+2))BAR', ['FOO' => 'FOO3BAR']],
                ["FOO=BAR\nBAR=\"\$(echo \"$\"FOO)\"", ['FOO' => 'BAR', 'BAR' => 'BAR']],
                ["BAR=\"\$(echo '\$FOO\"\"' | tr '\${' 'xy')\"", ['BAR' => 'xFOO']],
                ["FOO=BAR\nBAR=\"\$(echo \$FOO)\$FOO\"_Z", ['FOO' => 'BAR', 'BAR' => 'BARBAR_Z']],
                ['FOO=$(echo "$(echo "$(echo "$(echo foo)")")")', ['FOO' => 'foo']],
                ["FOO=$(echo \"Quotes won't be a problem\")", ['FOO' => 'Quotes won\'t be a problem']],
                ["FOO=bar\nBAR=$(echo \"FOO is \$FOO\")", ['FOO' => 'bar', 'BAR' => 'FOO is bar']],
                ['FOO="\\\\$(echo hi)"', ['FOO' => '\hi']],
                ['FOO="\\\\\\\\$(echo hi)"', ['FOO' => '\\\\hi']],
                ['FOO="\\\\\\$(echo hi)"', ['FOO' => '\$(echo hi)']],
                ['FOO=\\\\$(echo hi)', ['FOO' => '\hi']],
                ['FOO="\\\\$((1+2))"', ['FOO' => '\3']],
            ]);
        }

        return $tests;
    }

    public function testLoad()
    {
        unset($_ENV['FOO']);
        unset($_ENV['BAR']);
        unset($_SERVER['FOO']);
        unset($_SERVER['BAR']);
        putenv('FOO');
        putenv('BAR');

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');

        $path1 = tempnam($tmpdir, 'sf-');
        $path2 = tempnam($tmpdir, 'sf-');

        file_put_contents($path1, 'FOO=BAR');
        file_put_contents($path2, 'BAR=BAZ');

        (new Dotenv())->usePutenv()->load($path1, $path2);

        $foo = getenv('FOO');
        $bar = getenv('BAR');

        putenv('FOO');
        putenv('BAR');
        unlink($path1);
        unlink($path2);
        rmdir($tmpdir);

        $this->assertSame('BAR', $foo);
        $this->assertSame('BAZ', $bar);
    }

    public function testLoadDefinesVarsAssignedWithADefaultValue()
    {
        $vars = ['FOO', 'BAR', 'BAZ', 'QUX', 'SYMFONY_DOTENV_VARS'];
        foreach ($vars as $var) {
            unset($_ENV[$var], $_SERVER[$var]);
            putenv($var);
        }

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');
        file_put_contents($path, "FOO=\nBAR=\${FOO:=foo}\nBAZ=\${QUX:=a\\\\b}\n");

        try {
            (new Dotenv())->usePutenv()->load($path);

            $this->assertSame('foo', $_ENV['FOO']);
            $this->assertSame('foo', $_ENV['BAR']);
            $this->assertSame('a\\b', $_ENV['BAZ']);
            $this->assertSame('a\\b', $_ENV['QUX']);
            $this->assertSame('a\\b', $_SERVER['QUX']);
            $this->assertSame('a\\b', getenv('QUX'));
        } finally {
            foreach ($vars as $var) {
                unset($_ENV[$var], $_SERVER[$var]);
                putenv($var);
            }
            unlink($path);
            rmdir($tmpdir);
        }
    }

    public function testLoadDoesNotReResolveAlreadyLoadedVars()
    {
        unset($_ENV['FOO'], $_ENV['BAR'], $_ENV['SYMFONY_DOTENV_VARS']);
        unset($_SERVER['FOO'], $_SERVER['BAR'], $_SERVER['SYMFONY_DOTENV_VARS']);
        putenv('FOO');
        putenv('BAR');
        putenv('SYMFONY_DOTENV_VARS');

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');

        $path1 = tempnam($tmpdir, 'sf-');
        $path2 = tempnam($tmpdir, 'sf-');

        file_put_contents($path1, "FOO='This\$isokay'");
        file_put_contents($path2, "BAR='hello'");

        try {
            (new Dotenv())->load($path1);
            $this->assertSame('This$isokay', $_ENV['FOO']);

            (new Dotenv())->load($path2);
            $this->assertSame('This$isokay', $_ENV['FOO']);
            $this->assertSame('hello', $_ENV['BAR']);
        } finally {
            unset($_ENV['FOO'], $_ENV['BAR'], $_ENV['SYMFONY_DOTENV_VARS']);
            unset($_SERVER['FOO'], $_SERVER['BAR'], $_SERVER['SYMFONY_DOTENV_VARS']);
            putenv('FOO');
            putenv('BAR');
            putenv('SYMFONY_DOTENV_VARS');
            unlink($path1);
            unlink($path2);
            rmdir($tmpdir);
        }
    }

    public function testReferencingAlreadyLoadedVarDoesNotReExpandOrExecuteCommands()
    {
        $vars = ['OTHER', 'FOO', 'BS', 'CMD', 'BAR', 'BAR_BS', 'BAR_CMD', 'TEST_ENV_KEY', 'LEAKED_FILE', 'SYMFONY_DOTENV_VARS'];
        foreach ($vars as $var) {
            unset($_ENV[$var], $_SERVER[$var]);
            putenv($var);
        }

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path1 = tempnam($tmpdir, 'sf-');
        $path2 = tempnam($tmpdir, 'sf-');
        $path3 = tempnam($tmpdir, 'sf-');
        $leakedPath = $path3.'.secretleaked';

        file_put_contents($path1, "OTHER=leaked\nFOO='secret\$OTHER'\nBS='a\\\\b'\nCMD='\$(echo PWNED)'\n");
        file_put_contents($path2, "BAR=\${FOO}\nBAR_BS=\${BS}\nBAR_CMD=\${CMD}\n");
        file_put_contents($path3, "TEST_ENV_KEY=\${FOO}\n");
        file_put_contents($leakedPath, "LEAKED_FILE=1\n");

        try {
            (new Dotenv())->load($path1);
            (new Dotenv())->load($path2);

            $this->assertSame('secret$OTHER', $_ENV['BAR']);
            $this->assertSame('a\\\\b', $_ENV['BAR_BS']);
            $this->assertSame('$(echo PWNED)', $_ENV['BAR_CMD']);

            $parsed = (new Dotenv())->parse('BAR_BS=${BS}');
            $this->assertSame('a\\\\b', $parsed['BAR_BS']);

            (new Dotenv())->loadEnv($path3, 'TEST_ENV_KEY');
            $this->assertSame('secret$OTHER', $_ENV['TEST_ENV_KEY']);
            $this->assertArrayNotHasKey('LEAKED_FILE', $_ENV);
        } finally {
            foreach ($vars as $var) {
                unset($_ENV[$var], $_SERVER[$var]);
                putenv($var);
            }
            unlink($path1);
            unlink($path2);
            unlink($path3);
            unlink($leakedPath);
            rmdir($tmpdir);
        }
    }

    public function testParseKeepsTheBackslashesOfALoadedVarItRedefines()
    {
        $_SERVER['SYMFONY_DOTENV_VARS'] = $_ENV['SYMFONY_DOTENV_VARS'] = 'FOO';

        try {
            $values = (new Dotenv())->parse("FOO='foo\\\\bar'\nBAR=\${FOO}");

            $this->assertSame('foo\\\\bar', $values['BAR']);
        } finally {
            unset($_SERVER['SYMFONY_DOTENV_VARS'], $_ENV['SYMFONY_DOTENV_VARS']);
        }
    }

    public function testLoadEnvKeepsBackslashesOfReferencedVarsInTheEnvKey()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('File names cannot contain backslashes on Windows.');
        }

        $vars = ['FOO', 'BAR', 'TEST_APP_ENV', 'PICKED', 'SYMFONY_DOTENV_VARS'];
        foreach ($vars as $var) {
            unset($_ENV[$var], $_SERVER[$var]);
            putenv($var);
        }

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path1 = tempnam($tmpdir, 'sf-');
        $path2 = tempnam($tmpdir, 'sf-');
        $envPath = $path2.'.a\\\\bc\\\\d';

        file_put_contents($path1, "FOO='a\\\\b'\n");
        file_put_contents($path2, "BAR='c\\\\d'\nTEST_APP_ENV=\${FOO}\${BAR}\n");
        file_put_contents($envPath, "PICKED=1\n");

        try {
            (new Dotenv())->load($path1);
            (new Dotenv())->loadEnv($path2, 'TEST_APP_ENV');

            $this->assertSame('a\\\\bc\\\\d', $_ENV['TEST_APP_ENV']);
            $this->assertSame('1', $_ENV['PICKED'] ?? null);
        } finally {
            foreach ($vars as $var) {
                unset($_ENV[$var], $_SERVER[$var]);
                putenv($var);
            }
            unlink($path1);
            unlink($path2);
            unlink($envPath);
            @rmdir($tmpdir);
        }
    }

    public function testLoadDoesNotResolveExternalEnvVarsOnlyPresentInServer()
    {
        unset($_ENV['FOO'], $_SERVER['FOO'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        putenv('FOO');
        putenv('SYMFONY_DOTENV_VARS');

        $_SERVER['FOO'] = 'abc$def';

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');
        file_put_contents($path, "FOO=default\n");

        try {
            (new Dotenv())->loadEnv($path, defaultEnv: 'prod');
            $this->assertSame('abc$def', $_ENV['FOO']);
            $this->assertSame('abc$def', $_SERVER['FOO']);
        } finally {
            unset($_ENV['FOO'], $_SERVER['FOO'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
            putenv('FOO');
            putenv('SYMFONY_DOTENV_VARS');
            unlink($path);
            @rmdir($tmpdir);
        }
    }

    public function testLoadDoesNotTruncateExternalEnvVarReferencedFromDotenv()
    {
        foreach ([['env' => true, 'server' => true], ['env' => false, 'server' => true]] as $where) {
            unset($_ENV['EXT_VAR'], $_SERVER['EXT_VAR'], $_ENV['INDIRECT'], $_SERVER['INDIRECT'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
            putenv('EXT_VAR');
            putenv('INDIRECT');
            putenv('SYMFONY_DOTENV_VARS');

            if ($where['env']) {
                $_ENV['EXT_VAR'] = 'secret$word';
            }
            if ($where['server']) {
                $_SERVER['EXT_VAR'] = 'secret$word';
            }

            @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
            $path = tempnam($tmpdir, 'sf-');
            file_put_contents($path, "INDIRECT=\${EXT_VAR}\n");

            try {
                (new Dotenv())->load($path);
                $this->assertSame('secret$word', $_ENV['INDIRECT']);
                $this->assertSame('secret$word', $_SERVER['INDIRECT']);
            } finally {
                unset($_ENV['EXT_VAR'], $_SERVER['EXT_VAR'], $_ENV['INDIRECT'], $_SERVER['INDIRECT'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
                putenv('EXT_VAR');
                putenv('INDIRECT');
                putenv('SYMFONY_DOTENV_VARS');
                unlink($path);
                @rmdir($tmpdir);
            }
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLoadDoesNotTruncateExternalEnvVarOnlyPresentInGetenvOnSelfReference(bool $usePutenv)
    {
        unset($_ENV['EXT_VAR'], $_SERVER['EXT_VAR'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        putenv('SYMFONY_DOTENV_VARS');

        // Mimics `variables_order` lacking both "E" and "S": the OS-provided
        // env var is only reachable through getenv().
        putenv('EXT_VAR=secret$word');

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');
        file_put_contents($path, "EXT_VAR=\${EXT_VAR}\n");

        $dotenv = new Dotenv();

        try {
            $dotenv->usePutenv($usePutenv)->load($path);
            $this->assertSame('secret$word', $_ENV['EXT_VAR']);
            $this->assertSame('secret$word', $_SERVER['EXT_VAR']);
            if ($usePutenv) {
                $this->assertSame('secret$word', getenv('EXT_VAR'));
            }
        } finally {
            unset($_ENV['EXT_VAR'], $_SERVER['EXT_VAR'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
            putenv('EXT_VAR');
            putenv('SYMFONY_DOTENV_VARS');
            unlink($path);
            @rmdir($tmpdir);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLoadResolvesSelfReferencingDefaultWhenNoExternalEnvVarExists(bool $usePutenv)
    {
        unset($_ENV['EXT_VAR'], $_SERVER['EXT_VAR'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        putenv('EXT_VAR');
        putenv('SYMFONY_DOTENV_VARS');

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');
        file_put_contents($path, "EXT_VAR=\${EXT_VAR:-default}\n");

        try {
            (new Dotenv())->usePutenv($usePutenv)->load($path);
            $this->assertSame('default', $_ENV['EXT_VAR']);
            $this->assertSame('default', $_SERVER['EXT_VAR']);
            if ($usePutenv) {
                $this->assertSame('default', getenv('EXT_VAR'));
            }
        } finally {
            unset($_ENV['EXT_VAR'], $_SERVER['EXT_VAR'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
            putenv('EXT_VAR');
            putenv('SYMFONY_DOTENV_VARS');
            unlink($path);
            @rmdir($tmpdir);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLoadPrefersExternalEnvVarOnlyPresentInGetenvOverSelfReferencingDefault(bool $usePutenv)
    {
        unset($_ENV['EXT_VAR'], $_SERVER['EXT_VAR'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        putenv('SYMFONY_DOTENV_VARS');
        putenv('EXT_VAR=external');

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');
        file_put_contents($path, "EXT_VAR=\${EXT_VAR:-default}\n");

        try {
            (new Dotenv())->usePutenv($usePutenv)->load($path);
            $this->assertSame('external', $_ENV['EXT_VAR']);
            $this->assertSame('external', $_SERVER['EXT_VAR']);
        } finally {
            unset($_ENV['EXT_VAR'], $_SERVER['EXT_VAR'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
            putenv('EXT_VAR');
            putenv('SYMFONY_DOTENV_VARS');
            unlink($path);
            @rmdir($tmpdir);
        }
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testLoadDoesNotExecuteShellSyntaxFromExternalEnvVarOnlyPresentInGetenv(bool $usePutenv)
    {
        unset($_ENV['EXT_VAR'], $_SERVER['EXT_VAR'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        putenv('SYMFONY_DOTENV_VARS');
        putenv('EXT_VAR=value$(id)');

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');
        file_put_contents($path, "EXT_VAR=\${EXT_VAR}\n");

        try {
            (new Dotenv())->usePutenv($usePutenv)->load($path);
            $this->assertSame('value$(id)', $_ENV['EXT_VAR']);
            $this->assertSame('value$(id)', $_SERVER['EXT_VAR']);
        } finally {
            unset($_ENV['EXT_VAR'], $_SERVER['EXT_VAR'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
            putenv('EXT_VAR');
            putenv('SYMFONY_DOTENV_VARS');
            unlink($path);
            @rmdir($tmpdir);
        }
    }

    #[DataProvider('provideBackslashedExternalEnvVars')]
    public function testPreservesBackslashesOfExternalEnvVar(string $external, bool $onlyInGetenv, bool $selfReference)
    {
        unset($_ENV['EXT_VAR'], $_SERVER['EXT_VAR'], $_ENV['REF_VAR'], $_SERVER['REF_VAR'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        putenv('SYMFONY_DOTENV_VARS');

        if ($onlyInGetenv) {
            putenv("EXT_VAR=$external");
        } else {
            $_ENV['EXT_VAR'] = $_SERVER['EXT_VAR'] = $external;
        }

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');
        $name = $selfReference ? 'EXT_VAR' : 'REF_VAR';
        file_put_contents($path, "$name=pre\${EXT_VAR}post\n");

        try {
            $dotenv = new Dotenv();
            $onlyInGetenv ? $dotenv->load($path) : $dotenv->overload($path);
            $this->assertSame("pre{$external}post", $_ENV[$name]);
            $this->assertSame("pre{$external}post", $_SERVER[$name]);
        } finally {
            unset($_ENV['EXT_VAR'], $_SERVER['EXT_VAR'], $_ENV['REF_VAR'], $_SERVER['REF_VAR'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
            putenv('EXT_VAR');
            putenv('SYMFONY_DOTENV_VARS');
            unlink($path);
            @rmdir($tmpdir);
        }
    }

    public static function provideBackslashedExternalEnvVars(): iterable
    {
        foreach (['a\\b', 'a\\\\b', 'a\\\\\\b', 'a\\\\\\\\b', 'a\\\\', '\\\\a', 'a\\\\$b'] as $external) {
            foreach ([true, false] as $onlyInGetenv) {
                yield [$external, $onlyInGetenv, true];
                yield [$external, $onlyInGetenv, false];
            }
        }
    }

    public function testOverloadDoesNotExecuteShellSyntaxFromExternalEnvOnSelfReference()
    {
        unset($_ENV['FOO'], $_SERVER['FOO'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        putenv('FOO');
        putenv('SYMFONY_DOTENV_VARS');

        $_ENV['FOO'] = $_SERVER['FOO'] = 'value$(id)';

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');
        file_put_contents($path, "FOO=\${FOO:-default}\n");

        try {
            (new Dotenv())->overload($path);
            $this->assertSame('value$(id)', $_ENV['FOO']);
            $this->assertSame('value$(id)', $_SERVER['FOO']);
        } finally {
            unset($_ENV['FOO'], $_SERVER['FOO'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
            putenv('FOO');
            putenv('SYMFONY_DOTENV_VARS');
            unlink($path);
            @rmdir($tmpdir);
        }
    }

    public function testResolveLoadedVarsClearsStateOnCircularReferenceException()
    {
        unset($_ENV['A'], $_SERVER['A'], $_ENV['B'], $_SERVER['B'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        putenv('A');
        putenv('B');
        putenv('SYMFONY_DOTENV_VARS');

        $_ENV['A'] = $_SERVER['A'] = 'external';

        $dotenv = new Dotenv();

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $circular = tempnam($tmpdir, 'sf-');
        file_put_contents($circular, "A=\${B}\nB=\${A}x\n");
        $selfRef = tempnam($tmpdir, 'sf-');
        file_put_contents($selfRef, "A=\${A:-default}\n");

        try {
            try {
                $dotenv->overload($circular);
                $this->fail('A VariableCircularReferenceException should have been thrown.');
            } catch (VariableCircularReferenceException) {
            }

            unset($_ENV['A'], $_SERVER['A'], $_ENV['B'], $_SERVER['B'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
            putenv('A');
            putenv('B');
            putenv('SYMFONY_DOTENV_VARS');

            $dotenv->load($selfRef);
            $this->assertSame('default', $_ENV['A']);
        } finally {
            unset($_ENV['A'], $_SERVER['A'], $_ENV['B'], $_SERVER['B'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
            putenv('A');
            putenv('B');
            putenv('SYMFONY_DOTENV_VARS');
            unlink($circular);
            unlink($selfRef);
            @rmdir($tmpdir);
        }
    }

    public function testLoadEnv()
    {
        $resetContext = static function (): void {
            unset($_ENV['SYMFONY_DOTENV_VARS']);
            unset($_ENV['FOO']);
            unset($_ENV['TEST_APP_ENV']);
            unset($_SERVER['SYMFONY_DOTENV_VARS']);
            unset($_SERVER['FOO']);
            unset($_SERVER['TEST_APP_ENV']);
            putenv('SYMFONY_DOTENV_VARS');
            putenv('FOO');
            putenv('TEST_APP_ENV');

            $_ENV['EXISTING_KEY'] = $_SERVER['EXISTING_KEY'] = 'EXISTING_VALUE';
            putenv('EXISTING_KEY=EXISTING_VALUE');
        };

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');

        $path = tempnam($tmpdir, 'sf-');

        // .env
        file_put_contents($path, "FOO=BAR\nEXISTING_KEY=NEW_VALUE");

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');
        $this->assertSame('BAR', getenv('FOO'));
        $this->assertSame('dev', getenv('TEST_APP_ENV'));
        $this->assertSame('EXISTING_VALUE', getenv('EXISTING_KEY'));
        $this->assertSame('EXISTING_VALUE', $_ENV['EXISTING_KEY']);

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV', 'dev', ['test'], true);
        $this->assertSame('BAR', getenv('FOO'));
        $this->assertSame('dev', getenv('TEST_APP_ENV'));
        $this->assertSame('NEW_VALUE', getenv('EXISTING_KEY'));
        $this->assertSame('NEW_VALUE', $_ENV['EXISTING_KEY']);

        // .env.local
        file_put_contents("$path.local", "FOO=localBAR\nEXISTING_KEY=localNEW_VALUE");

        $resetContext();
        $_SERVER['TEST_APP_ENV'] = 'local';
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');
        $this->assertSame('localBAR', getenv('FOO'));
        $this->assertSame('EXISTING_VALUE', getenv('EXISTING_KEY'));
        $this->assertSame('EXISTING_VALUE', $_ENV['EXISTING_KEY']);

        $resetContext();
        $_SERVER['TEST_APP_ENV'] = 'local';
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV', 'dev', ['test'], true);
        $this->assertSame('localBAR', getenv('FOO'));
        $this->assertSame('localNEW_VALUE', getenv('EXISTING_KEY'));
        $this->assertSame('localNEW_VALUE', $_ENV['EXISTING_KEY']);

        // special case for test
        $resetContext();
        $_SERVER['TEST_APP_ENV'] = 'test';
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');
        $this->assertSame('BAR', getenv('FOO'));
        $this->assertSame('EXISTING_VALUE', getenv('EXISTING_KEY'));
        $this->assertSame('EXISTING_VALUE', $_ENV['EXISTING_KEY']);

        $resetContext();
        $_SERVER['TEST_APP_ENV'] = 'test';
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV', 'dev', ['test'], true);
        $this->assertSame('BAR', getenv('FOO'));
        $this->assertSame('NEW_VALUE', getenv('EXISTING_KEY'));
        $this->assertSame('NEW_VALUE', $_ENV['EXISTING_KEY']);

        // .env.dev
        file_put_contents("$path.dev", "FOO=devBAR\nEXISTING_KEY=devNEW_VALUE");

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');
        $this->assertSame('devBAR', getenv('FOO'));
        $this->assertSame('EXISTING_VALUE', getenv('EXISTING_KEY'));
        $this->assertSame('EXISTING_VALUE', $_ENV['EXISTING_KEY']);

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV', 'dev', ['test'], true);
        $this->assertSame('devBAR', getenv('FOO'));
        $this->assertSame('devNEW_VALUE', getenv('EXISTING_KEY'));
        $this->assertSame('devNEW_VALUE', $_ENV['EXISTING_KEY']);

        // .env.dev.local
        file_put_contents("$path.dev.local", "FOO=devlocalBAR\nEXISTING_KEY=devlocalNEW_VALUE");

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');
        $this->assertSame('devlocalBAR', getenv('FOO'));
        $this->assertSame('EXISTING_VALUE', getenv('EXISTING_KEY'));
        $this->assertSame('EXISTING_VALUE', $_ENV['EXISTING_KEY']);

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV', 'dev', ['test'], true);
        $this->assertSame('devlocalBAR', getenv('FOO'));
        $this->assertSame('devlocalNEW_VALUE', getenv('EXISTING_KEY'));
        $this->assertSame('devlocalNEW_VALUE', $_ENV['EXISTING_KEY']);
        unlink("$path.local");
        unlink("$path.dev");
        unlink("$path.dev.local");

        // .env.dist
        file_put_contents("$path.dist", "FOO=distBAR\nEXISTING_KEY=distNEW_VALUE");

        $resetContext();
        unlink($path);
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');
        $this->assertSame('distBAR', getenv('FOO'));
        $this->assertSame('EXISTING_VALUE', getenv('EXISTING_KEY'));
        $this->assertSame('EXISTING_VALUE', $_ENV['EXISTING_KEY']);

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV', 'dev', ['test'], true);
        $this->assertSame('distBAR', getenv('FOO'));
        $this->assertSame('distNEW_VALUE', getenv('EXISTING_KEY'));
        $this->assertSame('distNEW_VALUE', $_ENV['EXISTING_KEY']);
        unlink("$path.dist");

        $resetContext();
        unset($_ENV['EXISTING_KEY'], $_SERVER['EXISTING_KEY']);
        putenv('EXISTING_KEY');
        rmdir($tmpdir);
    }

    public function testLoadEnvResolvesVariablesFromOverriddenFiles()
    {
        $resetContext = static function (): void {
            unset($_ENV['SYMFONY_DOTENV_VARS'], $_ENV['REDIS_HOST'], $_ENV['LOCK_DSN'], $_ENV['HOST'], $_ENV['DSN'], $_ENV['FOO'], $_ENV['BAR'], $_ENV['DATABASE_URL'], $_ENV['TEST_APP_ENV']);
            unset($_SERVER['SYMFONY_DOTENV_VARS'], $_SERVER['REDIS_HOST'], $_SERVER['LOCK_DSN'], $_SERVER['HOST'], $_SERVER['DSN'], $_SERVER['FOO'], $_SERVER['BAR'], $_SERVER['DATABASE_URL'], $_SERVER['TEST_APP_ENV']);
            putenv('SYMFONY_DOTENV_VARS');
            putenv('REDIS_HOST');
            putenv('LOCK_DSN');
            putenv('HOST');
            putenv('DSN');
            putenv('FOO');
            putenv('BAR');
            putenv('DATABASE_URL');
            putenv('TEST_APP_ENV');
        };

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');

        // .env defines REDIS_HOST and LOCK_DSN referencing it
        file_put_contents($path, "REDIS_HOST=localhost\nLOCK_DSN=redis://\${REDIS_HOST}");
        // .env.local overrides REDIS_HOST
        file_put_contents("$path.local", 'REDIS_HOST=aaa');

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('aaa', getenv('REDIS_HOST'));
        $this->assertSame('redis://aaa', getenv('LOCK_DSN'));

        // backslash + variable in double-quoted value must resolve correctly
        file_put_contents($path, "HOST=localhost\nDSN=\"path\\\\\${HOST}\"");
        file_put_contents("$path.local", 'HOST=override');

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('override', getenv('HOST'));
        $this->assertSame('path\\override', getenv('DSN'));

        // single-quoted $ must stay literal and not be resolved
        file_put_contents($path, "BAR=hello\nFOO='\$BAR'");
        file_put_contents("$path.local", 'BAR=world');

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('$BAR', getenv('FOO'));
        $this->assertSame('world', getenv('BAR'));

        // escaped $ in double-quoted value must stay literal during deferred resolution
        file_put_contents($path, 'FOO="\$2y\$10\$AAAAAAAAAAAAAAAAAAAAAAAAAA.BBBBBBBBBBBBBBBBBBBBBB"');
        file_put_contents("$path.local", 'BAR=dummy');

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('$2y$10$AAAAAAAAAAAAAAAAAAAAAAAAAA.BBBBBBBBBBBBBBBBBBBBBB', getenv('FOO'));

        // escaped $ in unquoted value must stay literal during deferred resolution
        file_put_contents($path, 'FOO=\$2y\$10\$AAAAAAAAAAAAAAAAAAAAAAAAAA.BBBBBBBBBBBBBBBBBBBBBB');
        file_put_contents("$path.local", 'BAR=dummy');

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('$2y$10$AAAAAAAAAAAAAAAAAAAAAAAAAA.BBBBBBBBBBBBBBBBBBBBBB', getenv('FOO'));

        // double backslash in unquoted value without $ must be unescaped during deferred resolution
        file_put_contents($path, 'DATABASE_URL=sqlsrv://user:pass@localhost\\\\SQLEXPRESS/db');
        file_put_contents("$path.local", 'BAR=dummy');

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('sqlsrv://user:pass@localhost\\SQLEXPRESS/db', getenv('DATABASE_URL'));

        // double backslash + variable in cross-file resolution must not double-unescape
        file_put_contents($path, "HOST=localhost\nDSN=\"path\\\\\\\\:\${HOST}\"");
        file_put_contents("$path.local", 'HOST=override');

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('path\\\\:override', getenv('DSN'));

        $resetContext();
        unlink("$path.local");
        unlink($path);
        rmdir($tmpdir);
    }

    public function testLoadMultiplePathsResolvesVariables()
    {
        unset($_ENV['SYMFONY_DOTENV_VARS'], $_ENV['HOST'], $_ENV['URL']);
        unset($_SERVER['SYMFONY_DOTENV_VARS'], $_SERVER['HOST'], $_SERVER['URL']);
        putenv('SYMFONY_DOTENV_VARS');
        putenv('HOST');
        putenv('URL');

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path1 = tempnam($tmpdir, 'sf-');
        $path2 = tempnam($tmpdir, 'sf-');

        file_put_contents($path1, "HOST=localhost\nURL=http://\${HOST}");
        file_put_contents($path2, 'HOST=production');

        (new Dotenv())->usePutenv()->load($path1, $path2);

        $this->assertSame('production', getenv('HOST'));
        $this->assertSame('http://production', getenv('URL'));

        putenv('SYMFONY_DOTENV_VARS');
        putenv('HOST');
        putenv('URL');
        unlink($path1);
        unlink($path2);
        rmdir($tmpdir);
    }

    public function testLoadDoesNotRunTheOutputOfCommands()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test cannot be run on Windows.');
        }

        $vars = ['SYMFONY_DOTENV_VARS', 'SECRET', 'OUTPUT', 'GREETING', 'COPY', 'LITERAL', 'REFERENCE'];
        $reset = static function () use ($vars): void {
            foreach ($vars as $var) {
                unset($_ENV[$var], $_SERVER[$var]);
                putenv($var);
            }
        };

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');
        file_put_contents($path, <<<'EOTXT'
            SECRET=secret
            OUTPUT="$(echo '$(echo ran) ${SECRET} $SECRET')"
            GREETING="$(echo hi)"
            COPY="$(echo "$GREETING $SECRET")"
            LITERAL='$(echo ran)'
            EOTXT);
        $path2 = tempnam($tmpdir, 'sf-');
        file_put_contents($path2, 'REFERENCE="${OUTPUT} ${LITERAL}"');

        $reset();
        (new Dotenv())->usePutenv()->load($path);

        $this->assertSame('$(echo ran) ${SECRET} $SECRET', getenv('OUTPUT'));
        $this->assertSame('hi secret', getenv('COPY'));

        (new Dotenv())->usePutenv()->load($path2);

        $this->assertSame('$(echo ran) ${SECRET} $SECRET $(echo ran)', getenv('REFERENCE'));

        $reset();
        unlink($path);
        unlink($path2);
        rmdir($tmpdir);
    }

    public function testLoadEnvResolvesCommandsWithOverriddenVars()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test cannot be run on Windows.');
        }

        $resetContext = static function (): void {
            unset($_ENV['SYMFONY_DOTENV_VARS'], $_ENV['HOST'], $_ENV['RESOLVED'], $_ENV['TEST_APP_ENV']);
            unset($_SERVER['SYMFONY_DOTENV_VARS'], $_SERVER['HOST'], $_SERVER['RESOLVED'], $_SERVER['TEST_APP_ENV']);
            putenv('SYMFONY_DOTENV_VARS');
            putenv('HOST');
            putenv('RESOLVED');
            putenv('TEST_APP_ENV');
        };

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');

        file_put_contents($path, "HOST=original\nRESOLVED=\"\$(echo \${HOST})\"");
        file_put_contents("$path.local", 'HOST=overridden');

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('overridden', getenv('HOST'));
        $this->assertSame('overridden', getenv('RESOLVED'));

        $resetContext();
        unlink("$path.local");
        unlink($path);
        rmdir($tmpdir);
    }

    public function testLoadEnvResolvesUnquotedCommandsWithOverriddenVars()
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            $this->markTestSkipped('This test cannot be run on Windows.');
        }

        $resetContext = static function (): void {
            unset($_ENV['SYMFONY_DOTENV_VARS'], $_ENV['HOST'], $_ENV['RESOLVED'], $_ENV['TEST_APP_ENV']);
            unset($_SERVER['SYMFONY_DOTENV_VARS'], $_SERVER['HOST'], $_SERVER['RESOLVED'], $_SERVER['TEST_APP_ENV']);
        };

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');

        file_put_contents($path, "HOST=original\nRESOLVED=\$(echo \${HOST})");
        file_put_contents("$path.local", 'HOST=overridden');

        $resetContext();
        (new Dotenv())->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('overridden', $_ENV['HOST']);
        $this->assertSame('overridden', $_ENV['RESOLVED']);

        $resetContext();
        unlink("$path.local");
        unlink($path);
        rmdir($tmpdir);
    }

    #[DataProvider('getVariablesReferencingVariables')]
    public function testLoadDoesNotMixReferencedValuesWithTheTextAroundThem(string $data, string $expected)
    {
        $resetContext = static function (): void {
            foreach (['SYMFONY_DOTENV_VARS', 'FOO', 'BAR', 'BAZ'] as $name) {
                unset($_ENV[$name], $_SERVER[$name]);
                putenv($name);
            }
        };

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');
        file_put_contents($path, $data);

        try {
            $resetContext();
            $this->assertSame($expected, (new Dotenv())->parse($data)['BAZ']);

            (new Dotenv())->usePutenv()->load($path);

            $this->assertSame($expected, $_ENV['BAZ']);
            $this->assertSame($expected, $_SERVER['BAZ']);
            $this->assertSame($expected, getenv('BAZ'));
        } finally {
            $resetContext();
            unlink($path);
            @rmdir($tmpdir);
        }
    }

    public static function getVariablesReferencingVariables(): iterable
    {
        yield 'text after a var that ends with a var' => ["FOO=app\nBAR=\$FOO\nBAZ=\${BAR}_test", 'app_test'];
        yield 'text after a var that ends with a prefixed var' => ["FOO=app\nBAR=my-\$FOO\nBAZ=\${BAR}2", 'my-app2'];
        yield 'text after a var that ends with a var in braces' => ["FOO=app\nBAR=\${FOO}\nBAZ=\${BAR}_test", 'app_test'];
        yield 'text after a var that ends with a quoted $' => ["FOO=app\nBAR='\$FOO'\nBAZ=\${BAR}_test", '$FOO_test'];
        yield 'text after a var that ends with a backslash and a var' => ["FOO=app\nBAR=\"\\\\\\\\\$FOO\"\nBAZ=\${BAR}_test", '\\\\app_test'];
        yield 'text after a var that ends with a literal $' => ["FOO=app\nBAR=\$\nBAZ=\${BAR}FOO", '$FOO'];
        yield 'literal $ before a var' => ["FOO=app\nBAZ=\$\$FOO", '$app'];
        yield 'literal $ before a var in braces' => ["FOO=app\nBAZ=\$\${FOO}", '$app'];
        yield 'several literal $ before a var' => ["FOO=app\nBAZ=\$\$\$FOO", '$$app'];
        yield 'literal ${ before a var' => ["FOO=app\nBAZ=\"\${\$FOO}\"", '${app}'];
        yield 'literal $ before a var that has the name of a var' => ["FOO=BAR\nBAR=app\nBAZ=\$\$FOO", '$BAR'];
        yield 'literal ${ before a var in an unused default value' => ["FOO=app\nBAR=test\nBAZ=\"\${FOO:-\${\$BAR}}\"", 'app'];
        yield 'literal $ before a digit' => ["FOO=\$5\nBAR=\$FOO\nBAZ=\${BAR}0", '$50'];
    }

    public function testLoadEnvSelfReferencingVariableWithDefault()
    {
        $resetContext = static function (): void {
            unset($_ENV['SYMFONY_DOTENV_VARS'], $_ENV['MY_VAR'], $_ENV['TEST_APP_ENV']);
            unset($_SERVER['SYMFONY_DOTENV_VARS'], $_SERVER['MY_VAR'], $_SERVER['TEST_APP_ENV']);
            putenv('SYMFONY_DOTENV_VARS');
            putenv('MY_VAR');
            putenv('TEST_APP_ENV');
        };

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');

        // Self-referencing variable with default value
        file_put_contents($path, 'MY_VAR="${MY_VAR:-default_value}"');

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('default_value', getenv('MY_VAR'));

        // When host env is set, it should take precedence
        $resetContext();
        putenv('MY_VAR=host_value');
        $_ENV['MY_VAR'] = 'host_value';
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('host_value', getenv('MY_VAR'));

        // Self-referencing variable with := (assign default)
        file_put_contents($path, 'MY_VAR="${MY_VAR:=fallback}"');

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('fallback', getenv('MY_VAR'));

        $resetContext();
        putenv('MY_VAR');
        unlink($path);
        @rmdir($tmpdir);
    }

    public function testLoadSelfReferencingVariableWithSuffix()
    {
        $resetContext = static function (): void {
            unset($_ENV['SYMFONY_DOTENV_VARS'], $_ENV['MY_VAR']);
            unset($_SERVER['SYMFONY_DOTENV_VARS'], $_SERVER['MY_VAR']);
            putenv('SYMFONY_DOTENV_VARS');
            putenv('MY_VAR');
        };

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $basePath = tempnam($tmpdir, 'sf-');
        $overridePath = tempnam($tmpdir, 'sf-');

        // Base file sets original value, override file appends suffix
        file_put_contents($basePath, 'MY_VAR=original');
        file_put_contents($overridePath, 'MY_VAR="${MY_VAR}_suffix"');

        $resetContext();
        $dotenv = (new Dotenv())->usePutenv();
        $dotenv->load($basePath);
        $dotenv->load($overridePath);

        $this->assertSame('original_suffix', getenv('MY_VAR'));

        // Test with the suffix out of the quotes
        file_put_contents($overridePath, 'MY_VAR="$MY_VAR"_suffix');

        $resetContext();
        $dotenv = (new Dotenv())->usePutenv();
        $dotenv->load($basePath);
        $dotenv->load($overridePath);

        $this->assertSame('original_suffix', getenv('MY_VAR'));

        // Test with prefix instead of suffix
        file_put_contents($overridePath, 'MY_VAR="prefix_${MY_VAR}"');

        $resetContext();
        $dotenv = (new Dotenv())->usePutenv();
        $dotenv->load($basePath);
        $dotenv->load($overridePath);

        $this->assertSame('prefix_original', getenv('MY_VAR'));

        // Test chained loads (three files)
        $thirdPath = tempnam($tmpdir, 'sf-');
        file_put_contents($overridePath, 'MY_VAR="${MY_VAR}_middle"');
        file_put_contents($thirdPath, 'MY_VAR="${MY_VAR}_end"');

        $resetContext();
        $dotenv = (new Dotenv())->usePutenv();
        $dotenv->load($basePath);
        $dotenv->load($overridePath);
        $dotenv->load($thirdPath);

        $this->assertSame('original_middle_end', getenv('MY_VAR'));

        $resetContext();
        unlink($basePath);
        unlink($overridePath);
        unlink($thirdPath);
        @rmdir($tmpdir);
    }

    #[DataProvider('getVariablesReferencingSelfReferencingVariables')]
    public function testLoadVariableReferencingSelfReferencingVariable(string $data, array $expected, array $env = [])
    {
        $resetContext = static function (): void {
            foreach (['SYMFONY_DOTENV_VARS', 'FOO', 'BAR', 'BAZ'] as $name) {
                unset($_ENV[$name], $_SERVER[$name]);
                putenv($name);
            }
        };

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');

        try {
            foreach ([$data, implode("\n", array_reverse(explode("\n", $data)))] as $content) {
                file_put_contents($path, $content);

                $resetContext();
                foreach ($env as $name => $value) {
                    $_ENV[$name] = $_SERVER[$name] = $value;
                }
                (new Dotenv())->usePutenv()->overload($path);

                foreach ($expected as $name => $value) {
                    $this->assertSame($value, $_ENV[$name]);
                    $this->assertSame($value, $_SERVER[$name]);
                    $this->assertSame($value, getenv($name));
                }
            }
        } finally {
            $resetContext();
            unlink($path);
            @rmdir($tmpdir);
        }
    }

    public static function getVariablesReferencingSelfReferencingVariables(): iterable
    {
        yield 'default value' => ["FOO=\${FOO:-app}_test\nBAR=db/\${FOO}", ['FOO' => 'app_test', 'BAR' => 'db/app_test']];
        yield 'external value' => ["FOO=\${FOO}_test\nBAR=db/\${FOO}", ['FOO' => 'app_test', 'BAR' => 'db/app_test'], ['FOO' => 'app']];
        yield 'external value with a $' => ["FOO=\${FOO}_test\nBAR=db/\${FOO}", ['FOO' => 'a$BAZ_test', 'BAR' => 'db/a$BAZ_test'], ['FOO' => 'a$BAZ']];
        yield 'no value' => ["FOO=\$FOO:a\nBAR=\$FOO", ['FOO' => ':a', 'BAR' => ':a']];
        yield 'without braces' => ["FOO=\${FOO:-a}b\nBAZ=c\nBAR=\$FOO\$BAZ", ['FOO' => 'ab', 'BAR' => 'abc']];
        yield 'with a closing brace' => ["FOO=\${FOO:-a}b\nBAR=\"{\$FOO}\"", ['FOO' => 'ab', 'BAR' => '{ab}']];
        yield 'with an unused default value' => ["FOO=\${FOO:-a}b\nBAR=\${FOO:-c}", ['FOO' => 'ab', 'BAR' => 'ab']];
        yield 'with a used default value' => ["FOO=\${FOO}\nBAR=\${FOO:-c}", ['FOO' => '', 'BAR' => 'c']];
        yield 'several self-references' => ["FOO=\${FOO:-a}b\nBAR=\${BAR:-c}\$FOO\nBAZ=\$BAR", ['FOO' => 'ab', 'BAR' => 'cab', 'BAZ' => 'cab']];
    }

    public function testLoadEnvSelfReferencingEnvKeyControlsFileLoading()
    {
        $resetContext = static function (): void {
            unset($_ENV['SYMFONY_DOTENV_VARS'], $_ENV['TEST_APP_ENV'], $_ENV['FOO']);
            unset($_SERVER['SYMFONY_DOTENV_VARS'], $_SERVER['TEST_APP_ENV'], $_SERVER['FOO']);
            putenv('SYMFONY_DOTENV_VARS');
            putenv('TEST_APP_ENV');
            putenv('FOO');
        };

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');

        // APP_ENV with self-referencing default must control which .env files are loaded
        file_put_contents($path, 'TEST_APP_ENV="${TEST_APP_ENV:-dev}"'."\nFOO=bar");
        file_put_contents("$path.dev", 'FOO=devbar');

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('dev', getenv('TEST_APP_ENV'));
        $this->assertSame('devbar', getenv('FOO'));

        // Host env should override the default and control file loading
        $resetContext();
        file_put_contents("$path.prod", 'FOO=prodbar');
        putenv('TEST_APP_ENV=prod');
        $_ENV['TEST_APP_ENV'] = 'prod';
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('prod', getenv('TEST_APP_ENV'));
        $this->assertSame('prodbar', getenv('FOO'));

        $resetContext();
        putenv('TEST_APP_ENV');
        @unlink("$path.dev");
        @unlink("$path.prod");
        unlink($path);
        @rmdir($tmpdir);
    }

    public function testLoadEnvThrowsOnCircularVariableReferences()
    {
        $resetContext = static function (): void {
            unset($_ENV['SYMFONY_DOTENV_VARS'], $_ENV['A'], $_ENV['B'], $_ENV['TEST_APP_ENV']);
            unset($_SERVER['SYMFONY_DOTENV_VARS'], $_SERVER['A'], $_SERVER['B'], $_SERVER['TEST_APP_ENV']);
        };

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path1 = tempnam($tmpdir, 'sf-');
        $path2 = tempnam($tmpdir, 'sf-');

        // Mutual references that grow each pass — never stabilize
        file_put_contents($path1, 'A=${B}x');
        file_put_contents($path2, 'B=${A}y');

        $resetContext();
        try {
            $this->expectException(VariableCircularReferenceException::class);
            $this->expectExceptionMessage('Too many levels of variable indirection');
            (new Dotenv())->load($path1, $path2);
        } finally {
            $resetContext();
            unlink($path1);
            unlink($path2);
            rmdir($tmpdir);
        }
    }

    public function testLoadEnvUnquotedSpaceWithVariableDoesNotThrow()
    {
        $resetContext = static function (): void {
            unset($_ENV['SYMFONY_DOTENV_VARS'], $_ENV['PREFIX'], $_ENV['LABEL'], $_ENV['TEST_APP_ENV']);
            unset($_SERVER['SYMFONY_DOTENV_VARS'], $_SERVER['PREFIX'], $_SERVER['LABEL'], $_SERVER['TEST_APP_ENV']);
            putenv('SYMFONY_DOTENV_VARS');
            putenv('PREFIX');
            putenv('LABEL');
            putenv('TEST_APP_ENV');
        };

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');

        // Unquoted value with a space and a variable reference
        file_put_contents($path, "PREFIX=hello\nLABEL=\${PREFIX} world");
        file_put_contents("$path.local", 'PREFIX=overridden');

        $resetContext();
        (new Dotenv())->usePutenv()->loadEnv($path, 'TEST_APP_ENV');

        $this->assertSame('overridden', getenv('PREFIX'));
        $this->assertSame('overridden world', getenv('LABEL'));

        $resetContext();
        unlink("$path.local");
        unlink($path);
        rmdir($tmpdir);
    }

    public function testOverload()
    {
        unset($_ENV['FOO']);
        unset($_ENV['BAR']);
        unset($_SERVER['FOO']);
        unset($_SERVER['BAR']);

        putenv('FOO=initial_foo_value');
        putenv('BAR=initial_bar_value');
        $_ENV['FOO'] = 'initial_foo_value';
        $_ENV['BAR'] = 'initial_bar_value';

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');

        $path1 = tempnam($tmpdir, 'sf-');
        $path2 = tempnam($tmpdir, 'sf-');

        file_put_contents($path1, 'FOO=BAR');
        file_put_contents($path2, 'BAR=BAZ');

        (new Dotenv())->usePutenv()->overload($path1, $path2);

        $foo = getenv('FOO');
        $bar = getenv('BAR');

        putenv('FOO');
        putenv('BAR');
        unlink($path1);
        unlink($path2);
        rmdir($tmpdir);

        $this->assertSame('BAR', $foo);
        $this->assertSame('BAZ', $bar);
    }

    public function testLoadDirectory()
    {
        $this->expectException(PathException::class);
        $dotenv = new Dotenv();
        $dotenv->load(__DIR__);
    }

    public function testServerSuperglobalIsNotOverridden()
    {
        $originalValue = $_SERVER['argc'];

        $dotenv = new Dotenv();
        $dotenv->populate(['argc' => 'new_value']);

        $this->assertSame($originalValue, $_SERVER['argc']);
    }

    public function testEnvVarIsNotOverridden()
    {
        putenv('TEST_ENV_VAR=original_value');
        $_SERVER['TEST_ENV_VAR'] = 'original_value';

        $dotenv = (new Dotenv())->usePutenv();
        $dotenv->populate(['TEST_ENV_VAR' => 'new_value']);

        $this->assertSame('original_value', getenv('TEST_ENV_VAR'));
    }

    public function testHttpVarIsPartiallyOverridden()
    {
        $_SERVER['HTTP_TEST_ENV_VAR'] = 'http_value';

        $dotenv = (new Dotenv())->usePutenv();
        $dotenv->populate(['HTTP_TEST_ENV_VAR' => 'env_value']);

        $this->assertSame('env_value', getenv('HTTP_TEST_ENV_VAR'));
        $this->assertSame('env_value', $_ENV['HTTP_TEST_ENV_VAR']);
        $this->assertSame('http_value', $_SERVER['HTTP_TEST_ENV_VAR']);
    }

    public function testHttpVarsIgnoreRequestHeaders()
    {
        unset($_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS'], $_ENV['DOTENV_HTTP_REF'], $_SERVER['DOTENV_HTTP_REF']);
        putenv('SYMFONY_DOTENV_VARS');

        // FastCGI SAPIs expose request headers as HTTP_* vars in $_ENV too
        $_SERVER['HTTP_DOTENV_A'] = $_ENV['HTTP_DOTENV_A'] = 'request header';
        $_SERVER['HTTP_DOTENV_B'] = $_ENV['HTTP_DOTENV_B'] = 'request header';
        putenv('HTTP_DOTENV_B=process');

        try {
            $dotenv = new Dotenv();
            $dotenv->populate($dotenv->parse("HTTP_DOTENV_A=a\nHTTP_DOTENV_B=b\nDOTENV_HTTP_REF=\${HTTP_DOTENV_A}-\${HTTP_DOTENV_B}"));

            $this->assertSame('a', $_ENV['HTTP_DOTENV_A']);
            $this->assertSame('process', $_ENV['HTTP_DOTENV_B']);
            $this->assertSame('a-process', $_ENV['DOTENV_HTTP_REF']);
            $this->assertSame('request header', $_SERVER['HTTP_DOTENV_A']);
            $this->assertSame('HTTP_DOTENV_A,DOTENV_HTTP_REF', $_ENV['SYMFONY_DOTENV_VARS']);
            $this->assertContains('HTTP_DOTENV_A', Dotenv::getCheckedVars());
        } finally {
            putenv('HTTP_DOTENV_B');
            unset($_ENV['HTTP_DOTENV_A'], $_SERVER['HTTP_DOTENV_A'], $_ENV['HTTP_DOTENV_B'], $_SERVER['HTTP_DOTENV_B']);
            unset($_ENV['DOTENV_HTTP_REF'], $_SERVER['DOTENV_HTTP_REF'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        }
    }

    public function testHttpVarsIgnoreRequestHeadersWhenLoadingFiles()
    {
        unset($_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        putenv('SYMFONY_DOTENV_VARS');

        $_SERVER['HTTP_DOTENV_C'] = $_ENV['HTTP_DOTENV_C'] = 'request header';

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');
        file_put_contents($path, 'HTTP_DOTENV_C=${HTTP_DOTENV_C:-default}');

        try {
            (new Dotenv())->load($path);

            $this->assertSame('default', $_ENV['HTTP_DOTENV_C']);
            $this->assertSame('request header', $_SERVER['HTTP_DOTENV_C']);
        } finally {
            unlink($path);
            unset($_ENV['HTTP_DOTENV_C'], $_SERVER['HTTP_DOTENV_C'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        }
    }

    public function testHttpVarsListedByTheEnvIgnoreRequestHeaders()
    {
        // SYMFONY_DOTENV_VARS can come from the env of the process
        $_SERVER['SYMFONY_DOTENV_VARS'] = $_ENV['SYMFONY_DOTENV_VARS'] = 'HTTP_DOTENV_D,HTTP_DOTENV_E,HTTP_DOTENV_F';
        $_SERVER['HTTP_DOTENV_D'] = $_ENV['HTTP_DOTENV_D'] = 'request header';
        $_SERVER['HTTP_DOTENV_E'] = $_ENV['HTTP_DOTENV_E'] = 'request header';
        $_SERVER['HTTP_DOTENV_F'] = $_ENV['HTTP_DOTENV_F'] = 'request header';
        $_SERVER['HTTP_DOTENV_G'] = $_ENV['HTTP_DOTENV_G'] = 'request header';
        putenv('HTTP_DOTENV_E=process');

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path1 = tempnam($tmpdir, 'sf-');
        $path2 = tempnam($tmpdir, 'sf-');
        file_put_contents($path1, "DOTENV_HTTP_REF=\${HTTP_DOTENV_F:-unset}-\${HTTP_DOTENV_E}\nHTTP_DOTENV_D=\${HTTP_DOTENV_D:-default}\nHTTP_DOTENV_G=dotenv");
        file_put_contents($path2, 'DOTENV_HTTP_REF2=${HTTP_DOTENV_G}');

        try {
            (new Dotenv())->load($path1, $path2);

            $this->assertSame('unset-process', $_ENV['DOTENV_HTTP_REF']);
            $this->assertSame('default', $_ENV['HTTP_DOTENV_D']);
            $this->assertSame('process', $_ENV['HTTP_DOTENV_E']);
            $this->assertArrayNotHasKey('HTTP_DOTENV_F', $_ENV);
            $this->assertSame('dotenv', $_ENV['DOTENV_HTTP_REF2']);
            $this->assertSame('request header', $_SERVER['HTTP_DOTENV_F']);
        } finally {
            putenv('HTTP_DOTENV_E');
            unlink($path1);
            unlink($path2);
            unset($_ENV['HTTP_DOTENV_D'], $_SERVER['HTTP_DOTENV_D'], $_ENV['HTTP_DOTENV_E'], $_SERVER['HTTP_DOTENV_E'], $_ENV['HTTP_DOTENV_F'], $_SERVER['HTTP_DOTENV_F'], $_ENV['HTTP_DOTENV_G'], $_SERVER['HTTP_DOTENV_G']);
            unset($_ENV['DOTENV_HTTP_REF'], $_SERVER['DOTENV_HTTP_REF'], $_ENV['DOTENV_HTTP_REF2'], $_SERVER['DOTENV_HTTP_REF2'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        }
    }

    #[RunInSeparateProcess]
    public function testHttpVarsAreLoadedWhenGetenvRecordsTheVarsReadByName()
    {
        // "composer dump-env" records the vars read by name with a getenv() function of this namespace
        eval(<<<'EOPHP'
            namespace Symfony\Component\Dotenv;

            function getenv(?string $name = null, bool $local_only = false): string|array|false
            {
                return null === $name ? \getenv($name, $local_only) : "read of $name";
            }
            EOPHP);

        unset($_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        $dotenv = new Dotenv();
        $dotenv->populate($dotenv->parse("HTTP_DOTENV_H=dotenv\nHTTP_DOTENV_REF=\${HTTP_DOTENV_I}"));

        $this->assertSame('dotenv', $_ENV['HTTP_DOTENV_H']);
        $this->assertSame('read of HTTP_DOTENV_I', $_ENV['HTTP_DOTENV_REF']);
    }

    #[RunInSeparateProcess]
    public function testHttpVarsIgnoreRequestHeadersReturnedByGetenvWithoutName()
    {
        // PHP-FPM and php-cgi return the request headers from getenv() without a name, and from getenv($name) without $local_only
        eval(<<<'EOPHP'
            namespace Symfony\Component\Dotenv;

            function getenv(?string $name = null, bool $local_only = false): string|array|false
            {
                $headers = ['HTTP_DOTENV_J' => 'request header'];

                if (null === $name) {
                    return $headers + \getenv();
                }

                return $local_only ? \getenv($name, true) : $headers[$name] ?? \getenv($name);
            }
            EOPHP);

        unset($_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS']);
        $dotenv = new Dotenv();
        $dotenv->populate($dotenv->parse('HTTP_DOTENV_J=dotenv'));

        $this->assertSame('dotenv', $_ENV['HTTP_DOTENV_J']);
    }

    public function testEnvVarIsOverridden()
    {
        putenv('TEST_ENV_VAR_OVERRIDDEN=original_value');

        $dotenv = (new Dotenv())->usePutenv();
        $dotenv->populate(['TEST_ENV_VAR_OVERRIDDEN' => 'new_value'], true);

        $this->assertSame('new_value', getenv('TEST_ENV_VAR_OVERRIDDEN'));
        $this->assertSame('new_value', $_ENV['TEST_ENV_VAR_OVERRIDDEN']);
        $this->assertSame('new_value', $_SERVER['TEST_ENV_VAR_OVERRIDDEN']);
    }

    public function testMemorizingLoadedVarsNamesInSpecialVar()
    {
        // Special variable not exists
        unset($_ENV['SYMFONY_DOTENV_VARS']);
        unset($_SERVER['SYMFONY_DOTENV_VARS']);
        putenv('SYMFONY_DOTENV_VARS');

        unset($_ENV['APP_DEBUG']);
        unset($_SERVER['APP_DEBUG']);
        putenv('APP_DEBUG');
        unset($_ENV['DATABASE_URL']);
        unset($_SERVER['DATABASE_URL']);
        putenv('DATABASE_URL');

        $dotenv = (new Dotenv())->usePutenv();
        $dotenv->populate(['APP_DEBUG' => '1', 'DATABASE_URL' => 'mysql://root@localhost/db']);

        $this->assertSame('APP_DEBUG,DATABASE_URL', getenv('SYMFONY_DOTENV_VARS'));

        // Special variable has a value
        $_ENV['SYMFONY_DOTENV_VARS'] = 'APP_ENV';
        $_SERVER['SYMFONY_DOTENV_VARS'] = 'APP_ENV';
        putenv('SYMFONY_DOTENV_VARS=APP_ENV');

        $_ENV['APP_DEBUG'] = '1';
        $_SERVER['APP_DEBUG'] = '1';
        putenv('APP_DEBUG=1');
        unset($_ENV['DATABASE_URL']);
        unset($_SERVER['DATABASE_URL']);
        putenv('DATABASE_URL');

        $dotenv = (new Dotenv())->usePutenv();
        $dotenv->populate(['APP_DEBUG' => '0', 'DATABASE_URL' => 'mysql://root@localhost/db']);
        $dotenv->populate(['DATABASE_URL' => 'sqlite:///somedb.sqlite']);

        $this->assertSame('APP_ENV,DATABASE_URL', getenv('SYMFONY_DOTENV_VARS'));
    }

    public function testOverridingEnvVarsWithNamesMemorizedInSpecialVar()
    {
        putenv('SYMFONY_DOTENV_VARS='.$_SERVER['SYMFONY_DOTENV_VARS'] = 'FOO,BAR,BAZ');

        putenv('FOO=foo');
        putenv('BAR=bar');
        putenv('BAZ=baz');
        putenv('DOCUMENT_ROOT=/var/www');

        $dotenv = (new Dotenv())->usePutenv();
        $dotenv->populate(['FOO' => 'foo1', 'BAR' => 'bar1', 'BAZ' => 'baz1', 'DOCUMENT_ROOT' => '/boot']);

        $this->assertSame('foo1', getenv('FOO'));
        $this->assertSame('bar1', getenv('BAR'));
        $this->assertSame('baz1', getenv('BAZ'));
        $this->assertSame('/var/www', getenv('DOCUMENT_ROOT'));
    }

    public function testGetVariablesValueFromEnvFirst()
    {
        $_ENV['APP_ENV'] = 'prod';
        $dotenv = new Dotenv();

        $test = "APP_ENV=dev\nTEST1=foo1_\${APP_ENV}";
        $values = $dotenv->parse($test);
        $this->assertSame('foo1_prod', $values['TEST1']);

        if ('\\' !== \DIRECTORY_SEPARATOR) {
            $test = "APP_ENV=dev\nTEST2=foo2_\$(php -r 'echo \$_SERVER[\"APP_ENV\"];')";
            $values = $dotenv->parse($test);
            $this->assertSame('foo2_prod', $values['TEST2']);
        }
    }

    public function testGetVariablesValueFromGetenv()
    {
        putenv('Foo=Bar');

        $dotenv = new Dotenv();

        try {
            $values = $dotenv->parse('Foo=${Foo}');
            $this->assertSame('Bar', $values['Foo']);
        } finally {
            putenv('Foo');
        }
    }

    public function testNoDeprecationWarning()
    {
        $dotenv = new Dotenv();
        $this->assertInstanceOf(Dotenv::class, $dotenv);
    }

    public function testDoNotUsePutenv()
    {
        $dotenv = new Dotenv();
        $dotenv->populate(['TEST_USE_PUTENV' => 'no']);

        $this->assertSame('no', $_SERVER['TEST_USE_PUTENV']);
        $this->assertSame('no', $_ENV['TEST_USE_PUTENV']);
        $this->assertFalse(getenv('TEST_USE_PUTENV'));
    }

    public function testSERVERVarsDuplicationInENV()
    {
        unset($_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['SYMFONY_DOTENV_VARS'], $_ENV['FOO']);
        $_SERVER['FOO'] = 'CCC';

        (new Dotenv())->populate(['FOO' => 'BAR']);

        $this->assertSame('CCC', $_ENV['FOO']);
    }

    public function testBootEnv()
    {
        $resetContext = static function (): void {
            unset($_SERVER['SYMFONY_DOTENV_VARS'], $_ENV['SYMFONY_DOTENV_VARS']);
            unset($_SERVER['TEST_APP_ENV'], $_ENV['TEST_APP_ENV']);
            unset($_SERVER['TEST_APP_DEBUG'], $_ENV['TEST_APP_DEBUG']);
            unset($_SERVER['FOO'], $_ENV['FOO']);

            $_ENV['EXISTING_KEY'] = $_SERVER['EXISTING_KEY'] = 'EXISTING_VALUE';
        };

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');

        file_put_contents($path, "FOO=BAR\nEXISTING_KEY=NEW_VALUE");
        $resetContext();
        (new Dotenv('TEST_APP_ENV', 'TEST_APP_DEBUG'))->bootEnv($path);
        $this->assertSame('BAR', $_SERVER['FOO']);
        $this->assertSame('EXISTING_VALUE', $_SERVER['EXISTING_KEY']);

        $resetContext();
        (new Dotenv('TEST_APP_ENV', 'TEST_APP_DEBUG'))->bootEnv($path, 'dev', ['test'], true);
        $this->assertSame('BAR', $_SERVER['FOO']);
        $this->assertSame('NEW_VALUE', $_SERVER['EXISTING_KEY']);
        unlink($path);

        file_put_contents($path.'.local.php', '<?php return ["TEST_APP_ENV" => "dev", "FOO" => "BAR", "EXISTING_KEY" => "localphpNEW_VALUE"];');
        $resetContext();
        (new Dotenv('TEST_APP_ENV', 'TEST_APP_DEBUG'))->bootEnv($path);
        $this->assertSame('BAR', $_SERVER['FOO']);
        $this->assertSame('1', $_SERVER['TEST_APP_DEBUG']);
        $this->assertSame('EXISTING_VALUE', $_SERVER['EXISTING_KEY']);

        $resetContext();
        (new Dotenv('TEST_APP_ENV', 'TEST_APP_DEBUG'))->bootEnv($path, 'dev', ['test'], true);
        $this->assertSame('BAR', $_SERVER['FOO']);
        $this->assertSame('1', $_SERVER['TEST_APP_DEBUG']);
        $this->assertSame('localphpNEW_VALUE', $_SERVER['EXISTING_KEY']);

        $resetContext();
        $_SERVER['TEST_APP_ENV'] = 'ccc';
        (new Dotenv('TEST_APP_ENV', 'TEST_APP_DEBUG'))->bootEnv($path, 'dev', ['test'], true);
        $this->assertSame('BAR', $_SERVER['FOO']);
        $this->assertSame('1', $_SERVER['TEST_APP_DEBUG']);
        $this->assertSame('localphpNEW_VALUE', $_SERVER['EXISTING_KEY']);
        unlink($path.'.local.php');

        $resetContext();
        rmdir($tmpdir);
    }

    #[DataProvider('provideBootEnvHttpVars')]
    public function testBootEnvDoesNotCopyHttpVarsToServer(string $dotenvFile, string $localPhpFile)
    {
        unset($_SERVER['SYMFONY_DOTENV_VARS'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['TEST_APP_ENV'], $_ENV['TEST_APP_ENV'], $_SERVER['TEST_APP_DEBUG'], $_ENV['TEST_APP_DEBUG']);
        unset($_SERVER['HTTP_DOTENV_BOOT'], $_ENV['HTTP_DOTENV_BOOT']);

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');
        file_put_contents($path, $dotenvFile);
        if ($localPhpFile) {
            file_put_contents($path.'.local.php', $localPhpFile);
        }

        try {
            (new Dotenv('TEST_APP_ENV', 'TEST_APP_DEBUG'))->bootEnv($path);

            $this->assertSame('dotenv', $_ENV['HTTP_DOTENV_BOOT']);
            $this->assertContains('HTTP_DOTENV_BOOT', explode(',', $_ENV['SYMFONY_DOTENV_VARS']));
            $this->assertArrayNotHasKey('HTTP_DOTENV_BOOT', $_SERVER);
            $this->assertSame('dev', $_SERVER['TEST_APP_ENV']);
        } finally {
            @unlink($path.'.local.php');
            unlink($path);
            unset($_SERVER['SYMFONY_DOTENV_VARS'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['TEST_APP_ENV'], $_ENV['TEST_APP_ENV'], $_SERVER['TEST_APP_DEBUG'], $_ENV['TEST_APP_DEBUG']);
            unset($_SERVER['HTTP_DOTENV_BOOT'], $_ENV['HTTP_DOTENV_BOOT']);
        }
    }

    public static function provideBootEnvHttpVars(): iterable
    {
        yield '.env' => ['HTTP_DOTENV_BOOT=dotenv', ''];
        yield '.env.local.php' => ['', '<?php return ["TEST_APP_ENV" => "dev", "HTTP_DOTENV_BOOT" => "dotenv"];'];
    }

    public function testSelfReferencingHttpVarIsNotCopiedToServer()
    {
        unset($_SERVER['SYMFONY_DOTENV_VARS'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['TEST_APP_ENV'], $_ENV['TEST_APP_ENV']);
        unset($_SERVER['HTTP_DOTENV_SELF'], $_ENV['HTTP_DOTENV_SELF']);

        @mkdir($tmpdir = sys_get_temp_dir().'/dotenv');
        $path = tempnam($tmpdir, 'sf-');
        file_put_contents($path, 'HTTP_DOTENV_SELF=dotenv');
        file_put_contents($path.'.local', 'HTTP_DOTENV_SELF=${HTTP_DOTENV_SELF:-default}');

        try {
            (new Dotenv('TEST_APP_ENV'))->loadEnv($path);

            $this->assertSame('dotenv', $_ENV['HTTP_DOTENV_SELF']);
            $this->assertArrayNotHasKey('HTTP_DOTENV_SELF', $_SERVER);
        } finally {
            unlink($path.'.local');
            unlink($path);
            unset($_SERVER['SYMFONY_DOTENV_VARS'], $_ENV['SYMFONY_DOTENV_VARS'], $_SERVER['TEST_APP_ENV'], $_ENV['TEST_APP_ENV']);
            unset($_SERVER['HTTP_DOTENV_SELF'], $_ENV['HTTP_DOTENV_SELF']);
        }
    }

    public function testExceptionWithBom()
    {
        $dotenv = new Dotenv();

        $this->expectException(FormatException::class);
        $this->expectExceptionMessage('Loading files starting with a byte-order-mark (BOM) is not supported.');

        $dotenv->load(__DIR__.'/fixtures/file_with_bom');
    }
}
