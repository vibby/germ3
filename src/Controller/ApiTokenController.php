<?php

namespace App\Controller;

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
 * Les jetons d'API du responsable connecté : il les crée et les révoque.
 * Un jeton n'est montré qu'une fois, à sa création ; seule son empreinte est gardée.
 */
final class ApiTokenController extends AbstractController
{
    /** Durées proposées, en jours. */
    public const DURATIONS = [30 => '30 jours', 90 => '3 mois', 365 => '1 an'];

    public function __construct(
        private readonly \App\Repository\ApiTokenRepository $jetons,
        private readonly EntityManagerInterface $em,
        private readonly ClockInterface $horloge,
    ) {
    }

    #[Route(['fr' => '/jetons-api', 'en' => '/en/api-tokens', 'de' => '/de/api-token', 'es' => '/es/tokens-api', 'pt' => '/pt/tokens-api'], name: 'api_tokens', methods: ['GET', 'POST'])]
    public function list(Request $request): Response
    {
        $personne = $this->owner();
        $nouveau = $erreur = null;
        $saisie = ['nom' => '', 'duree' => 90, 'ecriture' => false];
        if (null !== $personne && $request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('jeton_api', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $saisie = ['nom' => trim((string) preg_replace('/\s+/u', ' ', (string) $request->request->get('nom'))), 'duree' => (int) $request->request->get('duree'), 'ecriture' => $request->request->getBoolean('ecriture')];
            $erreur = match (true) {
                '' === $saisie['nom'] => 'Give the token a name: what will it be used for?',
                mb_strlen($saisie['nom']) > 100 => 'The name is at most 100 characters.',
                !isset(self::DURATIONS[$saisie['duree']]) => 'Choose a duration.',
                default => null,
            };
            if (null === $erreur) {
                $nouveau = \App\Entity\ApiToken::PREFIX.rtrim(strtr(base64_encode(random_bytes(30)), '+/', '-_'), '=');
                $maintenant = $this->horloge->now();
                $this->em->persist(new \App\Entity\ApiToken($personne, $saisie['nom'], $nouveau, $maintenant, $maintenant->modify(sprintf('+%d days', $saisie['duree'])), $saisie['ecriture']));
                $this->em->flush();
                $saisie = ['nom' => '', 'duree' => 90, 'ecriture' => false];
            }
        }

        $reponse = $this->render('api_tokens/list.html.twig', [
            'jetons' => null === $personne ? [] : $this->jetons->de($personne),
            'sans_fiche' => null === $personne,
            'nouveau' => $nouveau,
            'erreur' => $erreur,
            'saisie' => $saisie,
            'durees' => self::DURATIONS,
            'maintenant' => $this->horloge->now(),
        ], new Response(status: null === $erreur ? 200 : 422));
        // Le jeton affiché ne doit rester dans aucun cache.
        $reponse->headers->set('Cache-Control', 'no-store');

        return $reponse;
    }

    #[Route(['fr' => '/jetons-api/{id}/revoquer', 'en' => '/en/api-tokens/{id}/revoke', 'de' => '/de/api-token/{id}/widerrufen', 'es' => '/es/tokens-api/{id}/revocar', 'pt' => '/pt/tokens-api/{id}/revogar'], name: 'api_token_revoke', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function revoke(\App\Entity\ApiToken $jeton, Request $request): Response
    {
        if ($jeton->getPerson() !== $this->owner() || !$this->isCsrfTokenValid('revoquer_jeton_'.$jeton->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->addFlash('success', t('The token “%nom%” is revoked: it no longer gives access to the API.', ['%nom%' => $jeton->getName()]));
        $this->em->remove($jeton);
        $this->em->flush();

        return $this->redirectToRoute('api_tokens');
    }

    /** La fiche du responsable connecté ; null pour le compte de secours. */
    private function owner(): ?\App\Entity\Person
    {
        $utilisateur = $this->getUser();

        return $utilisateur instanceof AdminUser ? $this->em->find(\App\Entity\Person::class, $utilisateur->getId()) : null;
    }
}
