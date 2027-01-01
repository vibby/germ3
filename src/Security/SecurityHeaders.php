<?php

namespace App\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Security headers on every page:
 * - no germ page can be shown inside another site's frame
 *   (a "Delete" button clicked without the admin knowing);
 * - the browser does not guess a file's type;
 * - the full address (which may carry a token) is not passed on to other sites;
 * - over HTTPS, the browser never tries HTTP again for a year.
 * A page that has already chosen one of these headers keeps it.
 */
#[AsEventListener(event: KernelEvents::RESPONSE)]
final class SecurityHeaders
{
    public function __invoke(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $headers = $event->getResponse()->headers;
        $defaults = [
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "frame-ancestors 'none'",
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ];
        if ($event->getRequest()->isSecure()) {
            $defaults['Strict-Transport-Security'] = 'max-age=31536000';
        }
        foreach ($defaults as $name => $value) {
            if (!$headers->has($name)) {
                $headers->set($name, $value);
            }
        }
    }
}
