<?php

namespace App\Controller\Token;

use App\Language\Languages;
use App\Messaging\TranslationReview;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The page of a person who reviews a language, without an account: the link's token is the secret.
 * What they change becomes proposals, which a super admin accepts or refuses.
 */
final class ReviewController extends AbstractController
{
    #[Route(['fr' => '/fr/relecture/{token}', 'en' => '/en/review/{token}', 'de' => '/de/pruefung/{token}', 'es' => '/es/revision/{token}', 'pt' => '/pt/revisao/{token}'], name: 'review', requirements: ['token' => '[A-Za-z0-9_-]{20,64}'], methods: ['GET', 'POST'])]
    public function review(string $token, Request $request, TranslationReview $review): Response
    {
        $link = $review->link($token);
        if (null === $link) {
            return $this->render('review/expired.html.twig', [], new Response(status: Response::HTTP_GONE));
        }
        $sent = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('review', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $sent = $review->propose($link, self::strings($request->request->all('text')), self::strings($request->request->all('comment')));
        }
        $response = $this->render('review/page.html.twig', [
            'link' => $link,
            'language' => $link->getLanguage(),
            'language_name' => Languages::NAMES[$link->getLanguage()],
            'sections' => $review->sections($link->getLanguage()),
            'sent' => $sent,
            'max' => TranslationReview::MAX_LENGTH,
            'until' => (new \IntlDateFormatter($link->getLanguage(), \IntlDateFormatter::LONG, \IntlDateFormatter::NONE, 'Europe/Paris'))->format($link->getExpiresAt()),
        ]);
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /**
     * @param array<mixed> $values
     *
     * @return array<string, string>
     */
    private static function strings(array $values): array
    {
        $strings = [];
        foreach ($values as $key => $value) {
            if (\is_string($value)) {
                $strings[(string) $key] = $value;
            }
        }

        return $strings;
    }
}
