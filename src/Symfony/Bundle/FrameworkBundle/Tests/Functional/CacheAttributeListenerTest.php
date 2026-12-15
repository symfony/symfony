<?php

/*
 * This file is part of the Symfony package.
 *
 * (c) Fabien Potencier <fabien@symfony.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Symfony\Bundle\FrameworkBundle\Tests\Functional;

use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Cache;
use Symfony\Component\HttpKernel\Controller\ValueResolverInterface;
use Symfony\Component\HttpKernel\ControllerMetadata\ArgumentMetadata;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class CacheAttributeListenerTest extends AbstractWebTestCase
{
    #[TestWith(['/'])]
    #[TestWith(['/cache-first'])]
    public function testAnonymousUserWithEtag(string $uri)
    {
        $client = self::createClient(['test_case' => 'CacheAttributeListener']);

        $client->request('GET', $uri, [], [], ['HTTP_IF_NONE_MATCH' => \sprintf('"%s"', hash('sha256', '12345'))]);

        self::assertTrue($client->getResponse()->isRedirect('http://localhost/login'));
        self::assertFalse($client->getResponse()->headers->has('ETag'));
    }

    #[TestWith(['/'])]
    #[TestWith(['/cache-first'])]
    public function testAnonymousUserWithoutEtag(string $uri)
    {
        $client = self::createClient(['test_case' => 'CacheAttributeListener']);

        $client->request('GET', $uri);

        self::assertTrue($client->getResponse()->isRedirect('http://localhost/login'));
        self::assertFalse($client->getResponse()->headers->has('ETag'));
    }

    #[TestWith(['/'])]
    #[TestWith(['/cache-first'])]
    public function testLoggedInUserWithEtag(string $uri)
    {
        $client = self::createClient(['test_case' => 'CacheAttributeListener']);

        $client->loginUser(new InMemoryUser('the-username', 'the-password', ['ROLE_USER']));
        $client->request('GET', $uri, [], [], ['HTTP_IF_NONE_MATCH' => \sprintf('"%s"', hash('sha256', '12345'))]);

        $response = $client->getResponse();

        self::assertSame(304, $response->getStatusCode());
        self::assertSame('', $response->getContent());
    }

    #[TestWith(['/'])]
    #[TestWith(['/cache-first'])]
    public function testLoggedInUserWithoutEtag(string $uri)
    {
        $client = self::createClient(['test_case' => 'CacheAttributeListener']);

        $client->loginUser(new InMemoryUser('the-username', 'the-password', ['ROLE_USER']));
        $client->request('GET', $uri);

        $response = $client->getResponse();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Hi there!', $response->getContent());
    }

    public function testWarmUpCompilesTheExpressionsOfControllerAttributes()
    {
        $kernel = self::bootKernel(['test_case' => 'CacheAttributeListener']);

        self::getContainer()->get('expression_language.cache_warmer')->warmUp($kernel->getCacheDir(), $kernel->getBuildDir());

        self::assertSame(['post.getEtag()'], array_keys(require $kernel->getBuildDir().'/expression_language/controller.expression_language.php'));
    }

    public function testLintExpressions()
    {
        $kernel = self::bootKernel(['test_case' => 'CacheAttributeListener']);
        $tester = new CommandTester((new Application($kernel))->find('lint:expressions'));

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('All 1 expressions are valid.', $tester->getDisplay());
    }
}

class TestEntityValueResolver implements ValueResolverInterface
{
    public function resolve(Request $request, ArgumentMetadata $argument): iterable
    {
        return Post::class === $argument->getType() ? [new Post()] : [];
    }
}

class Post
{
    public function getId(): int
    {
        return 1;
    }

    public function getEtag(): string
    {
        return '12345';
    }
}

class WithAttributesController
{
    #[IsGranted('ROLE_USER')]
    #[Cache(etag: 'post.getEtag()')]
    public function __invoke(Post $post): Response
    {
        return new Response('Hi there!');
    }
}

class WithCacheAttributeFirstController
{
    #[Cache(etag: 'post.getEtag()')]
    #[IsGranted('ROLE_USER')]
    public function __invoke(Post $post): Response
    {
        return new Response('Hi there!');
    }
}
