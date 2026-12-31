<?php

namespace App\Controller;

use App\Language\Languages;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Change la langue de l'interface et revient sur la page d'où vient le visiteur (de ce site seulement).
 * Une simple préférence : un lien suffit, sans jeton.
 */
final class LangueController extends AbstractController
{
    #[Route('/langue/{code}', name: 'langue', requirements: ['code' => 'fr|en|de|es|pt'], methods: ['GET'])]
    public function choisir(string $code, Request $request): RedirectResponse
    {
        $retour = $this->generateUrl('presentation');
        $origine = $request->headers->get('referer');
        if (\is_string($origine)) {
            $morceaux = parse_url($origine);
            if (\is_array($morceaux) && ($morceaux['host'] ?? null) === $request->getHost() && str_starts_with($morceaux['path'] ?? '', '/') && !str_starts_with($morceaux['path'] ?? '', '//')) {
                $retour = $morceaux['path'].(isset($morceaux['query']) ? '?'.$morceaux['query'] : '');
            }
        }

        $reponse = new RedirectResponse($retour);
        $reponse->headers->setCookie(Cookie::create(Languages::COOKIE, Languages::isOffered($code) ? $code : Languages::DEFAULT)
            ->withExpires(new \DateTimeImmutable('+1 year'))
            ->withSecure($request->isSecure())
            ->withHttpOnly(true)
            ->withSameSite(Cookie::SAMESITE_LAX));

        return $reponse;
    }
}
