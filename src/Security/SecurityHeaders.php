<?php

namespace App\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * En-têtes de sécurité de toutes les pages :
 * - aucune page de germ ne peut être affichée dans le cadre d'un autre site
 *   (un bouton « Supprimer » cliqué à l'insu de l'admin) ;
 * - le navigateur ne devine pas le type d'un fichier ;
 * - l'adresse complète (qui peut porter un jeton) n'est pas transmise aux autres sites ;
 * - en HTTPS, le navigateur n'essaie plus jamais HTTP pendant un an.
 * Une page qui a déjà choisi un de ces en-têtes le garde.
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
