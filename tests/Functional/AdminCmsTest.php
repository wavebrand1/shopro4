<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Cms\Domain\Entity\MenuItem;
use App\Audit\Domain\Entity\AuditLog;
use App\Cms\Domain\Entity\MenuItemTranslation;
use App\Cms\Domain\Entity\PageTranslation;
use App\Cms\Domain\Entity\Page;
use App\Cms\Domain\Entity\UrlRedirect;
use App\Cms\Domain\Entity\PageRevision;
use App\Cms\Application\PageRevisionManager;
use App\Cms\Application\PageBuilder\PageBuilderComponentRegistry;
use App\Cms\Application\PublicSlugRegistry;
use App\Cms\Application\UrlRedirectManager;
use App\Cms\Infrastructure\Persistence\Doctrine\MenuItemRepository;
use App\Cms\Infrastructure\Persistence\Doctrine\PageRepository;
use App\Identity\Domain\Entity\AdminUser;
use App\Identity\Domain\Entity\Membership;
use App\Identity\Domain\Entity\SiteUser;
use App\Identity\Application\PasswordResetManager;
use App\Identity\Application\SitePasswordResetManager;
use App\Identity\Infrastructure\Persistence\Doctrine\AdminUserRepository;
use App\Newsletter\Application\UnsubscribeToken;
use App\Newsletter\Application\Message\SendNewsletterDelivery;
use App\Newsletter\Application\MessageHandler\SendNewsletterDeliveryHandler;
use App\Newsletter\Domain\Entity\NewsletterCampaign;
use App\Newsletter\Domain\Entity\NewsletterDelivery;
use App\Newsletter\Infrastructure\Module\NewsletterActivityProbe;
use App\Module\Domain\Entity\InstalledModule;
use App\Module\Application\ModuleAvailability;
use App\Module\Application\ModuleRegistry;
use App\Module\Infrastructure\Persistence\Doctrine\InstalledModuleRepository;
use App\Language\Domain\Entity\Language;
use App\Settings\Infrastructure\Persistence\Doctrine\SystemSettingsRepository;
use App\Settings\Domain\Entity\SystemSettings;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class AdminCmsTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $this->entityManager->getConfiguration()->setUseSchemaEditorApi(true);
        $schemaTool = new SchemaTool($this->entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
        $this->entityManager->getConnection()->executeStatement("CREATE TABLE IF NOT EXISTS public_slug (id INTEGER PRIMARY KEY AUTOINCREMENT, locale VARCHAR(10) NOT NULL DEFAULT '', slug VARCHAR(180) NOT NULL, owner_type VARCHAR(80) NOT NULL, owner_id INTEGER NOT NULL, UNIQUE(locale, slug), UNIQUE(owner_type, owner_id, locale))");

        // The broad CMS functional suite exercises the complete application.
        // Optional modules are therefore explicitly enabled in this fixture,
        // while production synchronization keeps their real installation state.
        $definitions = [];
        foreach (self::getContainer()->get(ModuleRegistry::class)->all() as $definition) {
            $definitions[$definition->code()] = [
                'version' => $definition->version(),
                'enabledByDefault' => true,
            ];
        }
        self::getContainer()->get(InstalledModuleRepository::class)->synchronizeAll($definitions);
    }

    public function testAdministratorCanPreviewPublicHomeDuringMaintenance(): void
    {
        $home = new Page();
        $home->setTitle('Publiczna strona główna');
        $home->setSlug('publiczna-strona-glowna');
        $home->setPublished(true);
        $home->setHomePage(true);
        $admin = new AdminUser('maintenance-admin@example.test');
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $admin->setPassword($hasher->hashPassword($admin, 'maintenance-preview-password'));
        $siteUser = new SiteUser('maintenance-client@example.test', 'maintenance-client');
        $this->entityManager->persist($home);
        $this->entityManager->persist($admin);
        $this->entityManager->persist($siteUser);
        $this->entityManager->flush();

        $settingsRepository = self::getContainer()->get(SystemSettingsRepository::class);
        $settings = $settingsRepository->get();
        $configuration = $settings->getConfiguration();
        $configuration['maintenance'] = true;
        $settings->setConfiguration($configuration);
        $settingsRepository->save($settings);

        $this->client->request('GET', '/');
        self::assertResponseStatusCodeSame(503);

        $this->client->request('GET', '/admin/login');
        $this->client->submitForm('Zaloguj się', [
            '_username' => 'maintenance-admin@example.test',
            '_password' => 'maintenance-preview-password',
        ]);
        self::assertResponseRedirects('/admin');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('body.maintenance-page');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->client->loginUser($siteUser, 'shopro_user');
        $this->client->request('GET', '/');
        self::assertResponseStatusCodeSame(503);
    }

    public function testAdministratorCanLogInAndPublishPage(): void
    {
        $user = new AdminUser('admin@example.test');
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPassword($hasher->hashPassword($user, 'very-secure-password'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/admin/login');
        self::assertResponseHasHeader('Cache-Control');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->client->followRedirect();
        $this->client->submitForm('Zaloguj się', [
            '_username' => 'admin@example.test',
            '_password' => 'very-secure-password',
            '_remember_me' => '1',
        ]);
        self::assertResponseRedirects('/admin');
        self::assertNotNull($this->client->getCookieJar()->get('SHOPRO_ADMIN_REMEMBER', '/admin'));

        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Dzień dobry');
        self::assertSelectorCount(3, '.modern-nav-group');
        self::assertSelectorExists('.modern-nav-group summary');
        self::assertSelectorExists('.modern-nav-group a[href="/admin/site-users"]');
        self::assertSelectorExists('.modern-nav-group a[href="/admin/users"]');
        self::assertSelectorExists('.modern-nav-group a[href="/admin/memberships"]');
        $loggedInUser = self::getContainer()->get(AdminUserRepository::class)->find($user->getId());
        self::assertNotNull($loggedInUser?->getLastLoginAt());
        self::assertCount(1, $this->entityManager->getRepository(AuditLog::class)->findBy(['action' => 'login_success']));

        $this->client->request('GET', '/admin/pages/new');
        self::assertSelectorNotExists('.modern-nav a[href="/admin/pages/new"]');
        $this->client->submitForm('Zapisz podstronę', [
            'page[title]' => 'O nas',
            'page[slug]' => '',
            'page[content]' => '',
            'page[builderData]' => '[{"id":"section","type":"layout_section","data":{"container":"grid","widths":[100],"columns":[[{"id":"text","type":"rich_text","data":{"content":"<p>Pierwsza treść Shopro 4.0.</p><script>alert(1)</script>"}}]]}}]',
            'page[published]' => true,
        ]);
        self::assertResponseRedirects('/admin/pages');

        $this->client->request('GET', '/o-nas');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.public-article__body', 'Pierwsza treść Shopro 4.0.');
        self::assertStringNotContainsString('<script>alert(1)</script>', (string) $this->client->getResponse()->getContent());

        $page = self::getContainer()->get(PageRepository::class)->findPublishedBySlug('o-nas');
        self::assertNotNull($page);

        $this->client->request('GET', '/admin/pages?q=O%20nas&status=published');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.admin-list-filters input[name="q"][value="O nas"]');
        self::assertSelectorExists('.admin-list-filters option[value="published"][selected]');
        self::assertSelectorTextContains('.admin-table tbody', 'O nas');

        $this->client->request('GET', '/admin/pages?q=nieistniejaca');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.admin-table tbody', 'Nie znaleziono podstron spełniających kryteria');

        $this->client->request('GET', '/admin/pages');
        self::assertSelectorExists('[data-page-select][value="'.$page->getId().'"]');
        self::assertSelectorExists('[data-page-select-all]');
        $bulkToken = (string) $this->client->getCrawler()->filter('#page-bulk-form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/pages/bulk', ['_token' => $bulkToken, 'bulk_action' => 'draft', 'pages' => [$page->getId()]]);
        self::assertResponseRedirects('/admin/pages');
        $page = self::getContainer()->get(PageRepository::class)->find($page->getId());
        self::assertFalse($page?->isPublished());

        $this->client->request('GET', '/admin/pages');
        $bulkToken = (string) $this->client->getCrawler()->filter('#page-bulk-form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/pages/bulk', ['_token' => $bulkToken, 'bulk_action' => 'publish', 'pages' => [$page?->getId()]]);
        self::assertResponseRedirects('/admin/pages');
        $page = self::getContainer()->get(PageRepository::class)->find($page?->getId());
        self::assertTrue($page?->isPubliclyAvailable());

        $editPage = $this->client->request('GET', '/admin/pages/'.$page->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('textarea[name="page[caption]"]');
        self::assertSelectorExists('input[name="page[homePage]"]');
        self::assertSelectorExists('textarea[name="page[javascript]"]');
        self::assertSelectorExists('[data-component-builder]');
        self::assertSelectorExists('[data-add-component="image"]');
        $builderComponents = self::getContainer()->get(PageBuilderComponentRegistry::class);
        self::assertTrue($builderComponents->isRenderableEnabled('rich_text'));
        self::assertTrue($builderComponents->isRenderableEnabled('layout_section'));
        self::assertFalse($builderComponents->isRenderableEnabled('homepage'));
        self::assertFalse($builderComponents->isRenderableEnabled('unknown_component'));
        self::assertSelectorExists('input[name="page[editorMode]"]');
        self::assertSelectorExists('input[name="page[builderData]"]');
        self::assertSelectorExists('input[name="page[builderCss]"]');
        self::assertSelectorExists('.ui-field input[name="page[title]"]');
        self::assertSelectorExists('.ui-choice input[name="page[published]"]');
        self::assertSelectorExists('input[name="page[publishAt]"][type="datetime-local"]');
        self::assertSelectorExists('input[name="page[unpublishAt]"][type="datetime-local"]');
        self::assertSelectorExists('button[data-preview-submit][formtarget="_blank"]');

        $previewForm = $editPage->filter('button[data-preview-submit]')->form();
        $previewForm['page[title]'] = 'Niezapisany podgląd';
        $previewForm['page[builderData]'] = '[{"id":"preview","type":"layout_section","data":{"container":"grid","widths":[100],"columns":[[{"id":"preview-text","type":"rich_text","data":{"content":"<p>Treść tylko w podglądzie.</p><script>alert(1)</script>"}}]]}}]';
        $this->client->submit($previewForm);
        self::assertResponseRedirects();
        $previewUrl = (string) $this->client->getResponse()->headers->get('Location');
        self::assertMatchesRegularExpression('#^/admin/pages/preview/[a-f0-9]{32}$#', $previewUrl);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
        self::assertSelectorTextContains('.page-preview-banner', 'Tryb podglądu');
        self::assertSelectorTextContains('.public-article__body', 'Treść tylko w podglądzie.');
        self::assertStringNotContainsString('<script>alert(1)</script>', (string) $this->client->getResponse()->getContent());
        self::assertSame('O nas', self::getContainer()->get(PageRepository::class)->find($page->getId())?->getTitle());
        $this->client->request('GET', $previewUrl);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.page-preview-banner', 'Tryb podglądu');

        $this->client->request('GET', '/admin/pages/'.$page->getId().'/edit');

        $this->client->submitForm('Zapisz i kontynuuj edycję', [
            'page[title]' => 'O nas — edycja',
        ]);
        self::assertResponseRedirects('/admin/pages/'.$page->getId().'/edit');

        $page = self::getContainer()->get(PageRepository::class)->find($page->getId());
        self::assertNotNull($page);
        $uploadsDirectory = dirname(__DIR__, 2).'/public/uploads';
        if (!is_dir($uploadsDirectory)) mkdir($uploadsDirectory, 0775, true);
        $testImage = $uploadsDirectory.'/test image.svg';
        $testVariant = $uploadsDirectory.'/test image.320.webp';
        file_put_contents($testImage, '<svg xmlns="http://www.w3.org/2000/svg" width="32" height="18"><rect width="32" height="18" fill="#5d87ff"/></svg>');
        file_put_contents($testVariant, 'responsive-test-variant');
        $page->setEditorMode('components');
        $page->setBuilderData(json_encode([[
            'id' => 'hero-test',
            'type' => 'hero',
            'data' => [
                'badge' => 'Komponent testowy',
                'heading' => 'Strona z komponentów',
                'highlight' => 'działa poprawnie',
                'text' => 'Kontrolowana treść strony.',
                'primaryLabel' => 'Niebezpieczny link',
                'primaryUrl' => '//evil.example/path',
                'secondaryLabel' => 'Bezpieczny link',
                'secondaryUrl' => '#bezpieczny-cel',
            ],
        ], [
            'id' => 'image-section-test',
            'type' => 'layout_section',
            'data' => [
                'container' => 'grid',
                'widths' => [70, 30],
                'columns' => [[], [[
                    'id' => 'image-test',
                    'type' => 'image',
                    'data' => [
                        'src' => '/uploads/test%20image.svg',
                        'alt' => 'Alternatywny opis',
                        'caption' => 'Podpis obrazu testowego',
                        'ratio' => '16/9',
                        'fit' => 'cover',
                        'loading' => 'lazy',
                    ],
                ]]],
            ],
        ]], JSON_THROW_ON_ERROR));
        self::getContainer()->get(PageRepository::class)->save($page);
        $this->client->request('GET', '/o-nas');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.site-hero h1', 'działa poprawnie');
        self::assertSelectorNotExists('.site-hero__actions a[href="//evil.example/path"]');
        self::assertSelectorExists('.site-hero__actions a[href="#bezpieczny-cel"]');
        self::assertSelectorTextContains('.builder-image figcaption', 'Podpis obrazu testowego');
        self::assertSelectorExists('.builder-image img[src="/uploads/test%20image.svg"][alt="Alternatywny opis"]');
        self::assertSelectorExists('.builder-image source[srcset="/uploads/test%20image.320.webp 320w"][sizes="(max-width: 760px) calc(100vw - 30px), (max-width: 1220px) 30vw, 354px"]');
        unlink($testImage);
        unlink($testVariant);

        $page = self::getContainer()->get(PageRepository::class)->find($page->getId());
        self::assertNotNull($page);
        $page->setHomePage(true);
        self::getContainer()->get(PageRepository::class)->save($page);
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('link[rel="alternate"][hreflang="x-default"]');
        self::assertSelectorExists('link[rel="canonical"][href="http://localhost/"]');
        self::assertSelectorExists('meta[property="og:title"][content="O nas — edycja"]');
        self::assertSelectorExists('meta[property="og:url"][content="http://localhost/"]');
        self::assertSelectorExists('meta[name="twitter:card"][content="summary"]');
        self::assertSelectorExists('script[type="application/ld+json"]');
        self::assertStringContainsString('"@type":"WebPage"', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/sitemap.xml');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/xml');
        $sitemapCacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $sitemapCacheControl);
        self::assertStringContainsString('must-revalidate', $sitemapCacheControl);
        self::assertStringContainsString('<loc>http://localhost/</loc>', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('/admin', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/robots.txt');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/plain; charset=UTF-8');
        $robotsCacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $robotsCacheControl);
        self::assertStringContainsString('must-revalidate', $robotsCacheControl);
        self::assertStringContainsString("Disallow: /admin", (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('Sitemap: http://localhost/sitemap.xml', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/admin/pages');
        self::assertSelectorExists('form[action="/admin/pages/'.$page->getId().'/duplicate"]');

        $this->client->request('GET', '/admin/menu/new');
        $this->client->submitForm('Zapisz pozycję', [
            'menu_item[name]' => 'O nas',
            'menu_item[caption]' => 'Poznaj naszą firmę',
            'menu_item[contentType]' => 'page',
            'menu_item[page]' => (string) $page->getId(),
            'menu_item[target]' => '_self',
            'menu_item[place]' => 1,
            'menu_item[active]' => true,
        ]);
        self::assertResponseRedirects('/admin/menu');

        $this->client->request('GET', '/admin/menu/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="menu_item[parent]"] option');
        self::assertSelectorExists('select[name="menu_item[place]"] option[value="2"]');
        self::assertSelectorExists('select[name="menu_item[place]"] option[value="3"]');
        self::assertSelectorNotExists('input[name="menu_item[position]"]');

        $menuPage = $this->client->request('GET', '/admin/menu');
        self::assertSelectorExists('[data-menu-sort-group] [data-menu-row]');
        self::assertSelectorExists('[data-menu-sort-group][data-menu-place="2"]');
        self::assertSelectorExists('[data-menu-sort-group][data-menu-place="3"]');
        self::assertSelectorExists('[data-menu-sort][data-move-url="/admin/menu/move"]');
        self::assertSelectorExists('[data-menu-nest-target]');
        $sortContainer = $menuPage->filter('[data-menu-sort]');
        $this->client->request('POST', '/admin/menu/reorder', [
            '_token' => $sortContainer->attr('data-reorder-token'),
            'items' => [(string) $menuPage->filter('[data-menu-row]')->attr('data-menu-id')],
        ]);
        self::assertResponseIsSuccessful();

        $menuRepository = self::getContainer()->get(MenuItemRepository::class);
        $headerItem = $menuRepository->findOneBy(['name' => 'O nas']);
        self::assertNotNull($headerItem);
        $headerParent = new MenuItem();
        $headerParent->setName('Firma');
        $headerParent->setContentType(MenuItem::TYPE_PLACEHOLDER);
        $headerParent->setPlace(MenuItem::PLACE_HEADER);
        $headerParent->setPosition(10);
        $menuRepository->save($headerParent);
        $headerItem->setParent($headerParent);
        $headerItem->setPosition(10);
        $menuRepository->save($headerItem);

        $footerParent = new MenuItem();
        $footerParent->setName('Informacje');
        $footerParent->setContentType(MenuItem::TYPE_PLACEHOLDER);
        $footerParent->setPlace(MenuItem::PLACE_FOOTER);
        $footerParent->setPosition(10);
        $menuRepository->save($footerParent);
        $headerItemId = (int) $headerItem->getId();
        $headerParentId = (int) $headerParent->getId();
        $footerParentId = (int) $footerParent->getId();

        $menuPage = $this->client->request('GET', '/admin/menu');
        self::assertSelectorExists('[data-menu-sort-group][data-menu-place="1"]');
        self::assertSelectorExists('[data-menu-row][data-menu-depth="1"]');
        $sortContainer = $menuPage->filter('[data-menu-sort]');
        $this->client->request('POST', '/admin/menu/move', [
            '_token' => $sortContainer->attr('data-reorder-token'),
            'item' => (string) $headerItemId,
            'parent' => (string) $footerParentId,
            'place' => MenuItem::PLACE_FOOTER,
        ]);
        self::assertResponseIsSuccessful();
        $menuRepository = self::getContainer()->get(MenuItemRepository::class);
        $movedItem = $menuRepository->find($headerItemId);
        self::assertNotNull($movedItem);
        self::assertSame($footerParentId, $movedItem->getParent()?->getId());
        self::assertSame(MenuItem::PLACE_FOOTER, $movedItem->getPlace());

        $this->client->request('POST', '/admin/menu/move', [
            '_token' => $sortContainer->attr('data-reorder-token'),
            'item' => (string) $footerParentId,
            'parent' => (string) $headerItemId,
            'place' => MenuItem::PLACE_FOOTER,
        ]);
        self::assertResponseStatusCodeSame(422);
        $menuRepository = self::getContainer()->get(MenuItemRepository::class);
        $menuRepository->move(
            $menuRepository->find($headerItemId),
            $menuRepository->find($headerParentId),
            MenuItem::PLACE_HEADER,
        );

        $page = self::getContainer()->get(PageRepository::class)->find($page->getId());
        self::assertNotNull($page);
        $polish = new Language();
        $polish->setName('Polski');
        $polish->setCode('pl');
        $polish->setDefaultLanguage(true);
        $english = new Language();
        $english->setName('English');
        $english->setCode('en');
        $translation = new PageTranslation($page, $english);
        $translation->setTitle('About us');
        $translation->setSlug('about-us');
        $translation->setBuilderData('[]');
        $translation->setPublished(false);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $managedHeaderItem = $entityManager->find(MenuItem::class, $headerItemId);
        self::assertNotNull($managedHeaderItem);
        $menuTranslation = new MenuItemTranslation($managedHeaderItem, $english);
        $menuTranslation->setName('About us');
        $menuTranslation->setCaption('Learn more about our company');
        $entityManager->persist($polish);
        $entityManager->persist($english);
        $entityManager->persist($translation);
        $entityManager->persist($menuTranslation);
        $entityManager->flush();

        $this->client->request('GET', '/admin/pages/'.$page->getId().'/translations/'.$english->getId());
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Zastosuj szablon języka głównego');
        self::assertResponseRedirects('/admin/pages/'.$page->getId().'/translations/'.$english->getId());
        $copiedTranslation = self::getContainer()->get(EntityManagerInterface::class)->getRepository(PageTranslation::class)->find($translation->getId());
        self::assertNotNull($copiedTranslation);
        self::assertSame($page->getBuilderData(), $copiedTranslation->getBuilderData());

        $this->client->request('GET', '/admin/menu/'.$headerItemId.'/translations/'.$english->getId());
        self::assertResponseIsSuccessful();
        $this->client->submitForm('Zapisz tłumaczenie', [
            'menu_item_translation[name]' => 'About our company',
        ]);
        self::assertResponseRedirects('/admin/menu/'.$headerItemId.'/translations');

        $settingsRepository = self::getContainer()->get(SystemSettingsRepository::class);
        $systemSettings = $settingsRepository->get();
        $languageConfiguration = $systemSettings->getConfiguration();
        $languageConfiguration['show_language'] = true;
        $systemSettings->setConfiguration($languageConfiguration);
        $settingsRepository->save($systemSettings);
        $publishedTranslation = self::getContainer()->get(EntityManagerInterface::class)->getRepository(PageTranslation::class)->find($translation->getId());
        self::assertNotNull($publishedTranslation);
        $publishedTranslation->setPublished(true);
        self::getContainer()->get(EntityManagerInterface::class)->flush();

        $this->client->request('GET', '/language/en?page='.$page->getId());
        self::assertResponseRedirects('/en/about-us');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.site-language-picker a.is-active[href^="/language/en"]');
        self::assertSelectorExists('.site-nav a[href="/en/about-us"]');
        self::assertSelectorTextContains('.site-nav', 'About our company');
        self::assertSelectorTextContains('.preview-title strong', 'Good morning');
        self::assertSelectorTextContains('.preview-stats', 'Published');
        self::assertSelectorTextContains('.preview-chart', 'Last 7 days');

        $this->client->request('GET', '/en/page-that-does-not-exist');
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'This page is not here');
        self::assertStringNotContainsString('The page translation does not exist or is not published.', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/language/zz');
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('h1', 'This page is not here');
        self::assertStringNotContainsString('The language does not exist.', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('html[lang="en"]');
        self::assertSelectorTextContains('.modern-page-heading h1', 'Good morning');
        self::assertSelectorTextContains('.modern-nav', 'CONTENT MANAGEMENT');
        self::assertSelectorCount(8, '.modern-module-card');
        self::assertSelectorExists('.modern-module-card[href="/admin/site-users"]');
        self::assertSelectorTextContains('.modern-dashboard-modules', 'Manage the entire system');
        self::assertSelectorExists('.admin-language-picker a[href^="/admin/language/en"]');
        self::assertSelectorNotExists('.dashboard-queue-alert');

        $this->client->request('GET', '/admin/language/en?return=%2Fadmin%2Fpages');
        self::assertResponseRedirects('/admin/pages');
        foreach (['https%3A%2F%2Fevil.example', '%2F%2Fevil.example', '%2Fadministrator', '%2Fadmin%5C%40evil.example'] as $unsafeReturn) {
            $this->client->request('GET', '/admin/language/en?return='.$unsafeReturn);
            self::assertResponseRedirects('/admin');
        }

        $this->client->request('GET', '/admin/pages');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'Pages');
        self::assertSelectorTextContains('.modern-table-card', 'Page list');

        $this->client->request('GET', '/admin/pages/'.$page->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'Edit page');
        self::assertSelectorTextContains('.component-builder__library', 'Built-in components');
        self::assertSelectorTextContains('label[for="page_access"]', 'Access');
        self::assertSelectorTextContains('select[name="page[access]"] option[value="Registered"]', 'Signed-in users');

        $this->client->request('GET', '/admin/pages/'.$page->getId().'/translations');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading', 'Language versions are linked');

        $this->client->request('GET', '/admin/pages/'.$page->getId().'/translations/'.$english->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'Translation:');
        self::assertSelectorTextContains('label[for="page_translation_published"]', 'Published translation');

        $englishMenuPage = $this->client->request('GET', '/admin/menu');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading', 'Drag items by the handle');
        self::assertSelectorTextContains('.menu-sort-table thead', 'Location');
        self::assertSelectorTextContains('.menu-group-heading', 'Header menu');
        self::assertSelectorExists('[data-menu-sort][data-saving="Saving…"]');
        self::assertSelectorExists('[data-menu-sort][data-order-saved="The menu order has been saved."]');

        $this->client->request('POST', '/admin/menu/reorder', ['_token' => 'invalid', 'items' => []]);
        self::assertResponseStatusCodeSame(403);
        self::assertStringContainsString('Invalid security token.', (string) $this->client->getResponse()->getContent());

        $this->client->request('POST', '/admin/menu/reorder', [
            '_token' => $englishMenuPage->filter('[data-menu-sort]')->attr('data-reorder-token'),
            'items' => [],
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('The menu item list is invalid.', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/admin/menu/'.$headerItemId.'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'Edit menu item');
        self::assertSelectorTextContains('select[name="menu_item[contentType]"] option[value="web"]', 'External link');

        $this->client->request('GET', '/admin/users');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'Users');
        self::assertSelectorTextContains('.admin-table thead', 'Email address');
        self::assertSelectorTextContains('.admin-table thead', 'Last login');

        $this->client->request('GET', '/admin/users/'.$user->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'Edit user');
        self::assertSelectorTextContains('label[for="admin_user_assignedRoles_0"]', 'Administrator');
        self::assertSelectorTextContains('label[for="admin_user_apiScopes_0"]', 'Read data');
        $this->client->submitForm('Save user', ['admin_user[active]' => false]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.ui-field__errors', 'You cannot deactivate the currently signed-in account.');
        self::assertTrue(self::getContainer()->get(AdminUserRepository::class)->find($user->getId())?->isActive());

        $validator = self::getContainer()->get(ValidatorInterface::class);
        $duplicateUser = new AdminUser($user->getEmail(), $user->getUsername());
        $userViolations = $validator->validate($duplicateUser);
        self::assertStringContainsString('An account with this email address already exists.', (string) $userViolations);
        self::assertStringContainsString('An account with this username already exists.', (string) $userViolations);

        $invalidPage = new \App\Cms\Domain\Entity\Page();
        $invalidPage->setTitle('Invalid URL');
        $invalidPage->setSlug('Invalid URL');
        $invalidPage->setCanonical('/relative-address');
        self::assertStringContainsString('The slug may contain lowercase letters, numbers and hyphens.', (string) $validator->validate($invalidPage));
        self::assertStringContainsString('Enter a complete canonical URL beginning with https:// or http://.', (string) $validator->validate($invalidPage));

        $reservedPage = new Page();
        $reservedPage->setTitle('System collision');
        $reservedPage->setSlug('login');
        self::assertStringContainsString('This slug is reserved by a system feature.', (string) $validator->validate($reservedPage));

        $reservedTranslation = new PageTranslation($reservedPage, new Language());
        $reservedTranslation->setSlug('search');
        self::assertStringContainsString('This slug is reserved by a system feature.', (string) $validator->validate($reservedTranslation));

        $invalidMenuItem = new MenuItem();
        $invalidMenuItem->setName('Missing page');
        $invalidMenuItem->setContentType(MenuItem::TYPE_PAGE);
        self::assertStringContainsString('Select a page for this menu item.', (string) $validator->validate($invalidMenuItem));

        $unsafeMenuItem = new MenuItem();
        $unsafeMenuItem->setName('Unsafe link'); $unsafeMenuItem->setContentType(MenuItem::TYPE_WEB); $unsafeMenuItem->setLink('javascript:alert(1)');
        self::assertStringContainsString('Enter a safe HTTPS/HTTP URL, internal path, anchor, email address, or phone number.', (string) $validator->validate($unsafeMenuItem));
        foreach (['https://example.com/path', '/contact?from=menu', '#contact', 'mailto:hello@example.com', 'tel:+48123456789'] as $safeLink) {
            $unsafeMenuItem->setLink($safeLink);
            self::assertCount(0, $validator->validate($unsafeMenuItem));
        }

        $unsafeTranslation = new MenuItemTranslation($headerItem, $english);
        $unsafeTranslation->setLink('//evil.example/path');
        self::assertStringContainsString('Enter a safe HTTPS/HTTP URL, internal path, anchor, email address, or phone number.', (string) $validator->validate($unsafeTranslation));

        $this->client->request('GET', '/admin/configuration/languages');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'Language management');
        self::assertSelectorTextContains('.admin-table thead', 'Subdomain');

        $this->client->request('GET', '/admin/configuration/languages/'.$english->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'Edit language');
        self::assertSelectorTextContains('label[for="language_decimalSeparator"]', 'Decimal separator');

        $this->client->request('GET', '/admin/configuration/languages/'.$english->getId().'/phrases');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'Translations: English');
        self::assertSelectorExists('input[placeholder="Search key or content"]');

        $this->client->request('GET', '/admin/newsletter');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading', 'delivery queue');
        self::assertSelectorTextContains('.modern-table-card + .modern-table-card', 'Delivery history');

        $this->client->request('GET', '/admin/newsletter/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'New campaign');
        self::assertSelectorTextContains('label[for="newsletter_campaign_customEmails"]', 'Additional email addresses');
        self::assertSelectorTextContains('label[for="newsletter_campaign_recipientFile"]', 'Import recipients from CSV');
        self::assertSelectorExists('select[data-newsletter-template]');
        self::assertSelectorExists('button[data-newsletter-template-load][disabled]');

        $orphanedModule = new InstalledModule('legacy-extension', '2.0.0');
        self::getContainer()->get(EntityManagerInterface::class)->persist($orphanedModule);
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $moduleSync = new CommandTester((new Application(self::$kernel))->find('app:modules:sync'));
        self::assertSame(0, $moduleSync->execute([]));
        self::assertSame(7, $this->entityManager->getRepository(InstalledModule::class)->count([]));
        self::assertSame('2.0.0', $this->entityManager->find(InstalledModule::class, 'legacy-extension')?->getVersion());
        $moduleVerify = new CommandTester((new Application(self::$kernel))->find('app:modules:verify'));
        self::assertSame(0, $moduleVerify->execute([]));
        self::assertStringContainsString('Module registry is consistent.', $moduleVerify->getDisplay());

        $this->client->request('GET', '/admin/modules');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'System modules');
        self::assertSelectorCount(6, 'section.modern-table-card:first-of-type .admin-table tbody tr');
        self::assertSelectorTextContains('.admin-table', 'CMS and Page Builder');
        self::assertSelectorTextContains('.admin-table', 'settings ^4.0');
        self::assertSelectorCount(6, '.status--published');
        self::assertSelectorTextContains('.modern-table-card + .modern-table-card', 'Orphaned records');

        $probeCampaign = new NewsletterCampaign();
        $probeCampaign->setSubject('Activity probe');
        $probeDelivery = new NewsletterDelivery($probeCampaign, 'probe@example.com');
        $this->entityManager->persist($probeCampaign);
        $this->entityManager->persist($probeDelivery);
        $this->entityManager->flush();
        self::assertSame(['module.lifecycle.newsletter_queue'], self::getContainer()->get(NewsletterActivityProbe::class)->blockingReasons());
        $probeDelivery->markFailed('Probe completed');
        $this->entityManager->flush();
        self::assertSame([], self::getContainer()->get(NewsletterActivityProbe::class)->blockingReasons());

        $newsletterState = $this->entityManager->find(InstalledModule::class, 'newsletter');
        self::assertNotNull($newsletterState);
        $newsletterState->disable();
        $this->entityManager->flush();
        $this->client->request('GET', '/admin/newsletter');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/newsletter/unsubscribe/invalid-token');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin');
        self::assertSelectorNotExists('.modern-nav a[href="/admin/newsletter"]');
        $newsletterState->enable();
        $this->entityManager->flush();
        $this->client->request('GET', '/admin');
        self::assertSelectorExists('.modern-nav a[href="/admin/newsletter"]');
        $this->client->request('GET', '/admin/modules');
        self::assertSelectorTextContains('.modern-table-card + .modern-table-card', 'legacy-extension');

        $this->client->request('GET', '/admin/memberships/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'New membership');
        $this->client->submitForm('Save', [
            'membership[title]' => 'Business customers',
            'membership[description]' => 'Access to materials for business customers.',
            'membership[active]' => true,
        ]);
        self::assertResponseRedirects('/admin/memberships');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.admin-table', 'Business customers');
        self::assertSelectorTextContains('.admin-table', 'Active');

        $currentEntityManager = self::getContainer()->get(EntityManagerInterface::class);
        $membership = $currentEntityManager->getRepository(Membership::class)->findOneBy(['title' => 'Business customers']);
        self::assertNotNull($membership);
        $membershipPage = self::getContainer()->get(PageRepository::class)->find($page->getId());
        self::assertNotNull($membershipPage);
        $membershipPage->setAccess('Membership');
        self::assertStringContainsString('Select at least one membership', (string) $validator->validate($membershipPage));
        $membershipPage->addMembership($membership);
        self::assertStringNotContainsString('Select at least one membership', (string) $validator->validate($membershipPage));
        $currentEntityManager->flush();
        $currentEntityManager->clear();
        $membershipPage = self::getContainer()->get(PageRepository::class)->find($page->getId());
        self::assertNotNull($membershipPage);
        self::assertSame('Business customers', $membershipPage->getMemberships()->first()?->getTitle());

        $this->client->request('GET', '/admin/pages/'.$page->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="page[memberships][]"][multiple]');
        self::assertSelectorExists('select[name="page[memberships][]"] option[value="'.$membership->getId().'"]');

        $this->client->request('GET', '/admin/site-users/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'New website user');
        self::assertSelectorExists('select[name="site_user[memberships][]"][multiple]');
        $this->client->submitForm('Save user', [
            'site_user[username]' => 'customer',
            'site_user[email]' => 'customer@example.test',
            'site_user[plainPassword]' => 'very-secure-password',
            'site_user[active]' => true,
            'site_user[memberships]' => [],
        ]);
        self::assertResponseRedirects('/admin/site-users');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.admin-table', 'customer@example.test');

        $this->client->request('GET', '/o-nas');
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorTextContains('h1', 'Sign in to the website');
        $this->client->submitForm('Sign in', ['_username' => 'customer', '_password' => 'very-secure-password', '_remember_me' => '1']);
        self::assertResponseRedirects('http://localhost/o-nas');
        self::assertNotNull($this->client->getCookieJar()->get('SHOPRO_SITE_REMEMBER'));
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(403);

        $siteUserManager = self::getContainer()->get(EntityManagerInterface::class);
        $loggedSiteUser = $siteUserManager->getRepository(SiteUser::class)->findOneBy(['username' => 'customer']);
        $allowedMembership = $siteUserManager->getRepository(Membership::class)->findOneBy(['title' => 'Business customers']);
        self::assertNotNull($loggedSiteUser);
        self::assertNotNull($allowedMembership);
        $loggedSiteUser->addMembership($allowedMembership);
        $siteUserManager->flush();
        $this->client->loginUser($loggedSiteUser, 'shopro_user');
        $this->client->request('GET', '/o-nas');
        self::assertResponseRedirects('/en/about-us');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Strona z komponentów', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/account');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.site-account-details', 'customer@example.test');
        self::assertSelectorTextContains('.site-membership-list', 'Business customers');
        self::assertSelectorExists('a[href="/account/profile"]');
        self::assertSelectorExists('a[href="/account/password"]');

        $this->client->request('GET', '/account/profile');
        self::assertResponseIsSuccessful();
        $profileForm = $this->client->getCrawler()->filter('form[name="site_profile"]')->form();
        $this->client->submit($profileForm, [
            'site_profile[username]' => 'customer',
            'site_profile[email]' => 'customer-updated@example.test',
        ]);
        self::assertResponseRedirects('/account/profile');
        $updatedSiteUser = self::getContainer()->get(EntityManagerInterface::class)->getRepository(SiteUser::class)->findOneBy(['username' => 'customer']);
        self::assertSame('customer-updated@example.test', $updatedSiteUser?->getEmail());

        $this->client->request('GET', '/account/password');
        self::assertResponseIsSuccessful();
        $passwordForm = $this->client->getCrawler()->filter('form[name="site_password_change"]')->form();
        $this->client->submit($passwordForm, [
            'site_password_change[currentPassword]' => 'very-secure-password',
            'site_password_change[newPassword][first]' => 'customer-changed-password',
            'site_password_change[newPassword][second]' => 'customer-changed-password',
        ]);
        self::assertResponseRedirects('/account/password');
        $passwordChangedUser = self::getContainer()->get(EntityManagerInterface::class)->getRepository(SiteUser::class)->findOneBy(['username' => 'customer']);
        self::assertNotNull($passwordChangedUser);
        self::assertTrue($hasher->isPasswordValid($passwordChangedUser, 'customer-changed-password'));

        $this->client->request('GET', '/rejestracja');
        self::assertResponseStatusCodeSame(404);

        $registrationSettings = self::getContainer()->get(SystemSettingsRepository::class)->get();
        $registrationConfiguration = $registrationSettings->getConfiguration();
        $registrationConfiguration['registration_allowed'] = true;
        $registrationConfiguration['registration_verify'] = false;
        $registrationConfiguration['registration_auto_verify'] = true;
        $registrationSettings->setConfiguration($registrationConfiguration);
        self::getContainer()->get(SystemSettingsRepository::class)->save($registrationSettings);

        $this->client->request('GET', '/rejestracja');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[name="site_registration"]');
        $registrationForm = $this->client->getCrawler()->filter('form[name="site_registration"]')->form();
        $this->client->submit($registrationForm, [
            'site_registration[username]' => 'newcustomer',
            'site_registration[email]' => 'newcustomer@example.test',
            'site_registration[plainPassword][first]' => 'another-secure-password',
            'site_registration[plainPassword][second]' => 'another-secure-password',
            'site_registration[termsAccepted]' => true,
        ]);
        self::assertResponseRedirects('/login');
        $registeredUser = self::getContainer()->get(EntityManagerInterface::class)->getRepository(SiteUser::class)->findOneBy(['username' => 'newcustomer']);
        self::assertNotNull($registeredUser);
        self::assertTrue($registeredUser->isActive());
        self::assertTrue($hasher->isPasswordValid($registeredUser, 'another-secure-password'));

        $siteResetToken = self::getContainer()->get(SitePasswordResetManager::class)->create($registeredUser);
        $this->client->request('GET', '/password/reset/'.$siteResetToken);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="password_confirmation"]');
        $siteResetForm = $this->client->getCrawler()->filter('form.modern-login-form')->form();
        $this->client->submit($siteResetForm, [
            'password' => 'changed-secure-password',
            'password_confirmation' => 'changed-secure-password',
        ]);
        self::assertResponseRedirects('/login');
        $resetUser = self::getContainer()->get(EntityManagerInterface::class)->getRepository(SiteUser::class)->findOneBy(['username' => 'newcustomer']);
        self::assertNotNull($resetUser);
        self::assertTrue($hasher->isPasswordValid($resetUser, 'changed-secure-password'));
        $this->client->request('GET', '/password/reset/'.$siteResetToken);
        self::assertResponseStatusCodeSame(410);

        $pendingUser = new SiteUser('pending@example.test', 'pending');
        $activationToken = $pendingUser->issueActivationToken();
        self::assertFalse($pendingUser->isActive());
        self::assertFalse($pendingUser->activateWithToken(str_repeat('0', 64)));
        self::assertTrue($pendingUser->activateWithToken($activationToken));
        self::assertTrue($pendingUser->isActive());
        self::assertFalse($pendingUser->activateWithToken($activationToken));

        $resendUser = new SiteUser('waiting@example.test', 'waiting');
        $resendUser->setPassword($hasher->hashPassword($resendUser, 'waiting-secure-password'));
        $originalActivationToken = $resendUser->issueActivationToken();
        $resendManager = self::getContainer()->get(EntityManagerInterface::class);
        $resendManager->persist($resendUser);
        $resendManager->flush();
        $this->client->request('GET', '/activation/resend');
        self::assertResponseIsSuccessful();
        $resendForm = $this->client->getCrawler()->filter('form.modern-login-form')->form();
        $this->client->submit($resendForm, ['identifier' => 'waiting@example.test']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.flash--success');
        $this->client->request('GET', '/activate/'.$originalActivationToken);
        self::assertResponseRedirects('/login');
        $this->client->request('GET', '/activate/'.$originalActivationToken);
        self::assertResponseStatusCodeSame(410);
        self::assertSelectorExists('a[href="/activation/resend"]');

        $campaign = new NewsletterCampaign();
        $campaign->setSubject('Testowa kampania');
        $campaign->setContent('<h1>Treść kampanii</h1><p>Wiadomość testowa.</p>');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($campaign);
        $entityManager->flush();

        $this->client->loginUser($user, 'shopro_user');
        $campaignPage = $this->client->request('GET', '/admin/newsletter/'.$campaign->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/admin/newsletter/'.$campaign->getId().'/preview"][target="_blank"]');
        self::assertSelectorExists('form[action="/admin/newsletter/'.$campaign->getId().'/test"] input[type="email"]');

        $this->client->request('GET', '/admin/newsletter/'.$campaign->getId().'/preview');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
        self::assertStringContainsString('Treść kampanii', (string) $this->client->getResponse()->getContent());

        $testForm = $campaignPage->filter('form[action="/admin/newsletter/'.$campaign->getId().'/test"]')->form();
        $this->client->submit($testForm, ['recipient' => 'niepoprawny-adres']);
        self::assertResponseRedirects('/admin/newsletter/'.$campaign->getId());
        $this->client->followRedirect();
        self::assertSelectorExists('.flash--error');

        $this->client->request('GET', '/admin/configuration/email-templates');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'Email message templates');
        self::assertSelectorTextContains('.admin-table thead', 'Subject');

        $this->client->request('GET', '/admin/configuration/email-templates/new');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'New template');
        self::assertSelectorTextContains('label[for="email_template_code"]', 'Event / technical code');
        self::assertSelectorTextContains('select[name="email_template[code]"] option[value="user_activate_account"]', 'User — account activation');

        $this->client->request('GET', '/admin/configuration/files');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'File manager');
        self::assertSelectorTextContains('.file-manager-actions', 'New directory');

        $this->client->request('GET', '/admin/configuration/files?picker=1');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'Select an image');

        $this->client->request('GET', '/admin/configuration/files?path=../');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/admin/logs?type=admin&limit=10');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'System logs');
        self::assertSelectorTextContains('.audit-filters', 'Date from');
        self::assertSelectorExists('input[name="q"]');
        self::assertSelectorExists('select[name="type"] option[value="site_user"]');
        self::assertSelectorExists('select[name="important"] option[value="1"]');
        self::assertSelectorExists('.admin-table tbody tr');

        $this->client->request('GET', '/admin/logs?from=2026-02-31&to=invalid&type=unknown&important=maybe');
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/admin/logs?q=login&type=site_user&important=1');
        self::assertResponseIsSuccessful();

        $detailLog = new AuditLog('admin', 'test.detail', 'Technical event details.', 'admin', '127.0.0.1', [
            'route' => 'admin_test', 'method' => 'POST', 'operation' => 'save',
            'module' => 'newsletter', 'requested_state' => 'disabled',
            'outcome' => 'denied', 'reason' => 'module.lifecycle.active_work',
            'password' => 'must-not-be-rendered', 'token' => 'also-hidden',
        ]);
        $this->entityManager->persist($detailLog);
        $this->entityManager->flush();
        $this->client->request('GET', '/admin/logs/'.$detailLog->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'Details');
        self::assertSelectorTextContains('.audit-details', 'admin_test');
        self::assertSelectorTextContains('.audit-details', 'newsletter');
        self::assertSelectorTextContains('.audit-details', 'module.lifecycle.active_work');
        self::assertSelectorTextNotContains('.audit-details', 'must-not-be-rendered');
        self::assertSelectorTextNotContains('.audit-details', 'also-hidden');

        $this->client->request('GET', '/admin/configuration/system');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-page-heading h1', 'System configuration');
        self::assertSelectorTextContains('.settings-card', 'Website details and themes');
        self::assertSelectorTextContains('label[for="system_settings_site_name"]', 'Website name');
        self::assertSelectorTextContains('label[for="system_settings_registration_allowed_0"]', 'Yes');
        self::assertSelectorTextContains('select[name="system_settings[theme_variant]"] option[value="orange"]', 'Orange');

        $this->client->loginUser($passwordChangedUser, 'shopro_user');
        $this->client->request('GET', '/o-nas');
        self::assertResponseRedirects('/en/about-us');

        $this->client->request('GET', '/language/pl?page='.$page->getId());
        self::assertResponseRedirects('/');

        $this->client->loginUser($user, 'shopro_user');
        $settingsPage = $this->client->request('GET', '/admin/configuration/system');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.ui-field input[name="system_settings[site_name]"]');
        self::assertSelectorExists('select[name="system_settings[theme]"]');
        self::assertSelectorExists('select[name="system_settings[date_short]"]');
        self::assertSelectorExists('select[name="system_settings[timezone]"]');
        self::assertSelectorCount(2, 'input[type="radio"][name="system_settings[show_login]"]');
        self::assertSelectorCount(2, 'input[type="radio"][name="system_settings[maintenance]"]');
        self::assertSelectorCount(2, 'select[name="system_settings[theme]"] option');
        self::assertSelectorCount(2, 'select[name="system_settings[admin_theme]"] option');
        self::assertSelectorCount(4, 'select[name="system_settings[theme_variant]"] option');
        self::assertSelectorExists('input[name="system_settings[image_widths]"]');
        self::assertSelectorExists('input[name="system_settings[image_formats][]"]');
        self::assertSelectorExists('select[name="system_settings[alert_email_template]"]');
        self::assertSelectorNotExists('input[name="system_settings[tenor_api_key]"]');
        self::assertSelectorNotExists('select[name="system_settings[api_auth_module]"]');
        self::assertSelectorExists('select[name="system_settings[smtp_encryption]"]');
        self::assertSelectorExists('input[name="system_settings[social_image_file]"]');
        self::assertSelectorExists('input[name="system_settings[remove_social_image]"]');
        $this->client->submit($settingsPage->selectButton('Zapisz konfigurację')->form(), [
            'system_settings[site_name]' => 'Shopro test',
            'system_settings[theme]' => 'classic',
            'system_settings[theme_variant]' => 'orange',
            'system_settings[admin_theme]' => 'compact',
        ]);
        self::assertResponseRedirects('/admin/configuration/system');

        $settingsRepository = self::getContainer()->get(SystemSettingsRepository::class);
        $systemSettings = $settingsRepository->get();
        $configuration = $systemSettings->getConfiguration();
        $configuration['social_image'] = '/uploads/branding/social-test.webp';
        $systemSettings->setConfiguration($configuration);
        $settingsRepository->save($systemSettings);

        $this->client->loginUser($passwordChangedUser, 'shopro_user');
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body.front-theme--classic.theme-variant--orange');
        self::assertSelectorTextContains('.site-nav', 'O nas');
        self::assertSelectorExists('meta[property="og:image"][content="http://localhost/uploads/branding/social-test.webp"]');
        self::assertSelectorExists('meta[name="twitter:card"][content="summary_large_image"]');

        $systemSettings = $settingsRepository->get();
        $configuration = $systemSettings->getConfiguration();
        $configuration['maintenance'] = true;
        $configuration['maintenance_message'] = 'Testowa przerwa techniczna';
        $systemSettings->setConfiguration($configuration);
        $settingsRepository->save($systemSettings);
        $this->client->request('GET', '/');
        self::assertResponseStatusCodeSame(503);
        self::assertSelectorTextContains('main', 'Testowa przerwa techniczna');

        $this->client->loginUser($user, 'shopro_user');
        $this->client->request('GET', '/login');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('body.maintenance-page');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        $this->client->loginUser($passwordChangedUser, 'shopro_user');
        $this->client->request('GET', '/');
        self::assertResponseStatusCodeSame(503);
        $settingsRepository = self::getContainer()->get(SystemSettingsRepository::class);
        $systemSettings = $settingsRepository->get();
        $configuration = $systemSettings->getConfiguration();
        $configuration['maintenance'] = false;
        $systemSettings->setConfiguration($configuration);
        $settingsRepository->save($systemSettings);

        $this->client->loginUser($user, 'shopro_user');
        $this->client->request('GET', '/admin/newsletter');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Newsletter');

        $this->client->request('GET', '/admin/configuration/email-templates');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Szablony wiadomości e-mail');

        $userRepository = self::getContainer()->get(AdminUserRepository::class);
        $apiUser = $userRepository->findOneBy(['email' => 'admin@example.test']);
        self::assertNotNull($apiUser);
        $apiUser->setApiScopes(['read']);
        $apiToken = $apiUser->rotateApiToken();
        $userRepository->save($apiUser);
        $this->client->request('GET', '/api/v1/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$apiToken]);
        self::assertResponseIsSuccessful();
        $apiResponse = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('admin', $apiResponse['username']);
        self::assertSame(['read'], $apiResponse['scopes']);
        $userRepository = self::getContainer()->get(AdminUserRepository::class);
        $apiUser = $userRepository->findOneBy(['email' => 'admin@example.test']);
        self::assertNotNull($apiUser);
        $apiUser->setApiScopes([]);
        $userRepository->save($apiUser);
        $this->client->request('GET', '/api/v1/me', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$apiToken]);
        self::assertResponseStatusCodeSame(403);
        self::assertJsonStringEqualsJsonString('{"error":"insufficient_scope","required_scope":"read"}', (string) $this->client->getResponse()->getContent());

        $newsletterUser = new SiteUser('newsletter-reader@example.test', 'newsletter-reader');
        $newsletterUser->setPassword('irrelevant-test-password');
        $newsletterUser->setNewsletter(true);
        $this->entityManager->persist($newsletterUser);
        $this->entityManager->flush();
        $unsubscribeToken = self::getContainer()->get(UnsubscribeToken::class)->create('newsletter-reader@example.test');
        $this->client->request('POST', '/newsletter/unsubscribe', ['token' => $unsubscribeToken]);
        self::assertResponseIsSuccessful();
        $this->entityManager->clear();
        $newsletterUser = $this->entityManager->getRepository(SiteUser::class)->findOneBy(['email' => 'newsletter-reader@example.test']);
        self::assertNotNull($newsletterUser);
        self::assertFalse($newsletterUser->isNewsletter());
    }

    public function testAdministratorSessionIsAlsoAvailableOnThePublicSite(): void
    {
        $installLock = dirname(__DIR__, 2).'/var/install.lock';
        $createdInstallLock = !is_file($installLock);
        if ($createdInstallLock) {
            file_put_contents($installLock, '{}');
        }

        $user = new AdminUser('shared-session-admin@example.test');
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPassword($hasher->hashPassword($user, 'very-secure-password'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $crawler = $this->client->request('GET', '/admin/login');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form')->form([
            '_username' => 'shared-session-admin@example.test',
            '_password' => 'very-secure-password',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects('/admin');
        self::assertArrayHasKey('_security_shopro_user', $this->client->getRequest()->getSession()->all());

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('_security_shopro_user', $this->client->getRequest()->getSession()->all());
        self::assertInstanceOf(
            AdminUser::class,
            self::getContainer()->get(TokenStorageInterface::class)->getToken()?->getUser(),
        );

        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();

        if ($createdInstallLock) {
            unlink($installLock);
        }
    }

    public function testScheduledPublicationWindowControlsPublicAvailability(): void
    {
        $english = new Language(); $english->setName('English'); $english->setCode('en'); $english->setActive(true);
        $page = new Page();
        $page->setTitle('Zaplanowana strona');
        $page->setSlug('zaplanowana-strona');
        $page->setPublished(true);
        $page->setPublishAt(new \DateTimeImmutable('+1 day'));
        $landing = new Page();
        $landing->setTitle('Strona kontrolna'); $landing->setSlug('strona-kontrolna'); $landing->setPublished(true);
        $menuItem = new MenuItem();
        $menuItem->setName('Zaplanowany link'); $menuItem->setPage($page); $menuItem->setPlace(MenuItem::PLACE_HEADER);
        $this->entityManager->persist($english); $this->entityManager->persist($page); $this->entityManager->persist($landing); $this->entityManager->persist($menuItem);
        $this->entityManager->flush();

        self::assertSame('scheduled', $page->getPublicationStatus());
        self::assertFalse($page->isPubliclyAvailable());
        $this->client->request('GET', '/zaplanowana-strona');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/language/en?page='.$page->getId());
        self::assertResponseRedirects('/');
        $this->client->request('GET', '/strona-kontrolna');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('.site-nav', 'Zaplanowany link');

        $page = self::getContainer()->get(PageRepository::class)->find($page->getId());
        self::assertNotNull($page);
        $page->setPublishAt(new \DateTimeImmutable('-1 hour'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertSame('published', $page->getPublicationStatus());
        $this->client->request('GET', '/zaplanowana-strona');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.site-nav', 'Zaplanowany link');

        $page = self::getContainer()->get(PageRepository::class)->find($page->getId());
        self::assertNotNull($page);
        $page->setUnpublishAt(new \DateTimeImmutable('-1 minute'));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        self::assertSame('expired', $page->getPublicationStatus());
        $this->client->request('GET', '/zaplanowana-strona');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/strona-kontrolna');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextNotContains('.site-nav', 'Zaplanowany link');
    }

    public function testSitemapExcludesScheduledAndTechnicalPagesWithTheirTranslations(): void
    {
        $english = new Language();
        $english->setName('English'); $english->setCode('en'); $english->setActive(true);
        $german = new Language();
        $german->setName('Deutsch'); $german->setCode('de'); $german->setActive(false);
        $visible = new Page();
        $visible->setTitle('Oferta publiczna'); $visible->setSlug('oferta-publiczna'); $visible->setPublished(true); $visible->setHomePage(true);
        $translation = new PageTranslation($visible, $english);
        $translation->setTitle('Public offer'); $translation->setSlug('public-offer'); $translation->setPublished(true);
        $inactiveTranslation = new PageTranslation($visible, $german);
        $inactiveTranslation->setTitle('Öffentliches Angebot'); $inactiveTranslation->setSlug('offentliches-angebot'); $inactiveTranslation->setPublished(true);
        $scheduled = new Page();
        $scheduled->setTitle('Oferta zaplanowana'); $scheduled->setSlug('oferta-zaplanowana'); $scheduled->setPublished(true); $scheduled->setPublishAt(new \DateTimeImmutable('+1 day'));
        $error = new Page();
        $error->setTitle('Błąd 404'); $error->setSlug('blad-techniczny'); $error->setPublished(true); $error->setErrorPage(true);
        $search = new Page();
        $search->setTitle('Wyszukiwarka'); $search->setSlug('wyszukiwarka-techniczna'); $search->setPublished(true); $search->setSearchPage(true);
        foreach ([$english, $german, $visible, $translation, $inactiveTranslation, $scheduled, $error, $search] as $entity) $this->entityManager->persist($entity);
        $this->entityManager->flush();

        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('link[rel="alternate"][hreflang="en"][href="http://localhost/en/public-offer"]');
        self::assertSelectorNotExists('link[rel="alternate"][hreflang="de"]');
        $this->client->request('GET', '/sitemap.xml');
        self::assertResponseIsSuccessful();
        $xml = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('<loc>http://localhost/</loc>', $xml);
        self::assertStringContainsString('hreflang="en" href="http://localhost/en/public-offer"', $xml);
        self::assertStringNotContainsString('offentliches-angebot', $xml);
        self::assertStringNotContainsString('oferta-zaplanowana', $xml);
        self::assertStringNotContainsString('blad-techniczny', $xml);
        self::assertStringNotContainsString('wyszukiwarka-techniczna', $xml);
    }

    public function testBulkTrashSkipsSystemPagesAndPagesUsedByMenu(): void
    {
        $admin = new AdminUser('bulk-trash@example.test', 'bulk-trash');
        $regular = new Page(); $regular->setTitle('Zwykła strona'); $regular->setSlug('zwykla-strona');
        $linked = new Page(); $linked->setTitle('Strona w menu'); $linked->setSlug('strona-w-menu');
        $system = new Page(); $system->setTitle('Strona systemowa'); $system->setSlug('strona-systemowa'); $system->setHomePage(true);
        $menuItem = new MenuItem(); $menuItem->setName('Chroniony link'); $menuItem->setPage($linked);
        foreach ([$admin, $regular, $linked, $system, $menuItem] as $entity) $this->entityManager->persist($entity);
        $this->entityManager->flush();
        self::assertSame(1, self::getContainer()->get(MenuItemRepository::class)->countForPage($linked));
        self::assertSame(1, self::getContainer()->get(MenuItemRepository::class)->usageByPageIds([(int) $linked->getId()])[$linked->getId()] ?? 0);
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/pages');
        self::assertSelectorExists('option[value="trash"]');
        $token = (string) $this->client->getCrawler()->filter('#page-bulk-form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/pages/bulk', [
            '_token' => $token, 'bulk_action' => 'trash',
            'pages' => [$regular->getId(), $linked->getId(), $system->getId()],
        ]);
        self::assertResponseRedirects('/admin/pages');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash--success', '1 podstron');
        self::assertSelectorTextContains('.flash--error', '2 chronionych');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertTrue($entityManager->find(Page::class, $regular->getId())?->isDeleted());
        self::assertFalse($entityManager->find(Page::class, $linked->getId())?->isDeleted());
        self::assertFalse($entityManager->find(Page::class, $system->getId())?->isDeleted());
    }

    public function testDeletedPageCanBeRestoredFromTrashAndPermanentlyRemoved(): void
    {
        $admin = new AdminUser('trash-admin@example.test', 'trash-admin');
        $page = new Page();
        $page->setTitle('Strona do kosza');
        $page->setSlug('strona-do-kosza');
        $page->setPublished(true);
        $this->entityManager->persist($admin);
        $this->entityManager->persist($page);
        $this->entityManager->flush();
        $pageId = $page->getId();
        $this->client->loginUser($admin, 'shopro_user');

        $menuItem = new MenuItem();
        $menuItem->setName('Link do usuwanej strony');
        $menuItem->setPage($page);
        $this->entityManager->persist($menuItem);
        $this->entityManager->flush();

        $this->client->request('GET', '/admin/pages');
        self::assertSelectorTextContains('.admin-table tbody', 'menu: 1');
        $deleteToken = (string) $this->client->getCrawler()->filter('form[action="/admin/pages/'.$pageId.'/delete"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/pages/'.$pageId.'/delete', ['_token' => $deleteToken]);
        self::assertResponseRedirects('/admin/pages');
        self::assertFalse(self::getContainer()->get(PageRepository::class)->find($pageId)?->isDeleted());
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash--error', 'pozycji menu');
        $storedMenuItem = self::getContainer()->get(MenuItemRepository::class)->find($menuItem->getId());
        self::assertNotNull($storedMenuItem);
        self::getContainer()->get(MenuItemRepository::class)->remove($storedMenuItem);

        $this->client->request('GET', '/admin/pages');
        self::assertResponseIsSuccessful();
        $deleteToken = (string) $this->client->getCrawler()->filter('form[action="/admin/pages/'.$pageId.'/delete"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/pages/'.$pageId.'/delete', ['_token' => $deleteToken]);
        self::assertResponseRedirects('/admin/pages');
        $this->client->request('GET', '/strona-do-kosza');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/menu/new');
        self::assertSelectorNotExists('select[name="menu_item[page]"] option[value="'.$pageId.'"]');

        $this->client->request('GET', '/admin/pages/trash');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.admin-table tbody', 'Strona do kosza');
        $restoreToken = (string) $this->client->getCrawler()->filter('form[action="/admin/pages/'.$pageId.'/restore"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/pages/'.$pageId.'/restore', ['_token' => $restoreToken]);
        self::assertResponseRedirects('/admin/pages/trash');
        $page = self::getContainer()->get(PageRepository::class)->find($pageId);
        self::assertFalse($page?->isDeleted());
        self::assertFalse($page?->isPublished());

        $page?->moveToTrash();
        self::getContainer()->get(EntityManagerInterface::class)->flush();
        $this->client->request('GET', '/admin/pages/trash');
        $destroyToken = (string) $this->client->getCrawler()->filter('form[action="/admin/pages/'.$pageId.'/destroy"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/pages/'.$pageId.'/destroy', ['_token' => $destroyToken]);
        self::assertResponseRedirects('/admin/pages/trash');
        self::assertNull(self::getContainer()->get(PageRepository::class)->find($pageId));
    }

    public function testMultiplePagesCanBeRestoredFromTrashAsDrafts(): void
    {
        $admin = new AdminUser('bulk-restore@example.test', 'bulk-restore');
        $first = new Page(); $first->setTitle('Pierwsza usunięta'); $first->setSlug('pierwsza-usunieta'); $first->setPublished(true); $first->moveToTrash();
        $second = new Page(); $second->setTitle('Druga usunięta'); $second->setSlug('druga-usunieta'); $second->setPublished(true); $second->moveToTrash();
        foreach ([$admin, $first, $second] as $entity) $this->entityManager->persist($entity);
        $this->entityManager->flush();
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/pages/trash');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(2, '[data-page-select]');
        self::assertSelectorExists('button[form="trash-bulk-form"]');
        $this->client->request('GET', '/admin/pages/trash?q=Pierwsza');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-page-select]');
        self::assertSelectorTextContains('.admin-table tbody', 'Pierwsza usunięta');
        self::assertSelectorTextNotContains('.admin-table tbody', 'Druga usunięta');
        $this->client->request('GET', '/admin/pages/trash');
        $token = (string) $this->client->getCrawler()->filter('#trash-bulk-form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/pages/trash/bulk-restore', ['_token' => $token, 'pages' => [$first->getId(), $second->getId()]]);
        self::assertResponseRedirects('/admin/pages/trash');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash--success', '2 podstron');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        foreach ([$first->getId(), $second->getId()] as $id) {
            $restored = $entityManager->find(Page::class, $id);
            self::assertFalse($restored?->isDeleted());
            self::assertFalse($restored?->isPublished());
        }
    }

    public function testAdministratorCanPermanentlyDeleteSelectedTrashPages(): void
    {
        $admin = new AdminUser('bulk-destroy@example.test', 'bulk-destroy');
        $regular = new Page(); $regular->setTitle('Do trwałego usunięcia'); $regular->setSlug('do-trwalego-usuniecia'); $regular->moveToTrash();
        $linked = new Page(); $linked->setTitle('Usunięta używana w menu'); $linked->setSlug('usunieta-uzywana-w-menu'); $linked->moveToTrash();
        $system = new Page(); $system->setTitle('Usunięta systemowa'); $system->setSlug('usunieta-systemowa'); $system->setErrorPage(true); $system->moveToTrash();
        $menuItem = new MenuItem(); $menuItem->setName('Link chroniący stronę'); $menuItem->setPage($linked);
        foreach ([$admin, $regular, $linked, $system, $menuItem] as $entity) $this->entityManager->persist($entity);
        $this->entityManager->flush();
        $regularId = $regular->getId(); $linkedId = $linked->getId(); $systemId = $system->getId();
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/pages/trash?q=Usunięta');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('button[formaction="/admin/pages/trash/bulk-destroy"]');
        $destroyToken = (string) $this->client->getCrawler()->filter('button[name="_destroy_token"]')->attr('value');
        $this->client->request('POST', '/admin/pages/trash/bulk-destroy', [
            '_destroy_token' => $destroyToken,
            'return_q' => 'Usunięta',
            'pages' => [$regularId, $linkedId, $systemId],
        ]);
        self::assertResponseRedirects('/admin/pages/trash?q=Usuni%C4%99ta');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash--success', '1 podstron');
        self::assertSelectorTextContains('.flash--error', '2 chronionych');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertNull($entityManager->find(Page::class, $regularId));
        self::assertNotNull($entityManager->find(Page::class, $linkedId));
        self::assertNotNull($entityManager->find(Page::class, $systemId));
    }

    public function testAdministratorCanLogInWithUsername(): void
    {
        $user = new AdminUser('owner@example.test', 'administrator');
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPassword($hasher->hashPassword($user, 'very-secure-password'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $this->client->request('GET', '/admin/login');
        $this->client->submitForm('Zaloguj się', [
            '_username' => 'administrator',
            '_password' => 'invalid-password',
        ]);
        self::assertResponseRedirects('/admin/login');
        self::assertCount(1, $this->entityManager->getRepository(AuditLog::class)->findBy(['action' => 'login_failure']));

        $this->client->request('GET', '/admin/login');
        $form = $this->client->getCrawler()->filter('form')->form([
            '_username' => 'administrator',
            '_password' => 'very-secure-password',
        ]);
        $this->client->submit($form);

        self::assertResponseRedirects('/admin');
    }

    public function testEditorCanManageContentButCannotOpenAdministratorSettings(): void
    {
        $user = new AdminUser('editor@example.test', 'editor');
        $user->setAssignedRoles(['ROLE_EDITOR']);
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPassword($hasher->hashPassword($user, 'very-secure-password'));
        $page = new Page();
        $page->setTitle('Treść redaktora');
        $page->setSlug('tresc-redaktora');
        $page->setMeta('<meta name="admin-only" content="protected">');
        $page->setJavascript('window.adminOnly = true;');
        $this->entityManager->persist($user);
        $this->entityManager->persist($page);
        $this->entityManager->flush();
        $revision = self::getContainer()->get(PageRevisionManager::class)->snapshot($page, null);

        $this->client->request('GET', '/admin/login');
        $this->client->submitForm('Zaloguj się', [
            '_username' => 'editor',
            '_password' => 'very-secure-password',
        ]);
        self::assertResponseRedirects('/admin');

        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modern-user__data', 'Redaktor');
        self::assertSelectorExists('.modern-nav a[href="/admin/pages"]');
        self::assertSelectorExists('.modern-nav a[href="/admin/configuration/files"]');
        self::assertSelectorNotExists('.modern-nav a[href="/admin/users"]');
        self::assertSelectorNotExists('.modern-nav-group');
        self::assertSelectorCount(2, '.modern-module-card');

        $this->client->request('GET', '/admin/pages');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/admin/pages/'.$page->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('textarea[name="page[meta]"]');
        self::assertSelectorNotExists('textarea[name="page[javascript]"]');
        self::assertSelectorNotExists('input[name="page[homePage]"]');
        self::assertSelectorExists('textarea[name="page[keywords]"]');

        $this->client->request('GET', '/admin/pages/'.$page->getId().'/revisions');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form[action="/admin/pages/'.$page->getId().'/revisions/'.$revision->getId().'/restore"]');
        $this->client->request('POST', '/admin/pages/'.$page->getId().'/revisions/'.$revision->getId().'/restore', ['_token' => 'irrelevant']);
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/admin/configuration/files');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/admin/users');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/admin/configuration/system');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/admin/modules');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/modules/newsletter/disable', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/admin/modules/newsletter/enable', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue(self::getContainer()->get(ModuleAvailability::class)->isEnabled('newsletter'));

        $this->client->request('GET', '/admin/memberships');
        self::assertResponseStatusCodeSame(403);
    }

    public function testAdministratorCanResetPasswordWithOneTimeToken(): void
    {
        $user = new AdminUser('reset@example.test', 'reset-user');
        $hasher = self::getContainer()->get(UserPasswordHasherInterface::class);
        $user->setPassword($hasher->hashPassword($user, 'old-secure-password'));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $this->client->request('GET', '/admin/password/forgot');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Odzyskiwanie hasła');
        $this->client->submitForm('Wyślij link do zmiany hasła', ['identifier' => 'unknown@example.test']);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.flash--success', 'Jeśli aktywne konto istnieje');

        $managedUser = self::getContainer()->get(AdminUserRepository::class)->find($user->getId());
        self::assertNotNull($managedUser);
        $token = self::getContainer()->get(PasswordResetManager::class)->create($managedUser);
        $this->client->request('GET', '/admin/password/reset/'.$token);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Ustaw nowe hasło');
        $this->client->submitForm('Zapisz nowe hasło', [
            'password' => 'new-very-secure-password',
            'password_confirmation' => 'new-very-secure-password',
        ]);
        self::assertResponseRedirects('/admin/login');

        $updatedUser = self::getContainer()->get(AdminUserRepository::class)->find($user->getId());
        self::assertNotNull($updatedUser);
        self::assertTrue($hasher->isPasswordValid($updatedUser, 'new-very-secure-password'));

        $this->client->request('GET', '/admin/password/reset/'.$token);
        self::assertResponseStatusCodeSame(410);
        self::assertSelectorTextContains('.flash--error', 'Link jest nieprawidłowy');
    }

    public function testPublicSearchUsesLocalizedContentAndHidesRestrictedPages(): void
    {
        $polish = new Language();
        $polish->setName('Polski'); $polish->setCode('pl'); $polish->setDefaultLanguage(true);
        $english = new Language();
        $english->setName('English'); $english->setCode('en');
        $this->entityManager->persist($polish); $this->entityManager->persist($english);

        $public = new Page();
        $public->setTitle('Oferta wdrożeniowa'); $public->setSlug('oferta'); $public->setCaption('Nowoczesne wdrożenia Symfony'); $public->setPublished(true);
        $restricted = new Page();
        $restricted->setTitle('Poufna oferta'); $restricted->setSlug('poufna-oferta'); $restricted->setContent('Nowoczesne wdrożenia tylko dla klientów'); $restricted->setPublished(true); $restricted->setAccess('Registered');
        $translation = new PageTranslation($public, $english);
        $translation->setTitle('Implementation services'); $translation->setSlug('implementation-services'); $translation->setContent('Modern Symfony implementation'); $translation->setPublished(true);
        $this->entityManager->persist($public); $this->entityManager->persist($restricted); $this->entityManager->persist($translation);
        $this->entityManager->flush();

        $this->client->request('GET', '/search?q=wdrożenia');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, follow');
        self::assertSelectorTextContains('.site-search-summary', '1');
        self::assertSelectorExists('.site-search-results a[href="/oferta"]');
        self::assertSelectorTextNotContains('.site-search-results', 'Poufna oferta');

        $this->client->request('GET', '/en/search?q=implementation');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.site-search-results a[href="/en/implementation-services"]');
        self::assertSelectorExists('.site-search-link[href="/en/search"]');

        $this->client->request('GET', '/search?q=%25%25');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.site-search-summary', '0');
    }

    public function testPublicNotFoundUsesConfiguredPageAndLocalizedTranslation(): void
    {
        $polish = new Language();
        $polish->setName('Polski'); $polish->setCode('pl'); $polish->setDefaultLanguage(true);
        $english = new Language();
        $english->setName('English'); $english->setCode('en');
        $errorPage = new Page();
        $errorPage->setTitle('Nie znaleziono strony'); $errorPage->setSlug('blad-404'); $errorPage->setContent('<p>Sprawdź wpisany adres.</p>');
        $errorPage->setEditorMode('rich_text'); $errorPage->setPublished(true); $errorPage->setErrorPage(true);
        $translation = new PageTranslation($errorPage, $english);
        $translation->setTitle('Page not found'); $translation->setSlug('page-not-found'); $translation->setBuilderData('[{"id":"section","type":"layout_section","data":{"container":"grid","widths":[100],"columns":[[{"id":"text","type":"rich_text","data":{"content":"<p>Check the requested address.</p>"}}]]}}]'); $translation->setPublished(true);
        $this->entityManager->persist($polish); $this->entityManager->persist($english); $this->entityManager->persist($errorPage); $this->entityManager->persist($translation);
        $this->entityManager->flush();

        $this->client->request('GET', '/adres-ktory-nie-istnieje');
        self::assertResponseStatusCodeSame(404);
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
        self::assertSelectorTextContains('h1', 'Nie znaleziono strony');
        self::assertSelectorTextContains('.public-article__body', 'Sprawdź wpisany adres.');

        $this->client->request('GET', '/en/address-that-does-not-exist');
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorTextContains('.builder-rich-text', 'Check the requested address.');

        $this->client->request('GET', '/admin/address-that-does-not-exist');
        self::assertResponseStatusCodeSame(404);
        self::assertSelectorNotExists('.public-page-hero');
    }

    public function testLegacyAndManagedUrlsRedirectSafely(): void
    {
        $page = new Page();
        $page->setTitle('Oferta'); $page->setSlug('oferta'); $page->setPublished(true);
        $redirect = new UrlRedirect();
        $redirect->setSourcePath('/stara-oferta'); $redirect->setTargetPath('/oferta?source=legacy');
        $this->entityManager->persist($page); $this->entityManager->persist($redirect); $this->entityManager->flush();

        $this->client->request('GET', '/strona/oferta');
        self::assertResponseRedirects('/oferta', 301);
        $this->client->request('GET', '/content.php?url=oferta');
        self::assertResponseRedirects('/oferta', 301);
        $this->client->request('GET', '/index.php?url=oferta');
        self::assertResponseRedirects('/oferta', 301);

        $this->client->request('GET', '/stara-oferta');
        self::assertResponseRedirects('/oferta?source=legacy', 301);
        $this->entityManager->clear();
        $stored = $this->entityManager->getRepository(UrlRedirect::class)->find($redirect->getId());
        self::assertSame(1, $stored?->getHits());
        self::assertNotNull($stored?->getLastUsedAt());

        $unsafe = new UrlRedirect(); $unsafe->setSourcePath('/unsafe'); $unsafe->setTargetPath('/\\evil.example/path');
        $errors = self::getContainer()->get(ValidatorInterface::class)->validate($unsafe);
        self::assertGreaterThan(0, $errors->count());

        $reserved = new UrlRedirect(); $reserved->setSourcePath('/admin/legacy'); $reserved->setTargetPath('/oferta');
        self::assertStringContainsString('This address belongs to a system feature', (string) self::getContainer()->get(ValidatorInterface::class)->validate($reserved));
        $encodedReserved = new UrlRedirect(); $encodedReserved->setSourcePath('/admin%2Flegacy'); $encodedReserved->setTargetPath('/oferta');
        self::assertStringContainsString('This address belongs to a system feature', (string) self::getContainer()->get(ValidatorInterface::class)->validate($encodedReserved));
        $allowedPrefix = new UrlRedirect(); $allowedPrefix->setSourcePath('/administrator'); $allowedPrefix->setTargetPath('/oferta');
        self::assertCount(0, self::getContainer()->get(ValidatorInterface::class)->validate($allowedPrefix));
    }

    public function testPublicPageWhoseSlugStartsWithAdminIsNotCapturedByPanelSecurity(): void
    {
        $page = new Page();
        $page->setTitle('Administrator poradnik');
        $page->setSlug('administrator-poradnik');
        $page->setContent('<p>Publiczna treść poradnika.</p>');
        $page->setPublished(true);
        $this->entityManager->persist($page);
        $this->entityManager->flush();

        $this->client->request('GET', '/administrator-poradnik');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Administrator poradnik', (string) $this->client->getResponse()->getContent());
        self::assertSelectorExists('.public-article__body');
    }

    public function testChangingPageSlugCreatesAndFlattensPermanentRedirects(): void
    {
        $admin = new AdminUser('slug-admin@example.test', 'slug-admin');
        $admin->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, 'very-secure-password'));
        $page = new Page(); $page->setTitle('Stary adres'); $page->setSlug('stary-adres'); $page->setPublished(true);
        $this->entityManager->persist($admin); $this->entityManager->persist($page); $this->entityManager->flush();
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/pages/'.$page->getId().'/edit');
        $this->client->submitForm('Zapisz i kontynuuj edycję', ['page[title]' => 'Nowy adres', 'page[slug]' => 'nowy-adres']);
        self::assertResponseRedirects('/admin/pages/'.$page->getId().'/edit');
        $this->client->request('GET', '/stary-adres');
        self::assertResponseRedirects('/nowy-adres', 301);

        $this->client->request('GET', '/admin/pages/'.$page->getId().'/edit');
        $this->client->submitForm('Zapisz i kontynuuj edycję', ['page[slug]' => 'aktualny-adres']);
        self::assertResponseRedirects('/admin/pages/'.$page->getId().'/edit');
        $redirects = $this->entityManager->getRepository(UrlRedirect::class);
        self::assertSame('/aktualny-adres', $redirects->findOneBy(['sourcePath' => '/stary-adres'])?->getTargetPath());
        self::assertSame('/aktualny-adres', $redirects->findOneBy(['sourcePath' => '/nowy-adres'])?->getTargetPath());

        // A previously used slug can become the page URL again. Its old
        // redirect must no longer intercept the real page or create a loop.
        $this->client->request('GET', '/admin/pages/'.$page->getId().'/edit');
        self::assertResponseIsSuccessful();
        $form = $this->client->getCrawler()->filter('form[name="page"]')->form();
        $this->client->submit($form, ['page[slug]' => 'stary-adres']);
        self::assertResponseRedirects('/admin/pages');
        $this->entityManager->clear();
        self::assertSame('stary-adres', $this->entityManager->find(Page::class, $page->getId())?->getSlug());
        self::assertFalse($this->entityManager->getRepository(UrlRedirect::class)->findOneBy(['sourcePath' => '/stary-adres'])?->isActive());
        self::assertSame('/stary-adres', $this->entityManager->getRepository(UrlRedirect::class)->findOneBy(['sourcePath' => '/aktualny-adres'])?->getTargetPath());

        $manager = self::getContainer()->get(UrlRedirectManager::class);
        $chainEnd = new UrlRedirect(); $chainEnd->setSourcePath('/chain-middle'); $chainEnd->setTargetPath('/chain-end');
        $this->entityManager->persist($chainEnd); $this->entityManager->flush();
        $chainStart = new UrlRedirect(); $chainStart->setSourcePath('/chain-start'); $chainStart->setTargetPath('/chain-middle');
        $manager->prepare($chainStart);
        self::assertSame('/chain-end', $chainStart->getTargetPath());
        $this->entityManager->persist($chainStart); $this->entityManager->flush();
        $loop = new UrlRedirect(); $loop->setSourcePath('/chain-end'); $loop->setTargetPath('/chain-start');
        $this->expectException(\LogicException::class);
        $manager->prepare($loop);
    }

    public function testStalePageEditCannotOverwriteAnotherOperatorsChanges(): void
    {
        $admin = new AdminUser('concurrency-admin@example.test', 'concurrency-admin');
        $admin->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, 'very-secure-password'));
        $page = new Page();
        $page->setTitle('Pierwotny tytuł');
        $page->setSlug('edycja-rownolegla');
        $this->entityManager->persist($admin);
        $this->entityManager->persist($page);
        $this->entityManager->flush();
        $pageId = $page->getId();
        $this->client->loginUser($admin, 'shopro_user');

        $crawler = $this->client->request('GET', '/admin/pages/'.$pageId.'/edit');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="page"]')->form();
        self::assertSame('1', $form['page[lockVersion]']->getValue());

        // A second operator saves the page after this form has already been opened.
        self::getContainer()->get(EntityManagerInterface::class)->getConnection()->executeStatement(
            'UPDATE cms_page SET title = ?, lock_version = lock_version + 1 WHERE id = ?',
            ['Zmiana drugiego operatora', $pageId],
        );

        $this->client->submit($form, ['page[title]' => 'Nadpisana zmiana']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('.page-form-error');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertSame('Zmiana drugiego operatora', $entityManager->find(Page::class, $pageId)?->getTitle());
    }

    public function testPageCanBeSavedInBackgroundMoreThanOnceWithoutReloadingTheForm(): void
    {
        $installLock = dirname(__DIR__, 2).'/var/install.lock';
        $createdInstallLock = !is_file($installLock);
        if ($createdInstallLock) file_put_contents($installLock, '{}');

        try {
            $this->entityManager->getConnection()->executeStatement("CREATE TABLE IF NOT EXISTS public_slug (id INTEGER PRIMARY KEY AUTOINCREMENT, locale VARCHAR(10) NOT NULL DEFAULT '', slug VARCHAR(180) NOT NULL, owner_type VARCHAR(80) NOT NULL, owner_id INTEGER NOT NULL, UNIQUE(locale, slug), UNIQUE(owner_type, owner_id, locale))");
            $this->entityManager->getConnection()->executeStatement('DELETE FROM public_slug');
            $admin = new AdminUser('background-save@example.test', 'background-save');
            $admin->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, 'very-secure-password'));
            $page = new Page();
            $page->setTitle('Pierwotny tytuł');
            $page->setSlug('zapis-w-tle');
            $this->entityManager->persist($admin);
            $this->entityManager->persist($page);
            $this->entityManager->flush();
            $pageId = $page->getId();
            $this->client->request('GET', '/admin/login');
            $this->client->submitForm('Zaloguj się', [
                '_username' => 'background-save@example.test',
                '_password' => 'very-secure-password',
            ]);
            self::assertResponseRedirects('/admin');

            $crawler = $this->client->request('GET', '/admin/pages/'.$pageId.'/edit');
            self::assertResponseIsSuccessful();
            $values = $crawler->filter('form[name="page"]')->form()->getPhpValues();
            $values['_save_action'] = 'stay';
            $headers = ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest', 'HTTP_ACCEPT' => 'application/json'];

            $values['page']['title'] = 'Pierwszy zapis';
            $this->client->request('POST', '/admin/pages/'.$pageId.'/edit', $values, [], $headers);
            self::assertResponseIsSuccessful();
            $first = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($first['saved']);
            self::assertGreaterThan(1, $first['lockVersion']);

            $values['page']['lockVersion'] = (string) $first['lockVersion'];
            $values['page']['title'] = 'Drugi zapis';
            $this->client->request('POST', '/admin/pages/'.$pageId.'/edit', $values, [], $headers);
            self::assertResponseIsSuccessful();
            $second = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($second['saved']);
            self::assertGreaterThan($first['lockVersion'], $second['lockVersion']);

            $this->entityManager->clear();
            self::assertSame('Drugi zapis', $this->entityManager->find(Page::class, $pageId)?->getTitle());
        } finally {
            if ($createdInstallLock) unlink($installLock);
        }
    }

    public function testPageHistoryCapturesChangesAndRestoresCompleteRevision(): void
    {
        $admin = new AdminUser('history-admin@example.test', 'history-admin');
        $admin->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, 'very-secure-password'));
        $page = new Page(); $page->setTitle('Wersja startowa'); $page->setSlug('historia'); $page->setPublished(true);
        $this->entityManager->persist($admin); $this->entityManager->persist($page); $this->entityManager->flush();
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/pages/'.$page->getId().'/edit');
        $this->client->submitForm('Zapisz i kontynuuj edycję', ['page[title]' => 'Wersja pierwsza', 'page[caption]' => 'Pierwszy opis']);
        self::assertResponseRedirects('/admin/pages/'.$page->getId().'/edit');
        $first = $this->entityManager->getRepository(PageRevision::class)->findOneBy(['page' => $page, 'version' => 1]);
        self::assertNotNull($first);
        self::assertSame('history-admin', $first->getCreatedBy());

        $this->client->request('GET', '/admin/pages/'.$page->getId().'/edit');
        $this->client->submitForm('Zapisz i kontynuuj edycję', ['page[title]' => 'Wersja druga', 'page[caption]' => 'Drugi opis', 'page[published]' => false]);
        self::assertResponseRedirects('/admin/pages/'.$page->getId().'/edit');
        $history = $this->client->request('GET', '/admin/pages/'.$page->getId().'/revisions');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Wersja druga');
        self::assertSelectorTextContains('.revision-tags', 'Treść i układ');
        self::assertSelectorExists('a[href="/admin/pages/'.$page->getId().'/revisions/'.$first->getId().'"]');
        $restoreForm = $history->filter('form[action$="/'.$first->getId().'/restore"]')->form();
        $this->client->request('GET', '/admin/pages/'.$page->getId().'/revisions/'.$first->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', '#1');
        self::assertSelectorExists('.revision-comparison__changed');
        $this->client->submit($restoreForm);
        self::assertResponseRedirects('/admin/pages/'.$page->getId().'/edit');

        $this->entityManager->clear();
        $restored = $this->entityManager->find(Page::class, $page->getId());
        self::assertSame('Wersja pierwsza', $restored?->getTitle());
        self::assertSame('Pierwszy opis', $restored?->getCaption());
        self::assertTrue($restored?->isPublished());
        self::assertCount(3, $this->entityManager->getRepository(PageRevision::class)->findBy(['page' => $restored]));
    }

    public function testRevisionRestoreBlocksOccupiedSlugAndKeepsSystemRoleUnique(): void
    {
        $admin = new AdminUser('revision-conflict@example.test', 'revision-conflict');
        $source = new Page(); $source->setTitle('Pierwotna główna'); $source->setSlug('pierwotna-glowna'); $source->setHomePage(true);
        $this->entityManager->persist($admin); $this->entityManager->persist($source); $this->entityManager->flush();
        $revision = self::getContainer()->get(PageRevisionManager::class)->snapshot($source, $admin);

        $source->setSlug('aktualna-glowna'); $source->setHomePage(false);
        self::getContainer()->get(PageRepository::class)->save($source);
        $occupant = new Page(); $occupant->setTitle('Nowa główna'); $occupant->setSlug('pierwotna-glowna'); $occupant->setHomePage(true);
        self::getContainer()->get(PageRepository::class)->save($occupant);
        $sourceId = $source->getId();
        $occupantId = $occupant->getId();
        $revisionId = $revision->getId();
        $this->client->loginUser($admin, 'shopro_user');

        $history = $this->client->request('GET', '/admin/pages/'.$sourceId.'/revisions');
        $restoreForm = $history->filter('form[action$="/'.$revisionId.'/restore"]')->form();
        $this->client->submit($restoreForm);
        self::assertResponseRedirects('/admin/pages/'.$sourceId.'/revisions');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash--error', 'adres URL jest już używany');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertSame('aktualna-glowna', $entityManager->find(Page::class, $sourceId)?->getSlug());
        self::assertTrue($entityManager->find(Page::class, $occupantId)?->isHomePage());

        $occupant = $entityManager->find(Page::class, $occupantId);
        $occupant?->setSlug('nowa-glowna');
        if ($occupant) self::getContainer()->get(PageRepository::class)->save($occupant);
        self::assertNull(self::getContainer()->get(PageRepository::class)->findOneBy(['slug' => 'pierwotna-glowna']));
        self::assertSame('nowa-glowna', self::getContainer()->get(PageRepository::class)->find($occupantId)?->getSlug());
        $history = $this->client->request('GET', '/admin/pages/'.$sourceId.'/revisions');
        $this->client->submit($history->filter('form[action$="/'.$revisionId.'/restore"]')->form());
        self::assertResponseRedirects('/admin/pages/'.$sourceId.'/edit');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertSame('pierwotna-glowna', $entityManager->find(Page::class, $sourceId)?->getSlug());
        self::assertTrue($entityManager->find(Page::class, $sourceId)?->isHomePage());
        self::assertFalse($entityManager->find(Page::class, $occupantId)?->isHomePage());
    }

    public function testDeletedPageCannotBeChangedThroughHistoryOrPermanentlyDestroySystemRole(): void
    {
        $admin = new AdminUser('trash-history@example.test', 'trash-history');
        $page = new Page(); $page->setTitle('Zwykła podstrona'); $page->setSlug('zwykla-podstrona');
        $systemPage = new Page(); $systemPage->setTitle('Strona błędu'); $systemPage->setSlug('strona-bledu'); $systemPage->setErrorPage(true);
        $this->entityManager->persist($admin); $this->entityManager->persist($page); $this->entityManager->persist($systemPage); $this->entityManager->flush();
        $revision = self::getContainer()->get(PageRevisionManager::class)->snapshot($page, $admin);
        $pageId = $page->getId();
        $systemPageId = $systemPage->getId();
        $revisionId = $revision->getId();
        $this->client->loginUser($admin, 'shopro_user');

        $history = $this->client->request('GET', '/admin/pages/'.$pageId.'/revisions');
        $restoreForm = $history->filter('form[action$="/'.$revisionId.'/restore"]')->form();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $trashedPage = $entityManager->find(Page::class, $pageId);
        $trashedPage?->moveToTrash();
        if ($trashedPage) self::getContainer()->get(PageRepository::class)->save($trashedPage);

        $this->client->submit($restoreForm);
        self::assertResponseRedirects('/admin/pages/trash');
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        self::assertTrue($entityManager->find(Page::class, $pageId)?->isDeleted());
        $this->client->request('GET', '/admin/pages/'.$pageId.'/revisions/'.$revisionId);
        self::assertResponseRedirects('/admin/pages/trash');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $trashedSystemPage = $entityManager->find(Page::class, $systemPageId);
        $trashedSystemPage?->moveToTrash();
        if ($trashedSystemPage) self::getContainer()->get(PageRepository::class)->save($trashedSystemPage);
        $trash = $this->client->request('GET', '/admin/pages/trash');
        $destroyForm = $trash->filter('form[action="/admin/pages/'.$systemPageId.'/destroy"]')->form();
        $this->client->submit($destroyForm);
        self::assertResponseRedirects('/admin/pages/trash');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash--error', 'systemowej');
        self::assertNotNull(self::getContainer()->get(PageRepository::class)->find($systemPageId));
    }

    public function testPageListCanBeSortedAndRejectsUnknownSortFields(): void
    {
        $admin = new AdminUser('sorting-admin@example.test', 'sorting-admin');
        $admin->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, 'very-secure-password'));
        $zulu = new Page(); $zulu->setTitle('Zulu'); $zulu->setSlug('zulu');
        $alfa = new Page(); $alfa->setTitle('Alfa'); $alfa->setSlug('alfa');
        $this->entityManager->persist($admin);
        $this->entityManager->persist($zulu);
        $this->entityManager->persist($alfa);
        $this->entityManager->flush();
        $this->client->loginUser($admin, 'shopro_user');

        $crawler = $this->client->request('GET', '/admin/pages?sort=title&direction=asc');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="sort"] option[value="title"][selected]');
        self::assertSelectorExists('select[name="direction"] option[value="asc"][selected]');
        self::assertSame(['Alfa', 'Zulu'], $crawler->filter('.page-cell strong')->each(static fn ($node): string => $node->text()));
        self::assertSelectorExists('#page-bulk-form input[name="return_sort"][value="title"]');
        self::assertSelectorExists('#page-bulk-form input[name="return_direction"][value="asc"]');

        $this->client->request('GET', '/admin/pages?sort=DROP_TABLE&direction=sideways');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="sort"] option[value="updated"][selected]');
        self::assertSelectorExists('select[name="direction"] option[value="desc"][selected]');
    }

    public function testPagePaginationClampsInvalidNumberAndBulkActionKeepsCurrentPage(): void
    {
        $admin = new AdminUser('pagination-admin@example.test', 'pagination-admin');
        $admin->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, 'very-secure-password'));
        $settings = new SystemSettings();
        $settings->setConfiguration(['per_page' => 1]);
        $pages = [];
        foreach (['Alfa', 'Beta', 'Gamma'] as $index => $title) {
            $page = new Page(); $page->setTitle($title); $page->setSlug('strona-'.($index + 1)); $pages[] = $page;
            $this->entityManager->persist($page);
        }
        $this->entityManager->persist($admin);
        $this->entityManager->persist($settings);
        $this->entityManager->flush();
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/pages?page=999');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.admin-pagination', '3');
        self::assertSelectorExists('#page-bulk-form input[name="return_page"][value="3"]');
        self::assertSelectorCount(1, '[data-page-select]');
        $pageId = (int) $this->client->getCrawler()->filter('[data-page-select]')->attr('value');
        $token = (string) $this->client->getCrawler()->filter('#page-bulk-form input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/pages/bulk', [
            '_token' => $token,
            'bulk_action' => 'draft',
            'pages' => [$pageId],
            'return_page' => 3,
        ]);
        self::assertResponseRedirects('/admin/pages?page=3');
    }

    public function testPageListCanBeFilteredByAccessLevel(): void
    {
        $admin = new AdminUser('access-filter@example.test', 'access-filter');
        $admin->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, 'very-secure-password'));
        $public = new Page(); $public->setTitle('Publiczna'); $public->setSlug('publiczna');
        $registered = new Page(); $registered->setTitle('Dla zalogowanych'); $registered->setSlug('dla-zalogowanych'); $registered->setAccess('Registered');
        $membership = new Page(); $membership->setTitle('Dla członków'); $membership->setSlug('dla-czlonkow'); $membership->setAccess('Membership');
        $administrator = new Page(); $administrator->setTitle('Administracyjna'); $administrator->setSlug('administracyjna'); $administrator->setAdminOnly(true);
        foreach ([$admin, $public, $registered, $membership, $administrator] as $entity) $this->entityManager->persist($entity);
        $this->entityManager->flush();
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/pages?access=registered');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="access"] option[value="registered"][selected]');
        self::assertSelectorTextContains('.admin-table tbody', 'Dla zalogowanych');
        self::assertSelectorTextNotContains('.admin-table tbody', 'Publiczna');
        self::assertSelectorExists('#page-bulk-form input[name="return_access"][value="registered"]');

        $this->client->request('GET', '/admin/pages?access=admin');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.admin-table tbody', 'Administracyjna');
        self::assertSelectorTextNotContains('.admin-table tbody', 'Publiczna');

        $this->client->request('GET', '/admin/pages?access=unknown');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('select[name="access"] option[value=""][selected]');
        self::assertSelectorCount(4, '[data-page-select]');
    }

    public function testPageSearchTreatsSqlWildcardsAsLiteralText(): void
    {
        $admin = new AdminUser('literal-search@example.test', 'literal-search');
        $price = new Page(); $price->setTitle('Oferta 100%'); $price->setSlug('oferta-100-procent');
        $ordinary = new Page(); $ordinary->setTitle('Zwykła oferta'); $ordinary->setSlug('zwykla-oferta');
        foreach ([$admin, $price, $ordinary] as $entity) $this->entityManager->persist($entity);
        $this->entityManager->flush();
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/pages?q=%25');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-page-select]');
        self::assertSelectorTextContains('.admin-table tbody', 'Oferta 100%');
        self::assertSelectorTextNotContains('.admin-table tbody', 'Zwykła oferta');

        $price->moveToTrash(); $ordinary->moveToTrash(); $this->entityManager->flush();
        $this->client->request('GET', '/admin/pages/trash?q=%25');
        self::assertResponseIsSuccessful();
        self::assertSelectorCount(1, '[data-page-select]');
        self::assertSelectorTextContains('.admin-table tbody', 'Oferta 100%');
        self::assertSelectorTextNotContains('.admin-table tbody', 'Zwykła oferta');
    }

    public function testAdministratorOnlyHomepageCannotLeakThroughPublicOrLegacyUrl(): void
    {
        $page = new Page();
        $page->setTitle('Poufna strona główna');
        $page->setSlug('poufna-strona-glowna');
        $page->setContent('Sekretna treść administracyjna');
        $page->setPublished(true);
        $page->setHomePage(true);
        $page->setAdminOnly(true);
        $this->entityManager->persist($page);
        $this->entityManager->flush();

        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Sekretna treść administracyjna', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/strona/poufna-strona-glowna');
        self::assertResponseStatusCodeSame(404);
        self::assertFalse($this->client->getResponse()->isRedirect());
        self::assertStringNotContainsString('Sekretna treść administracyjna', (string) $this->client->getResponse()->getContent());
    }

    public function testDuplicatedPageIsSafeDraftWithUniquePredictableSlug(): void
    {
        $admin = new AdminUser('duplicate-page@example.test', 'duplicate-page');
        $source = new Page();
        $source->setTitle('Oferta specjalna'); $source->setSlug('oferta-specjalna');
        $source->setPublished(true); $source->setPublishAt(new \DateTimeImmutable('+1 day')); $source->setUnpublishAt(new \DateTimeImmutable('+2 days'));
        $source->setCanonical('https://example.test/oferta-specjalna');
        $source->setHomePage(true); $source->setErrorPage(true); $source->setSearchPage(true); $source->setTermsPage(true); $source->setAdminOnly(true);
        $occupied = new Page(); $occupied->setTitle('Stara kopia'); $occupied->setSlug('oferta-specjalna-kopia'); $occupied->moveToTrash();
        foreach ([$admin, $source, $occupied] as $entity) $this->entityManager->persist($entity);
        $this->entityManager->flush();
        self::getContainer()->get(PublicSlugRegistry::class)->claim($occupied->getSlug(), 'cms_page', (int) $occupied->getId());
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/pages');
        $token = (string) $this->client->getCrawler()->filter('form[action="/admin/pages/'.$source->getId().'/duplicate"] input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/pages/'.$source->getId().'/duplicate', ['_token' => $token]);
        self::assertResponseRedirects();
        self::assertMatchesRegularExpression('#^/admin/pages/\d+/edit$#', (string) $this->client->getResponse()->headers->get('Location'));

        $copy = self::getContainer()->get(PageRepository::class)->findOneBy(['slug' => 'oferta-specjalna-kopia-2']);
        self::assertNotNull($copy);
        self::assertSame('Oferta specjalna', $copy->getTitle());
        self::assertFalse($copy->isPublished());
        self::assertNull($copy->getPublishAt()); self::assertNull($copy->getUnpublishAt());
        self::assertSame('', $copy->getCanonical());
        self::assertFalse($copy->isSystemPage());
        self::assertTrue($copy->isAdminOnly());
        self::assertSame(1, $copy->getLockVersion());
    }

    public function testDashboardAndNavigationHideDisabledModule(): void
    {
        $admin = new AdminUser('module-dashboard@example.test', 'module-dashboard');
        $newsletter = $this->entityManager->find(InstalledModule::class, 'newsletter');
        self::assertNotNull($newsletter);
        $newsletter->disable();
        $campaign = new NewsletterCampaign();
        $campaign->setSubject('Ukryta kampania');
        $campaign->setContent('<p>Test</p>');
        foreach ([$admin, $campaign] as $entity) $this->entityManager->persist($entity);
        $this->entityManager->flush();
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('a[href="/admin/configuration/newsletter"]');
        self::assertSelectorTextNotContains('.modern-dashboard-modules', 'Newsletter');
        self::assertSelectorNotExists('.dashboard-queue-alert');
    }

    public function testModuleRuntimeFailsClosedWhenDependencyWasDisabledOutsideLifecycleManager(): void
    {
        $cms = $this->entityManager->find(InstalledModule::class, 'cms');
        $language = $this->entityManager->find(InstalledModule::class, 'language');
        self::assertNotNull($cms);
        self::assertNotNull($language);
        $cms->disable();
        $this->entityManager->flush();

        $runtime = self::getContainer()->get(ModuleAvailability::class);
        try {
            self::assertFalse($runtime->isEnabled('cms'));
            self::assertFalse($runtime->isEnabled('language'));
            self::assertFalse($runtime->isEnabled('unknown-module'));
        } finally {
            $cms->enable();
            $this->entityManager->flush();
        }
    }

    public function testModuleRuntimeAndRegistryExposeUnsynchronizedVersion(): void
    {
        $admin = new AdminUser('module-version@example.test', 'module-version');
        $cms = $this->entityManager->find(InstalledModule::class, 'cms');
        self::assertNotNull($cms);
        $cms->synchronize('3.9.0');
        $this->entityManager->persist($admin);
        $this->entityManager->flush();

        $runtime = self::getContainer()->get(ModuleAvailability::class);
        try {
            self::assertFalse($runtime->isEnabled('cms'));
            self::assertFalse($runtime->isEnabled('language'));

            $verify = new CommandTester((new Application(self::$kernel))->find('app:modules:verify'));
            self::assertSame(1, $verify->execute([]));
            self::assertStringContainsString('cms: synchronized version 3.9.0, code provides 4.0.0', $verify->getDisplay());

            $this->client->loginUser($admin, 'shopro_user');
            $this->client->request('GET', '/admin/modules');
            self::assertResponseIsSuccessful();
            self::assertSelectorTextContains('.admin-table', 'Synchronization required');
        } finally {
            $cms->synchronize('4.0.0');
            $this->entityManager->flush();
        }
    }

    public function testAdministratorCanDisableAndEnableOptionalNewsletterModule(): void
    {
        $admin = new AdminUser('module-lifecycle@example.test', 'module-lifecycle');
        $campaign = new NewsletterCampaign();
        $campaign->setSubject('Module lifecycle');
        $campaign->setContent('<p>Pending work</p>');
        $delivery = new NewsletterDelivery($campaign, 'pending@example.test');
        foreach ([$admin, $campaign, $delivery] as $entity) $this->entityManager->persist($entity);
        $this->entityManager->flush();
        $deliveryId = $delivery->getId();
        self::assertNotNull($deliveryId);
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/modules');
        self::assertResponseIsSuccessful();
        $disableForm = $this->client->getCrawler()->filter('form[action="/admin/modules/newsletter/disable"]');
        self::assertCount(1, $disableForm);
        self::assertCount(1, $disableForm->filter('button[disabled]'));
        $disableToken = (string) $disableForm->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', '/admin/modules/newsletter/disable', ['_token' => $disableToken]);
        self::assertResponseRedirects('/admin/modules');
        self::assertTrue(self::getContainer()->get(ModuleAvailability::class)->isEnabled('newsletter'));
        self::assertTrue(self::getContainer()->get(EntityManagerInterface::class)->isOpen());
        $deniedAudit = self::getContainer()->get(EntityManagerInterface::class)->getRepository(AuditLog::class)
            ->findOneBy(['action' => 'admin_module_disable'], ['id' => 'DESC']);
        self::assertNotNull($deniedAudit);
        self::assertSame([
            'route' => 'admin_module_disable',
            'method' => 'POST',
            'module' => 'newsletter',
            'outcome' => 'denied',
            'requested_state' => 'disabled',
            'reason' => 'module.lifecycle.active_work',
        ], $deniedAudit->getData());
        self::assertTrue($deniedAudit->isImportant());
        $this->client->followRedirect();
        self::assertSelectorExists('.flash--error');

        $currentEntityManager = self::getContainer()->get(EntityManagerInterface::class);
        $currentDelivery = $currentEntityManager->find(NewsletterDelivery::class, $deliveryId);
        self::assertNotNull($currentDelivery);
        $currentDelivery->markFailed('Background work completed');
        $currentEntityManager->flush();

        $this->client->request('GET', '/admin/modules');
        $disableForm = $this->client->getCrawler()->filter('form[action="/admin/modules/newsletter/disable"]');
        self::assertCount(0, $disableForm->filter('button[disabled]'));
        $disableToken = (string) $disableForm->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/modules/newsletter/disable', ['_token' => $disableToken]);
        self::assertResponseRedirects('/admin/modules');
        self::assertFalse(self::getContainer()->get(ModuleAvailability::class)->isEnabled('newsletter'));
        $appliedAudit = self::getContainer()->get(EntityManagerInterface::class)->getRepository(AuditLog::class)
            ->findOneBy(['action' => 'admin_module_disable'], ['id' => 'DESC']);
        self::assertNotNull($appliedAudit);
        self::assertSame('applied', $appliedAudit->getData()['outcome'] ?? null);

        $this->client->request('GET', '/admin/newsletter');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/admin/modules');
        $enableForm = $this->client->getCrawler()->filter('form[action="/admin/modules/newsletter/enable"]');
        self::assertCount(1, $enableForm);
        $enableToken = (string) $enableForm->filter('input[name="_token"]')->attr('value');
        $this->client->request('POST', '/admin/modules/newsletter/enable', ['_token' => $enableToken]);
        self::assertResponseRedirects('/admin/modules');
        self::assertTrue(self::getContainer()->get(ModuleAvailability::class)->isEnabled('newsletter'));
    }

    public function testAdministratorCanRecoverRequiredModuleDisabledOutsideLifecycleManager(): void
    {
        $admin = new AdminUser('module-recovery@example.test', 'module-recovery');
        $cms = $this->entityManager->find(InstalledModule::class, 'cms');
        self::assertNotNull($cms);
        $cms->disable();
        $this->entityManager->persist($admin);
        $this->entityManager->flush();
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/modules');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('form[action="/admin/modules/cms/disable"]');
        $enableForm = $this->client->getCrawler()->filter('form[action="/admin/modules/cms/enable"]');
        self::assertCount(1, $enableForm);
        self::assertMatchesRegularExpression('/Wyłączony|Disabled/', $enableForm->ancestors()->filter('tr')->text());
        $token = (string) $enableForm->filter('input[name="_token"]')->attr('value');

        $this->client->request('POST', '/admin/modules/cms/enable', ['_token' => $token]);

        self::assertResponseRedirects('/admin/modules');
        self::assertTrue(self::getContainer()->get(ModuleAvailability::class)->isEnabled('cms'));
    }

    public function testNewsletterIndexPaginatesCampaignsAndDeliveryHistoryIndependently(): void
    {
        $admin = new AdminUser('newsletter-pagination@example.test', 'newsletter-pagination');
        $admin->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, 'very-secure-password'));
        $settings = new SystemSettings();
        $settings->setConfiguration(['per_page' => 2]);
        $this->entityManager->persist($admin);
        $this->entityManager->persist($settings);

        for ($number = 1; $number <= 3; ++$number) {
            $campaign = new NewsletterCampaign();
            $campaign->setSubject('Kampania paginacji '.$number);
            $campaign->setContent('<p>Treść</p>');
            $this->entityManager->persist($campaign);
            $this->entityManager->persist(new NewsletterDelivery($campaign, 'pagination-'.$number.'@example.test'));
        }
        $this->entityManager->flush();
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/newsletter');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kampania paginacji 3');
        self::assertSelectorTextNotContains('body', 'Kampania paginacji 1');
        self::assertSelectorTextContains('body', 'pagination-3@example.test');
        self::assertSelectorTextNotContains('body', 'pagination-1@example.test');
        self::assertSelectorCount(2, '.admin-pagination');

        $this->client->request('GET', '/admin/newsletter?campaign_page=2&delivery_page=2');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kampania paginacji 1');
        self::assertSelectorTextContains('body', 'pagination-1@example.test');
        self::assertSelectorTextContains('.admin-pagination', 'Strona 2 z 2');
    }

    public function testNewsletterRecipientSearchIsPaginatedAndLimitedToActiveSiteUsers(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $admin = new AdminUser('newsletter-search-admin-'.$suffix.'@example.test', 'newsletter-search-admin-'.$suffix);
        $this->entityManager->persist($admin);
        for ($number = 1; $number <= 25; ++$number) {
            $user = new SiteUser(sprintf('recipient-%s-%02d@example.test', $suffix, $number), sprintf('recipient-%s-%02d', $suffix, $number));
            if ($number === 25) $user->setActive(false);
            $this->entityManager->persist($user);
        }
        $this->entityManager->flush();
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/newsletter/users/search?q=recipient-'.$suffix.'&page=1');
        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(20, $payload['results']);
        self::assertTrue($payload['more']);
        self::assertSame('recipient-'.$suffix.'-01 — recipient-'.$suffix.'-01@example.test', $payload['results'][0]['text']);

        $this->client->request('GET', '/admin/newsletter/users/search?q=recipient-'.$suffix.'-24');
        self::assertResponseIsSuccessful();
        $payload = json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(1, $payload['results']);
        self::assertFalse($payload['more']);

        $this->client->request('GET', '/admin/newsletter/new');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString("import 'rich-editor'", (string) $this->client->getResponse()->getContent());
        self::assertSelectorExists('select[data-searchable-select][multiple]');
        self::assertSelectorNotExists('#newsletter_campaign_selectedSiteUserIds input[type="checkbox"]');
        self::assertSelectorExists('script[type="module"][src*="admin-form-components"]');
    }

    public function testNewsletterCampaignDetailsPaginateDeliveriesWithoutChangingTotals(): void
    {
        $admin = new AdminUser('newsletter-details-pagination@example.test', 'newsletter-details-pagination');
        $settings = new SystemSettings();
        $settings->setConfiguration(['per_page' => 2]);
        $campaign = new NewsletterCampaign();
        $campaign->setSubject('Szczegóły dużej kampanii');
        $campaign->setContent('<p>Treść</p>');
        $sent = new NewsletterDelivery($campaign, 'details-sent@example.test');
        $sent->markSent();
        $failed = new NewsletterDelivery($campaign, 'details-failed@example.test');
        $failed->markFailed('Testowy błąd');
        $queued = new NewsletterDelivery($campaign, 'details-queued@example.test');
        foreach ([$admin, $settings, $campaign, $sent, $failed, $queued] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        $this->client->loginUser($admin, 'shopro_user');

        $this->client->request('GET', '/admin/newsletter/'.$campaign->getId());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.component-fields', '3');
        self::assertSelectorTextContains('.modern-table-card .modern-card__heading', 'Wysłane: 1, oczekujące: 1, błędne: 1');
        self::assertSelectorTextContains('body', 'details-queued@example.test');
        self::assertSelectorTextNotContains('body', 'details-sent@example.test');
        self::assertSelectorExists('.admin-pagination');

        $this->client->request('GET', '/admin/newsletter/'.$campaign->getId().'?page=2');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'details-sent@example.test');
        self::assertSelectorTextContains('.component-fields', '3');
        self::assertSelectorTextContains('.modern-table-card .modern-card__heading', 'Wysłane: 1, oczekujące: 1, błędne: 1');
    }

    public function testNewsletterHandlerTreatsCompletedDeliveryAsIdempotent(): void
    {
        $campaign = new NewsletterCampaign();
        $campaign->setSubject('Idempotent delivery');
        $campaign->setContent('<p>Already sent</p>');
        $delivery = new NewsletterDelivery($campaign, 'already-sent@example.test');
        $delivery->markSent();
        $this->entityManager->persist($campaign);
        $this->entityManager->persist($delivery);
        $this->entityManager->flush();

        self::getContainer()->get(SendNewsletterDeliveryHandler::class)(
            new SendNewsletterDelivery((int) $delivery->getId()),
        );

        self::assertSame('sent', $delivery->getStatus());
        self::assertNotNull($delivery->getSentAt());
        self::assertFalse($this->entityManager->getConnection()->isTransactionActive());
    }

    public function testNewsletterQueueActionDoesNotDuplicateExistingDeliveries(): void
    {
        $admin = new AdminUser('newsletter-queue-lock@example.test', 'newsletter-queue-lock');
        $campaign = new NewsletterCampaign();
        $campaign->setSubject('Queue lock');
        $campaign->setContent('<p>Content</p>');
        foreach ([$admin, $campaign] as $entity) {
            $this->entityManager->persist($entity);
        }
        $this->entityManager->flush();
        $this->client->loginUser($admin, 'shopro_user');
        $page = $this->client->request('GET', '/admin/newsletter');
        $queueForm = $page->filter('form[action="/admin/newsletter/'.$campaign->getId().'/queue"]');
        self::assertCount(1, $queueForm);
        $token = (string) $queueForm->filter('input[name="_token"]')->attr('value');
        $delivery = new NewsletterDelivery($campaign, 'queue-lock@example.test');
        $this->entityManager->persist($delivery);
        $this->entityManager->flush();

        $this->client->request('POST', '/admin/newsletter/'.$campaign->getId().'/queue', ['_token' => $token]);

        self::assertResponseRedirects('/admin/newsletter');
        self::assertSame(1, $this->entityManager->getRepository(NewsletterDelivery::class)->count(['campaign' => $campaign]));
        self::assertFalse($this->entityManager->getConnection()->isTransactionActive());
    }

    public function testNewOptionalModuleStateStartsDisabled(): void
    {
        $states = self::getContainer()->get(InstalledModuleRepository::class)->synchronizeAll([
            'optional-example' => ['version' => '1.0.0', 'enabledByDefault' => false],
        ]);

        self::assertArrayHasKey('optional-example', $states);
        self::assertFalse($states['optional-example']->isEnabled());

        $this->entityManager->remove($states['optional-example']);
        $this->entityManager->flush();
    }
}
