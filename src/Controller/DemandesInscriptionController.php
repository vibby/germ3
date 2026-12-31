<?php

namespace App\Controller;

use App\Entity\DemandeInscription;
use App\Langue\Traduisible;
use App\Messagerie\DemandesInscription;
use App\Repository\PersonneRepository;
use App\Security\Responsable;
use App\Whatsapp\EnvoiRefuse;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/** Les demandes d'inscription faites sur la page publique, validées ou refusées par un responsable. */
final class DemandesInscriptionController extends AbstractController
{
    public function __construct(private readonly DemandesInscription $demandes)
    {
    }

    #[Route('/personnes/demandes/{id}/valider', name: 'demande_valider', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function valider(DemandeInscription $demande, Request $request, PersonneRepository $personnes): Response
    {
        if (!$this->isCsrfTokenValid('demande_inscription', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $idFiche = (int) $request->request->get('personne');
        $fiche = 0 === $idFiche ? null : $personnes->find($idFiche);
        $utilisateur = $this->getUser();
        try {
            $personne = $this->demandes->valider($demande, $fiche, $utilisateur instanceof Responsable ? mb_convert_case($utilisateur->getNom(), \MB_CASE_TITLE) : 'Un responsable du planning');
            $this->addFlash('succes', t('Demande validée : %nom% a reçu l’e-mail pour choisir comment recevoir les messages.', ['%nom%' => $personne->getNomComplet()]));
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('erreur', Traduisible::de($e));
        } catch (EnvoiRefuse $e) {
            $this->addFlash('erreur', t('La fiche est enregistrée, mais l’e-mail n’est pas parti : %erreur% Renvoyez l’invitation depuis la fiche.', ['%erreur%' => Traduisible::de($e)]));
        }

        return $this->redirectToRoute('personnes', ['_fragment' => 'demandes']);
    }

    #[Route('/personnes/demandes/{id}/refuser', name: 'demande_refuser', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function refuser(DemandeInscription $demande, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('demande_inscription', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->demandes->refuser($demande);
        $this->addFlash('succes', t('La demande de %nom% est refusée et effacée. Aucun e-mail n’est envoyé.', ['%nom%' => $demande->getNom()]));

        return $this->redirectToRoute('personnes', ['_fragment' => 'demandes']);
    }
}
