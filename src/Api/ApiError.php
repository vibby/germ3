<?php

namespace App\Api;

use App\Language\Translatable;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Under /api, every error is JSON: {"error": {"code": 404, "message": "…"}}.
 * Never an HTML page, nor an internal detail for a 500 error.
 */
#[AsEventListener(event: 'kernel.exception', priority: 10)]
final class ApiError
{
    public function __construct(private readonly \Symfony\Bundle\SecurityBundle\Security $security)
    {
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $fields  for a 422: the message of each faulty field
     */
    public static function response(int $code, string $message, array $headers = [], array $fields = []): JsonResponse
    {
        $error = ['code' => $code, 'message' => $message];
        if ([] !== $fields) {
            $error['fields'] = $fields;
        }

        return new JsonResponse(['error' => $error], $code, $headers);
    }

    public function __invoke(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api/')) {
            return;
        }
        $e = $event->getThrowable();
        // Without a token, the firewall answers 401 (TokenAuthenticator::start).
        if ($e instanceof AccessDeniedException && null === $this->security->getUser()) {
            return;
        }
        $response = match (true) {
            $e instanceof InvalidInput => self::response(422, $e->getMessage(), [], $e->fields),
            $e instanceof AccessDeniedException => self::response(Response::HTTP_FORBIDDEN, 'Outside your rights: this data is reserved for super admins, or for another department.'),
            $e instanceof HttpExceptionInterface && 404 === $e->getStatusCode() && null !== $newOne = self::renamed($event->getRequest()->getPathInfo()) => self::response(Response::HTTP_GONE, sprintf('The API is now in English: this address is now %s. See the documentation, /api/v1/doc.', $newOne)),
            $e instanceof HttpExceptionInterface => self::response($e->getStatusCode(), match ($e->getStatusCode()) {
                404 => '' !== $e->getMessage() && !str_starts_with($e->getMessage(), 'No route') && !str_contains($e->getMessage(), 'object not found') ? $e->getMessage() : 'Not found.',
                405 => 'Method not allowed on this address: see the documentation, /api/v1/doc.',
                default => '' !== $e->getMessage() ? $e->getMessage() : Response::$statusTexts[$e->getStatusCode()] ?? 'Error.',
            }, self::headers($e->getHeaders())),
            // A schedule rule refused further on ("does not have the role"…).
            $e instanceof \DomainException => self::response(422, Translatable::inEnglish(Translatable::of($e))),
            default => self::response(Response::HTTP_INTERNAL_SERVER_ERROR, 'Internal error.'),
        };
        $event->setResponse($response);
    }

    /** The French addresses of the API before it was in English (answered 410). */
    private const RENAMED = [
        'moi/services' => 'me/services', 'moi' => 'me', 'trimestres' => 'quarters', 'planning/places' => 'schedule/assignments',
        'planning/affectations' => 'schedule/assignments', 'planning' => 'schedule', 'postes' => 'duties', 'evenements' => 'events',
        'lieux' => 'venues', 'departements' => 'departments', 'personnes' => 'people',
    ];

    /** The English address of a former French one, or null. */
    private static function renamed(string $path): ?string
    {
        foreach (self::RENAMED as $old => $new) {
            if (preg_match('#^/api/v1/'.preg_quote($old, '#').'(?=/|$)(.*)$#', $path, $m)) {
                return '/api/v1/'.$new.strtr($m[1], ['/personne' => '/person', '/statut' => '/status', '/remplacement' => '/replacement']);
            }
        }

        return null;
    }

    /**
     * @param array<mixed> $headers
     *
     * @return array<string, string>
     */
    private static function headers(array $headers): array
    {
        $strings = [];
        foreach ($headers as $name => $value) {
            $strings[(string) $name] = \is_scalar($value) ? (string) $value : '';
        }

        return $strings;
    }
}
