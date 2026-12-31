<?php

namespace App\Api;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Sous /api, toute erreur est du JSON : {"erreur": {"code": 404, "message": "…"}}.
 * Jamais de page HTML, ni de détail interne pour une erreur 500.
 */
#[AsEventListener(event: 'kernel.exception', priority: 10)]
final class Erreur
{
    public function __construct(private readonly \Symfony\Bundle\SecurityBundle\Security $securite)
    {
    }

    /** @param array<string, string> $entetes */
    public static function reponse(int $code, string $message, array $entetes = []): JsonResponse
    {
        return new JsonResponse(['erreur' => ['code' => $code, 'message' => $message]], $code, $entetes);
    }

    public function __invoke(ExceptionEvent $evenement): void
    {
        if (!str_starts_with($evenement->getRequest()->getPathInfo(), '/api/')) {
            return;
        }
        $e = $evenement->getThrowable();
        // Sans jeton, le pare-feu répond 401 (AuthentificationParJeton::start).
        if ($e instanceof AccessDeniedException && null === $this->securite->getUser()) {
            return;
        }
        $reponse = match (true) {
            $e instanceof AccessDeniedException => self::reponse(Response::HTTP_FORBIDDEN, 'Hors de vos droits : ces données sont réservées aux super admins, ou à un autre département.'),
            $e instanceof HttpExceptionInterface => self::reponse($e->getStatusCode(), match ($e->getStatusCode()) {
                404 => '' !== $e->getMessage() && !str_starts_with($e->getMessage(), 'No route') && !str_contains($e->getMessage(), 'object not found') ? $e->getMessage() : 'Introuvable.',
                405 => 'L’API est en lecture seule : seulement GET.',
                default => '' !== $e->getMessage() ? $e->getMessage() : Response::$statusTexts[$e->getStatusCode()] ?? 'Erreur.',
            }, $e->getHeaders()),
            default => self::reponse(Response::HTTP_INTERNAL_SERVER_ERROR, 'Erreur interne.'),
        };
        $evenement->setResponse($reponse);
    }
}
