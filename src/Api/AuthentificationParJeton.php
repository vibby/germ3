<?php

namespace App\Api;

use App\Repository\JetonApiRepository;
use App\Security\Responsable;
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
 * « Authorization: Bearer germ_… » sur /api : le jeton donne les droits de
 * son titulaire, tant qu'il est responsable. Sans session, donc sans cookie
 * ni CSRF. Chaque jeton a un débit limité.
 */
final class AuthentificationParJeton extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    /** Attribut de la requête : le jeton a le droit d'écriture. */
    public const ECRITURE = '_jeton_api_ecriture';

    public function __construct(
        private readonly JetonApiRepository $jetons,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
        private readonly RateLimiterFactory $apiLimiter,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        // La documentation est publique ; ailleurs, sans jeton, start() répond 401.
        return '/api/v1/doc' !== $request->getPathInfo() && $request->headers->has('Authorization');
    }

    public function authenticate(Request $request): Passport
    {
        if (!preg_match('/^Bearer\s+(\S+)$/', (string) $request->headers->get('Authorization'), $m)) {
            throw new CustomUserMessageAuthenticationException('En-tête Authorization attendu : « Bearer <jeton> ».');
        }
        $jeton = $this->jetons->parJeton($m[1]);
        $maintenant = $this->horloge->now();
        if (null === $jeton || !$jeton->estValable($maintenant)) {
            throw new CustomUserMessageAuthenticationException('Jeton inconnu, révoqué ou expiré.');
        }
        $personne = $jeton->getPersonne();
        if (!$personne->peutSeConnecter()) {
            throw new CustomUserMessageAuthenticationException('Le titulaire de ce jeton n’est plus responsable.');
        }
        if (!$this->apiLimiter->create('jeton-'.$jeton->getId())->consume()->isAccepted()) {
            throw new TropDeRequetes();
        }
        // Lu par les routes d'écriture (ApiEcritureController).
        $request->attributes->set(self::ECRITURE, $jeton->peutEcrire());
        // Le dernier usage, à la minute près : pas une écriture par requête.
        if (null === $jeton->getUtiliseLe() || $jeton->getUtiliseLe() < $maintenant->modify('-1 minute')) {
            $jeton->utiliser($maintenant);
            $this->em->flush();
        }

        return new SelfValidatingPassport(new UserBadge($personne->getEmail() ?? '', fn () => Responsable::de($personne)));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        if ($exception instanceof TropDeRequetes) {
            return Erreur::reponse(Response::HTTP_TOO_MANY_REQUESTS, 'Trop de requêtes avec ce jeton : réessayez dans une minute.', ['Retry-After' => '60']);
        }

        return Erreur::reponse(Response::HTTP_UNAUTHORIZED, strtr($exception->getMessageKey(), $exception->getMessageData()), ['WWW-Authenticate' => 'Bearer']);
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return Erreur::reponse(Response::HTTP_UNAUTHORIZED, 'Jeton manquant : « Authorization: Bearer <jeton> ». Un responsable crée ses jetons dans germ, page « Jetons d’accès à l’API ».', ['WWW-Authenticate' => 'Bearer']);
    }
}
