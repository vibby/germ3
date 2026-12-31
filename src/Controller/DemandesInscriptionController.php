<?php

namespace App\Controller;

use App\Entity\SignupRequest;
use App\Langue\Traduisible;
use App\Messagerie\DemandesInscription;
use App\Repository\PersonRepository;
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
    public function valider(\App\Entity\SignupRequest $demande, Request $request, \App\Repository\PersonRepository $personnes): Response
    {
        if (!$this->isCsrfTokenValid('demande_inscription', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $idFiche = (int) $request->request->get('personne');
        $fiche = 0 === $idFiche ? null : $personnes->find($idFiche);
        $utilisateur = $this->getUser();
        try {
            $personne = $this->demandes->valider($demande, $fiche, $utilisateur instanceof Responsable ? mb_convert_case($utilisateur->getNom(), \MB_CASE_TITLE) : 'Un responsable du planning');
            $this->addFlash('succes', t('Request approved: %nom% has received the e-mail to choose how to receive the messages.', ['%nom%' => $personne->getFullName()]));
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('erreur', Traduisible::de($e));
        } catch (EnvoiRefuse $e) {
            $this->addFlash('erreur', t('The record is saved, but the e-mail was not sent: %erreur% Resend the invitation from the record.', ['%erreur%' => Traduisible::de($e)]));
        }

        return $this->redirectToRoute('personnes', ['_fragment' => 'demandes']);
    }

    #[Route('/personnes/demandes/{id}/refuser', name: 'demande_refuser', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function refuser(\App\Entity\SignupRequest $demande, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('demande_inscription', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->demandes->refuser($demande);
        $this->addFlash('succes', t('The request from %nom% is refused and deleted. No e-mail is sent.', ['%nom%' => $demande->getName()]));

        return $this->redirectToRoute('personnes', ['_fragment' => 'demandes']);
    }
}
