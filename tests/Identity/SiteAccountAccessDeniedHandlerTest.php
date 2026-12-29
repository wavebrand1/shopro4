<?php

declare(strict_types=1);

namespace App\Tests\Identity;

use App\Identity\Domain\Entity\SiteUser;
use App\Identity\Presentation\Http\SiteAccountAccessDeniedHandler;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class SiteAccountAccessDeniedHandlerTest extends TestCase
{
    public function testAdministratorSessionIsSentToCustomerLoginAndReturnsToWishlist(): void
    {
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('admin', null, ['ROLE_ADMIN']), 'frontend', ['ROLE_ADMIN']));
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $route): string => $route === 'site_login' ? '/login' : '/account/wishlists');
        $request = Request::create('https://shop.example/account/wishlists');
        $request->setSession(new Session(new MockArraySessionStorage()));

        $response = (new SiteAccountAccessDeniedHandler($tokens, $urls))->handle($request, new AccessDeniedException());

        self::assertSame(303, $response?->getStatusCode());
        self::assertSame('/login', $response?->headers->get('Location'));
        self::assertSame('https://shop.example/account/wishlists', $request->getSession()->get('_security.frontend.target_path'));
    }

    public function testCustomerAccessDeniedStillProducesARealDenial(): void
    {
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken(new SiteUser('client@example.com'), 'frontend', ['ROLE_SITE_USER']));
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $request = Request::create('https://shop.example/account/wishlists');

        self::assertNull((new SiteAccountAccessDeniedHandler($tokens, $urls))->handle($request, new AccessDeniedException()));
    }
}
