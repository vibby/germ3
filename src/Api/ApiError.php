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
final class ApiError
{
    public function __construct(private readonly \Symfony\Bundle\SecurityBundle\Security $security)
    {
    }

    /**
     * @param array<string, string> $entetes
     * @param array<string, string> $champs  pour une 422 : le message de chaque champ en faute
     */
    public static function response(int $code, string $message, array $entetes = [], array $champs = []): JsonResponse
    {
        $erreur = ['code' => $code, 'message' => $message];
        if ([] !== $champs) {
            $erreur['champs'] = $champs;
        }

        return new JsonResponse(['erreur' => $erreur], $code, $entetes);
    }

    public function __invoke(ExceptionEvent $evenement): void
    {
        if (!str_starts_with($evenement->getRequest()->getPathInfo(), '/api/')) {
            return;
        }
        $e = $evenement->getThrowable();
        // Sans jeton, le pare-feu répond 401 (AuthentificationParJeton::start).
        if ($e instanceof AccessDeniedException && null === $this->security->getUser()) {
            return;
        }
        $reponse = match (true) {
            $e instanceof InvalidInput => self::response(422, $e->getMessage(), [], $e->fields),
            $e instanceof AccessDeniedException => self::response(Response::HTTP_FORBIDDEN, 'Hors de vos droits : ces données sont réservées aux super admins, ou à un autre département.'),
            $e instanceof HttpExceptionInterface => self::response($e->getStatusCode(), match ($e->getStatusCode()) {
                404 => '' !== $e->getMessage() && !str_starts_with($e->getMessage(), 'No route') && !str_contains($e->getMessage(), 'object not found') ? $e->getMessage() : 'Introuvable.',
                405 => 'Méthode non permise sur cette adresse : voyez la documentation, /api/v1/doc.',
                default => '' !== $e->getMessage() ? $e->getMessage() : Response::$statusTexts[$e->getStatusCode()] ?? 'Erreur.',
            }, $e->getHeaders()),
            // Une règle du planning refusée plus loin (« n'a pas le rôle »…).
            $e instanceof \DomainException => self::response(422, $e->getMessage()),
            default => self::response(Response::HTTP_INTERNAL_SERVER_ERROR, 'Erreur interne.'),
        };
        $evenement->setResponse($reponse);
    }
}
