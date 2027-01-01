<?php

namespace App\Controller\Admin;

use App\Entity\ApiToken;
use App\Entity\Person;
use App\Repository\ApiTokenRepository;
use App\Security\AdminUser;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/**
 * The logged-in coordinator's API tokens: they create and revoke them.
 * A token is shown only once, when it is created; only its fingerprint is kept.
 */
final class ApiTokenController extends AbstractController
{
    /** Durations offered, in days. */
    public const DURATIONS = [30 => '30 jours', 90 => '3 mois', 365 => '1 an'];

    public function __construct(
        private readonly \App\Repository\ApiTokenRepository $tokens,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(['fr' => '/jetons-api', 'en' => '/en/api-tokens', 'de' => '/de/api-token', 'es' => '/es/tokens-api', 'pt' => '/pt/tokens-api'], name: 'api_tokens', methods: ['GET', 'POST'])]
    public function list(Request $request): Response
    {
        $person = $this->owner();
        $new = $error = null;
        $input = ['name' => '', 'duration' => 90, 'write' => false];
        if (null !== $person && $request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('api_token', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $input = ['name' => trim((string) preg_replace('/\s+/u', ' ', (string) $request->request->get('name'))), 'duration' => (int) $request->request->get('duration'), 'write' => $request->request->getBoolean('write')];
            $error = match (true) {
                '' === $input['name'] => 'Give the token a name: what will it be used for?',
                mb_strlen($input['name']) > 100 => 'The name is at most 100 characters.',
                !isset(self::DURATIONS[$input['duration']]) => 'Choose a duration.',
                default => null,
            };
            if (null === $error) {
                $new = \App\Entity\ApiToken::PREFIX.rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');
                $now = $this->clock->now();
                $this->em->persist(new \App\Entity\ApiToken($person, $input['name'], $new, $now, $now->modify(sprintf('+%d days', $input['duration'])), $input['write']));
                $this->em->flush();
                $input = ['name' => '', 'duration' => 90, 'write' => false];
            }
        }

        $response = $this->render('api_tokens/list.html.twig', [
            'tokens' => null === $person ? [] : $this->tokens->de($person),
            'without_record' => null === $person,
            'new' => $new,
            'error' => $error,
            'input' => $input,
            'durations' => self::DURATIONS,
            'now' => $this->clock->now(),
        ], new Response(status: null === $error ? 200 : 422));
        // The token shown must stay in no cache.
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    #[Route(['fr' => '/jetons-api/{id}/revoquer', 'en' => '/en/api-tokens/{id}/revoke', 'de' => '/de/api-token/{id}/widerrufen', 'es' => '/es/tokens-api/{id}/revocar', 'pt' => '/pt/tokens-api/{id}/revogar'], name: 'api_token_revoke', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function revoke(\App\Entity\ApiToken $token, Request $request): Response
    {
        if ($token->getPerson() !== $this->owner() || !$this->isCsrfTokenValid('api_token_revoke_'.$token->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->addFlash('success', t('The token “%name%” is revoked: it no longer gives access to the API.', ['%name%' => $token->getName()]));
        $this->em->remove($token);
        $this->em->flush();

        return $this->redirectToRoute('api_tokens');
    }

    /** The logged-in coordinator's record; null for the fallback account. */
    private function owner(): ?\App\Entity\Person
    {
        $user = $this->getUser();

        return $user instanceof AdminUser ? $this->em->find(\App\Entity\Person::class, $user->getId()) : null;
    }
}
