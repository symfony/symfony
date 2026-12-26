<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Component\Mime\Tests\Crypto;

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Crypto\SMimeSigner;

#[RequiresPhpExtension('openssl')]
class SensitiveParameterTest extends TestCase
{
    public function testSignerSecretsAreRedactedFromStackTraces()
    {
        $trace = $this->traceOf(static fn () => new DkimSigner('dkim-private-key-secret', 'example.org', 'sf', [], 'dkim-passphrase-secret'));
        $this->assertSecretsAreRedacted(['dkim-private-key-secret', 'dkim-passphrase-secret'], 2, $trace);

        $trace = $this->traceOf(static fn () => new SMimeSigner('missing-certificate.crt', 'missing-key.key', 'smime-passphrase-secret'));
        $this->assertSecretsAreRedacted(['smime-passphrase-secret'], 1, $trace);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function traceOf(\Closure $call): array
    {
        $ignoreArguments = (string) \ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');

        try {
            $call();
        } catch (\Throwable $e) {
            return $e->getTrace();
        } finally {
            ini_set('zend.exception_ignore_args', $ignoreArguments);
        }

        self::fail('The constructor was expected to throw.');
    }

    private function assertSecretsAreRedacted(array $secrets, int $expectedRedactions, array $trace): void
    {
        $redactions = 0;

        foreach ($trace as $frame) {
            foreach ($frame['args'] ?? [] as $argument) {
                if ($argument instanceof \SensitiveParameterValue) {
                    ++$redactions;
                }

                foreach ($secrets as $secret) {
                    self::assertNotSame($secret, $argument, \sprintf('A secret appears in clear in the arguments of %s().', $frame['function']));
                }
            }
        }

        self::assertGreaterThanOrEqual($expectedRedactions, $redactions, 'The secret arguments were not redacted.');
    }
}
