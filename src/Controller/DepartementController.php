<?php

namespace App\Controller;

use App\Entity\Departement;
use App\Entity\Personne;
use App\Entity\Poste;
use App\Repository\DepartementRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/**
 * Les départements, sur la page Postes : chacun a ses postes, et des
 * responsables qui ne remplissent que ceux-là. Réservé aux super admins.
 */
#[Route('/postes/departements')]
final class DepartementController extends AbstractController
{
    public function __construct(
        private readonly DepartementRepository $departements,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('', name: 'departement_ajouter', methods: ['POST'])]
    public function ajouter(Request $request): Response
    {
        $this->verifier($request);
        $nom = self::nom($request);
        if (null !== ($erreur = $this->erreur($nom, null))) {
            return $this->retour('erreur', $erreur);
        }
        $this->em->persist(new Departement($nom));
        $this->em->flush();

        return $this->retour('succes', t('Le département « %nom% » est créé. Rattachez-lui des postes, puis des responsables depuis leur fiche.', ['%nom%' => $nom]));
    }

    #[Route('/{id}', name: 'departement_renommer', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function renommer(Departement $departement, Request $request): Response
    {
        $this->verifier($request);
        $nom = self::nom($request);
        if (null !== ($erreur = $this->erreur($nom, $departement))) {
            return $this->retour('erreur', $erreur);
        }
        $departement->renommer($nom);
        $this->em->flush();

        return $this->retour('succes', t('Le département s’appelle maintenant « %nom% ».', ['%nom%' => $nom]));
    }

    #[Route('/{id}/supprimer', name: 'departement_supprimer', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function supprimer(Departement $departement, Request $request): Response
    {
        $this->verifier($request);
        // Sans département, un responsable deviendrait super admin : on ne le fait pas en silence.
        $responsables = $this->em->getRepository(Personne::class)->count(['departement' => $departement]);
        if ($responsables > 0) {
            return $this->retour('erreur', t('Le département « %nom% » a encore %n% responsable(s). Changez d’abord leur département, ou retirez-les du groupe admin, depuis leur fiche.', ['%nom%' => $departement->getNom(), '%n%' => $responsables]));
        }
        $nom = $departement->getNom();
        $this->em->createQuery('UPDATE '.Poste::class.' p SET p.departement = NULL WHERE p.departement = :d')->execute(['d' => $departement]);
        $this->em->remove($departement);
        $this->em->flush();

        return $this->retour('succes', t('Le département « %nom% » est supprimé. Ses postes n’ont plus de département : seuls les super admins les remplissent.', ['%nom%' => $nom]));
    }

    private function verifier(Request $request): void
    {
        if (!$this->isCsrfTokenValid('departement', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }

    private static function nom(Request $request): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $request->request->get('nom')));
    }

    private function erreur(string $nom, ?Departement $departement): string|TranslatableInterface|null
    {
        return match (true) {
            '' === $nom => 'Indiquez le nom du département.',
            mb_strlen($nom) > Departement::LONGUEUR_MAX => t('Un nom de département ne dépasse pas %n% caractères.', ['%n%' => Departement::LONGUEUR_MAX]),
            null !== $this->departements->nomme($nom, $departement) => t('Le département « %nom% » existe déjà.', ['%nom%' => $nom]),
            default => null,
        };
    }

    private function retour(string $type, string|TranslatableInterface $message): Response
    {
        $this->addFlash($type, $message);

        return $this->redirectToRoute('postes', ['_fragment' => 'departements'], Response::HTTP_SEE_OTHER);
    }
}
