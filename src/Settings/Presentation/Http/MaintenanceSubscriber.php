<?php

declare(strict_types=1);

namespace App\Settings\Presentation\Http;

use App\Module\Application\ModuleAvailability;
use App\Settings\Application\SettingsProvider;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Twig\Environment;

#[AsEventListener(event: 'kernel.request', priority: 0)]
final class MaintenanceSubscriber
{
    private const PREVIEW_ATTRIBUTE = '_shopro_maintenance_admin_preview';

    public function __construct(private readonly SettingsProvider $settings, private readonly Environment $twig, private readonly ModuleAvailability $modules, private readonly Security $security) {}

    public function __invoke(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) return;
        $request = $event->getRequest();
        $path = $request->getPathInfo();
        if (self::isPathSpace($path, '/install')) return;
        if (!$this->modules->isEnabled('settings') || !$this->settings->get('maintenance', false)) return;
        if (self::isPathSpace($path, '/admin') || self::isPathSpace($path, '/_') || $path === '/newsletter/unsubscribe') return;
        if ($this->security->isGranted('ROLE_ADMIN')) {
            $request->attributes->set(self::PREVIEW_ATTRIBUTE, true);
            return;
        }
        $response = new Response($this->twig->render('cms/maintenance.html.twig', [
            'message' => $this->settings->get('maintenance_message'),
            'date' => $this->settings->get('maintenance_date'),
            'time' => $this->settings->get('maintenance_time'),
        ]), Response::HTTP_SERVICE_UNAVAILABLE, ['Retry-After' => '3600']);
        self::preventCaching($response);
        $event->setResponse($response);
    }

    #[AsEventListener(event: 'kernel.response')]
    public function onResponse(ResponseEvent $event): void
    {
        if ($event->isMainRequest() && $event->getRequest()->attributes->get(self::PREVIEW_ATTRIBUTE) === true) {
            self::preventCaching($event->getResponse());
        }
    }

    private static function preventCaching(Response $response): void
    {
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->addCacheControlDirective('must-revalidate');
    }

    private static function isPathSpace(string $path, string $prefix): bool
    {
        return $path === $prefix || str_starts_with($path, $prefix.'/');
    }
}
