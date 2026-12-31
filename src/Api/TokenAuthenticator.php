<?php

namespace App\Api;

use App\Repository\ApiTokenRepository;
use App\Security\AdminUser;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * "Authorization: Bearer germ_…" on /api: the token gives its holder's
 * rights, as long as they are a coordinator. No session, so no cookie nor
 * CSRF. Each token has a limited rate.
 */
final class TokenAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    /** Request attribute: the token may write. */
    public const WRITE = '_api_token_write';

    public function __construct(
        private readonly \App\Repository\ApiTokenRepository $tokens,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
        private readonly RateLimiterFactory $apiLimiter,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        // The documentation is public; elsewhere, without a token, start() answers 401.
        return '/api/v1/doc' !== $request->getPathInfo() && $request->headers->has('Authorization');
    }

    public function authenticate(Request $request): Passport
    {
        if (!preg_match('/^Bearer\s+(\S+)$/', (string) $request->headers->get('Authorization'), $m)) {
            throw new CustomUserMessageAuthenticationException('Authorization header expected: "Bearer <token>".');
        }
        $jeton = $this->tokens->parJeton($m[1]);
        $maintenant = $this->clock->now();
        if (null === $jeton || !$jeton->isValid($maintenant)) {
            throw new CustomUserMessageAuthenticationException('Unknown, revoked or expired token.');
        }
        $personne = $jeton->getPerson();
        if (!$personne->canLogIn()) {
            throw new CustomUserMessageAuthenticationException('The holder of this token is no longer a coordinator.');
        }
        if (!$this->apiLimiter->create('jeton-'.$jeton->getId())->consume()->isAccepted()) {
            throw new TooManyRequests();
        }
        // Read by the write routes (ApiWriteController).
        $request->attributes->set(self::WRITE, $jeton->canWrite());
        // The last use, to the minute: not one write per request.
        if (null === $jeton->getUsedAt() || $jeton->getUsedAt() < $maintenant->modify('-1 minute')) {
            $jeton->use($maintenant);
            $this->em->flush();
        }

        return new SelfValidatingPassport(new UserBadge($personne->getEmail() ?? '', fn () => AdminUser::of($personne)));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        if ($exception instanceof TooManyRequests) {
            return ApiError::response(Response::HTTP_TOO_MANY_REQUESTS, 'Too many requests with this token: try again in a minute.', ['Retry-After' => '60']);
        }

        return ApiError::response(Response::HTTP_UNAUTHORIZED, strtr($exception->getMessageKey(), $exception->getMessageData()), ['WWW-Authenticate' => 'Bearer']);
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return ApiError::response(Response::HTTP_UNAUTHORIZED, 'Missing token: "Authorization: Bearer <token>". A coordinator creates their tokens in germ, page "My API access tokens".', ['WWW-Authenticate' => 'Bearer']);
    }
}
