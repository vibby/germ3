<?php

namespace App\Controller;

use App\Demo\DonneesDeDemo;
use App\Entity\Affectation;
use App\Entity\Alerte;
use App\Entity\CelluleSynchronisee;
use App\Entity\DemandeInscription;
use App\Entity\Departement;
use App\Entity\MessageRecu;
use App\Entity\MessageWhatsapp;
use App\Entity\Personne;
use App\Entity\Trimestre;
use App\Langue\Phrases;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/**
 * Outils de développement, actifs seulement avec GERM_OUTILS_DEV=1.
 */
final class OutilsDevController extends AbstractController
{
    /** Dans l'ordre où on peut les supprimer. Les postes, les réglages et le compte Google restent. */
    private const A_VIDER = [MessageRecu::class, MessageWhatsapp::class, Affectation::class, CelluleSynchronisee::class, Alerte::class, Trimestre::class, DemandeInscription::class, Personne::class, Departement::class];

    public function __construct(
        #[Autowire('%env(bool:GERM_OUTILS_DEV)%')] private readonly bool $actifs,
        #[Autowire('%kernel.environment%')] private readonly string $environnement,
    ) {
    }

    /** Vide la base, puis charge les données de démonstration (celles de germ:demo). */
    #[Route('/dev/reinitialiser', name: 'dev_reinitialiser', methods: ['POST'])]
    public function reinitialiser(Request $request, EntityManagerInterface $em, DonneesDeDemo $demo): Response
    {
        if (!$this->actifs) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('dev_reinitialiser', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $em->wrapInTransaction(function () use ($em): void {
            foreach (self::A_VIDER as $classe) {
                $em->createQuery('DELETE FROM '.$classe)->execute();
            }
        });
        $em->clear();
        // Les comptes au mot de passe « password » en dev seulement : ailleurs, le site est public.
        $avecComptes = 'dev' === $this->environnement;
        $charge = $demo->charger($avecComptes);
        $this->addFlash('succes', new Phrases(
            t('Test data reset: %personnes% people and %services% services.', ['%personnes%' => $charge['personnes'], '%services%' => $charge['services']]),
            $avecComptes
                ? t('Login: %admin% or %responsable%, password “%mot_de_passe%”.', ['%admin%' => DonneesDeDemo::SUPER_ADMIN, '%responsable%' => DonneesDeDemo::RESPONSABLE, '%mot_de_passe%' => DonneesDeDemo::MOT_DE_PASSE])
                : 'Outside development, the demo records have no password: log in with the emergency account.',
            'The Google Sheets were not touched.',
        ));

        return $this->redirectToRoute($avecComptes ? 'connexion' : 'parametres');
    }
}
