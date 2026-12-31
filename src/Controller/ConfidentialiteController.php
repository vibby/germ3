<?php

namespace App\Controller;

use App\Confidentialite\Coordonnees;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ConfidentialiteController extends AbstractController
{
    public function __construct(private readonly Coordonnees $coordonnees)
    {
    }

    /** Page publique, demandée par Meta. Absente tant qu'on ne sait pas qui répond des données. */
    #[Route('/confidentialite', name: 'confidentialite', methods: ['GET'])]
    public function page(): Response
    {
        if (!$this->coordonnees->sontCompletes()) {
            throw $this->createNotFoundException();
        }

        return $this->render('confidentialite/page.html.twig', ['coordonnees' => $this->coordonnees]);
    }

    /** Mentions légales (éditeur, directeur de la publication, hébergeur). Absentes tant qu'elles ne sont pas toutes saisies. */
    #[Route('/mentions-legales', name: 'mentions_legales', methods: ['GET'])]
    public function mentionsLegales(): Response
    {
        if (!$this->coordonnees->mentionsCompletes()) {
            throw $this->createNotFoundException();
        }

        return $this->render('confidentialite/mentions_legales.html.twig', ['coordonnees' => $this->coordonnees]);
    }

    #[Route('/parametres/mentions-legales', name: 'parametres_mentions_legales', methods: ['POST'])]
    public function enregistrerMentions(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('mentions_legales', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $erreur = $this->coordonnees->enregistrerMentions(...array_map(
            static fn (string $champ) => trim((string) $request->request->get($champ)),
            ['directeur', 'hebergeur', 'hebergeur_adresse', 'hebergeur_telephone'],
        ));
        $succes = $this->coordonnees->mentionsCompletes()
            ? 'Mentions légales enregistrées. La page est en ligne.'
            : 'Mentions légales enregistrées. La page sera en ligne avec les coordonnées du responsable.';
        $this->addFlash(null === $erreur ? 'succes' : 'erreur', $erreur ?? $succes);

        return $this->redirectToRoute('parametres', ['_fragment' => 'confidentialite']);
    }

    #[Route('/parametres/confidentialite', name: 'parametres_confidentialite', methods: ['POST'])]
    public function enregistrer(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('confidentialite', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $erreur = $this->coordonnees->enregistrer(...array_map(
            static fn (string $champ) => trim((string) $request->request->get($champ)),
            ['responsable', 'email', 'adresse'],
        ));
        $this->addFlash(null === $erreur ? 'succes' : 'erreur', $erreur ?? 'Coordonnées enregistrées. La politique de confidentialité est en ligne.');

        return $this->redirectToRoute('parametres');
    }
}
