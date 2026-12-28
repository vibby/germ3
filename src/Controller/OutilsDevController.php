<?php

namespace App\Controller;

use App\Entity\Affectation;
use App\Entity\Alerte;
use App\Entity\CelluleSynchronisee;
use App\Entity\MessageRecu;
use App\Entity\MessageWhatsapp;
use App\Entity\Personne;
use App\Entity\Trimestre;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Outils de développement, actifs seulement avec GERM_OUTILS_DEV=1.
 */
final class OutilsDevController extends AbstractController
{
    /** Dans l'ordre où on peut les supprimer. Les postes, les réglages et le compte Google restent. */
    private const A_VIDER = [MessageRecu::class, MessageWhatsapp::class, Affectation::class, CelluleSynchronisee::class, Alerte::class, Trimestre::class, Personne::class];

    public function __construct(
        #[Autowire('%env(bool:GERM_OUTILS_DEV)%')] private readonly bool $actifs,
    ) {
    }

    #[Route('/dev/vider', name: 'dev_vider', methods: ['POST'])]
    public function vider(Request $request, EntityManagerInterface $em): Response
    {
        if (!$this->actifs) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('dev_vider', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $total = 0;
        $em->wrapInTransaction(function () use ($em, &$total): void {
            foreach (self::A_VIDER as $classe) {
                $total += $em->createQuery('DELETE FROM '.$classe)->execute();
            }
        });
        $this->addFlash('succes', sprintf('Base vidée (%d ligne(s)). Les Google Sheets n’ont pas été touchés.', $total));

        return $this->redirectToRoute('parametres');
    }
}
