<?php

declare(strict_types=1);

namespace App\Cms\Presentation\Http;

use App\Cms\Application\PageAccess;
use App\Cms\Infrastructure\Persistence\Doctrine\PageRepository;
use App\Identity\Domain\Entity\SiteUser;
use App\Language\Application\LocalizedPageUrlGenerator;
use App\Language\Domain\Entity\Language;
use App\Settings\Application\SettingsProvider;
use App\Theme\Application\ThemeRegistry;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

#[\App\Module\Application\RequiresModule('cms')]
final class HomeController extends AbstractController
{
    #[Route('/', name: 'app_home', methods: ['GET'])]
    public function __invoke(PageRepository $pages, Request $request, LocalizedPageUrlGenerator $localizedUrls, PageAccess $access, SettingsProvider $settings, ThemeRegistry $themes, Environment $twig): Response
    {
        $themeHome = $this->themeHomeTemplate($settings, $themes, $twig);
        if (null !== ($page = $pages->findPublishedHomePage()) && !$page->isAdminOnly()) {
            $user = $this->getUser();
            $siteUser = $user instanceof SiteUser ? $user : null;
            if (!$access->isAllowed($page, $siteUser)) {
                if ($siteUser === null) {
                    $request->getSession()->set('_security.frontend.target_path', $request->getUri());
                    return $this->redirectToRoute('site_login');
                }
                throw $this->createAccessDeniedException();
            }
            $language=$request->attributes->get('_shopro_language');
            if($language instanceof Language&&!$language->isDefaultLanguage()){
                $localizedUrl=$localizedUrls->page($page,$language);
                if($localizedUrl!==$this->generateUrl('app_home'))return $this->redirect($localizedUrl);
            }
            $response = $this->render($themeHome ?? 'cms/page/show.html.twig', [
                'page' => $page,
                'source_page' => $page,
                'alternates' => $pages->findPublishedActiveTranslations($page),
            ]);
            $response->headers->set('Cache-Control', 'no-cache, private, must-revalidate');
            return $response;
        }
        return $this->render($themeHome ?? 'cms/home.html.twig');
    }

    private function themeHomeTemplate(SettingsProvider $settings, ThemeRegistry $themes, Environment $twig): ?string
    {
        $layout = $themes->get((string) $settings->get('theme', 'modernize'))?->frontLayoutTemplate;
        if ($layout === null || !str_starts_with($layout, '@')) return null;
        $candidate = explode('/', $layout, 2)[0].'/home.html.twig';
        return $twig->getLoader()->exists($candidate) ? $candidate : null;
    }
}
