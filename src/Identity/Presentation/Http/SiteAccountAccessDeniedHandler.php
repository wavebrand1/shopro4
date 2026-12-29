<?php

declare(strict_types=1);

namespace App\Identity\Presentation\Http;

use App\Identity\Domain\Entity\SiteUser;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;

final class SiteAccountAccessDeniedHandler implements AccessDeniedHandlerInterface
{
    public function __construct(
        private readonly TokenStorageInterface $tokens,
        private readonly UrlGeneratorInterface $urls,
    ) {}

    public function handle(Request $request, AccessDeniedException $accessDeniedException): ?Response
    {
        $user = $this->tokens->getToken()?->getUser();
        if (!preg_match('#^/account(?:/|$)#', $request->getPathInfo()) || !$user instanceof UserInterface || $user instanceof SiteUser) {
            return null;
        }

        $target = $request->isMethod('GET') ? $request->getUri() : $this->urls->generate('shop_customer_wishlists');
        $request->getSession()->set('_security.frontend.target_path', $target);

        return new RedirectResponse($this->urls->generate('site_login'), Response::HTTP_SEE_OTHER);
    }
}
