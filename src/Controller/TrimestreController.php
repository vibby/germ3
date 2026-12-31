<?php

namespace App\Controller;

use App\Entity\Trimestre;
use App\Google\AutorisationGoogle;
use App\Langue\Phrases;
use App\Langue\Traduisible;
use App\Planning\Cycle\CycleTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Planning\Synchronisation\Rapport;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Repository\TrimestreRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

final class TrimestreController extends AbstractController
{
    public function __construct(
        private readonly TrimestreRepository $trimestres,
        private readonly Synchroniseur $synchroniseur,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/trimestres', name: 'trimestres', methods: ['GET'])]
    public function liste(AutorisationGoogle $google, #[Autowire('%env(bool:GERM_OUTILS_DEV)%')] bool $outilsDev, GenerateurTrimestre $generateur, CycleTrimestre $cycle): Response
    {
        $periodeDuCycle = PeriodeTrimestre::prochainApres($cycle->aujourdhui());
        $prochain = $generateur->prochainePeriode();
        // Le trimestre juste avant, s'il est relié : le nouveau Sheet peut reprendre sa mise en page et ses responsables.
        $precedent = $generateur->trimestreDe($prochain->precedent());

        return $this->render('trimestres/liste.html.twig', [
            'outils_dev' => $outilsDev,
            'trimestres' => $this->trimestres->findBy([], ['id' => 'DESC']),
            'prochain' => $prochain,
            'modele' => null !== $precedent && $precedent->estRelie() ? $precedent : null,
            'google_configure' => $google->estConfiguree(),
            'google_connecte' => $google->estConnectee(),
            'selecteur_pret' => $google->selecteurPret(),
            'cycle' => [
                'periode' => $periodeDuCycle,
                'actif' => $cycle->estActif(),
                'etapes' => $cycle->calendrier($periodeDuCycle),
                'rattrapage' => CycleTrimestre::RATTRAPAGE_JOURS,
            ],
        ]);
    }

    #[Route('/trimestres', name: 'trimestre_ajouter', methods: ['POST'])]
    public function ajouter(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('trimestre', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $libelle = trim((string) $request->request->get('libelle'));
        $id = Trimestre::identifiantDepuisAdresse((string) $request->request->get('adresse'));
        if ('' === $libelle || null === $id) {
            $this->addFlash('erreur', 'Indiquez un nom et choisissez le Google Sheet dans Google Drive.');

            return $this->redirectToRoute('trimestres');
        }
        if (null !== $this->trimestres->findOneBy(['spreadsheetId' => $id])) {
            $this->addFlash('erreur', 'Ce Google Sheet est déjà relié à un trimestre.');

            return $this->redirectToRoute('trimestres');
        }

        $trimestre = new Trimestre($libelle, $id);
        $this->em->persist($trimestre);
        $this->em->flush();
        try {
            $this->addFlash('succes', self::resume($this->synchroniseur->tirer($trimestre)));
        } catch (\DomainException $e) {
            // Ses dates sont déjà celles d'un autre trimestre : il n'est pas gardé.
            $this->em->clear();
            $this->em->remove($this->trimestres->find($trimestre->getId()));
            $this->em->flush();
            $this->addFlash('erreur', t('Ce Google Sheet n’est pas relié : %erreur%', ['%erreur%' => Traduisible::de($e)]));

            return $this->redirectToRoute('trimestres');
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('La lecture du Google Sheet a échoué : %erreur%', ['%erreur%' => Traduisible::de($e)]));
        }

        return $this->redirectToRoute('accueil', ['trimestre' => $trimestre->getId()]);
    }

    #[Route('/trimestres/vierge', name: 'trimestre_vierge', methods: ['POST'])]
    public function creerVierge(Request $request, GenerateurTrimestre $generateur): Response
    {
        if (!$this->isCsrfTokenValid('vierge', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $periode = $generateur->prochainePeriode();
        // Un double envoi du formulaire ne doit pas créer aussi le trimestre d'après.
        if ($periode->code() !== $request->request->get('periode')) {
            $this->addFlash('erreur', 'Ce trimestre a déjà un Google Sheet, ou la page n’était plus à jour. Vérifiez la liste avant de recommencer.');

            return $this->redirectToRoute('trimestres');
        }
        try {
            $nouveau = $generateur->genererVierge($periode);
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('Le Google Sheet vierge n’a pas pu être créé : %erreur%', ['%erreur%' => Traduisible::de($e)]));

            return $this->redirectToRoute('trimestres');
        }

        return $this->annoncerLeNouveau($nouveau);
    }

    #[Route('/trimestres/cycle/automatisme', name: 'cycle_automatisme', methods: ['POST'])]
    public function automatisme(Request $request, CycleTrimestre $cycle): Response
    {
        if (!$this->isCsrfTokenValid('cycle', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $actif = '1' === $request->request->get('actif');
        $cycle->activer($actif);
        $this->addFlash('succes', $actif
            ? 'Automatisme activé : la tâche horaire lancera les étapes à leur date.'
            : 'Automatisme suspendu : les étapes ne se lancent plus qu’à la main.');

        return $this->redirect($this->generateUrl('trimestres').'#cycle');
    }

    #[Route('/trimestres/cycle/{periode}/{etape}', name: 'cycle_lancer', methods: ['POST'], requirements: ['periode' => '\\d{4}-T[1-4]', 'etape' => '[a-z]+'])]
    public function lancerEtape(string $periode, string $etape, Request $request, CycleTrimestre $cycle): Response
    {
        if (!$this->isCsrfTokenValid('cycle', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        [$annee, $numero] = explode('-T', $periode);
        try {
            $this->addFlash('succes', $cycle->lancer($etape, new PeriodeTrimestre((int) $annee, (int) $numero)));
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('L’étape n’a pas abouti : %erreur%', ['%erreur%' => Traduisible::de($e)]));
        }

        return $this->redirect($this->generateUrl('trimestres').'#cycle');
    }

    #[Route('/trimestres/{id}/delier', name: 'trimestre_delier', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delier(Trimestre $trimestre, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('delier_'.$trimestre->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if ($trimestre->estRelie()) {
            $trimestre->delier();
            // Les copies des cellules ne servaient qu'à comparer avec le Sheet.
            $this->em->createQuery('DELETE FROM App\Entity\CelluleSynchronisee c WHERE c.trimestre = :t')->setParameter('t', $trimestre)->execute();
            $this->em->flush();
            $this->addFlash('succes', t('%trimestre% est délié de son Google Sheet : le planning reste dans germ, et plus rien n’est lu ni écrit dans le fichier, qui n’est pas supprimé.', ['%trimestre%' => $trimestre->getLibelle()]));
        }

        return $this->redirectToRoute('accueil', ['trimestre' => $trimestre->getId()]);
    }

    /**
     * Un trimestre délié reprend ses dates dans un autre Google Sheet : le fichier
     * est lu entièrement et devient la source du planning.
     */
    #[Route('/trimestres/{id}/relier', name: 'trimestre_relier', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function relier(Trimestre $trimestre, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('relier_'.$trimestre->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $id = Trimestre::identifiantDepuisAdresse((string) $request->request->get('adresse'));
        $retour = $this->redirectToRoute('accueil', ['trimestre' => $trimestre->getId()]);
        if ($trimestre->estRelie() || null === $id) {
            $this->addFlash('erreur', $trimestre->estRelie() ? 'Ce trimestre est déjà relié : déliez-le d’abord.' : 'Choisissez le Google Sheet dans Google Drive.');

            return $retour;
        }
        if (null !== $this->trimestres->findOneBy(['spreadsheetId' => $id])) {
            $this->addFlash('erreur', 'Ce Google Sheet est déjà relié à un trimestre.');

            return $retour;
        }

        $trimestre->relier($id);
        $this->em->flush();
        try {
            $rapport = $this->synchroniseur->tirer($trimestre);
        } catch (\Throwable $e) {
            // Rien n'a été repris du fichier : le trimestre reste délié.
            $this->em->clear();
            $this->trimestres->find($trimestre->getId())->delier();
            $this->em->flush();
            $this->addFlash('erreur', $e instanceof \DomainException ? t('Ce Google Sheet n’est pas relié : %erreur%', ['%erreur%' => Traduisible::de($e)]) : t('Ce Google Sheet n’est pas relié : sa lecture a échoué, %erreur%', ['%erreur%' => Traduisible::de($e)]));

            return $retour;
        }
        // Les places de samedis que le nouveau fichier n'a pas disparaissent : pas de rappel pour elles.
        $samedis = $trimestre->getSamedis();
        foreach ($this->em->getRepository(\App\Entity\Affectation::class)->findBy(['trimestre' => $trimestre]) as $place) {
            if (!\in_array($place->getPoste()->samediDe($place->getDate()->format('Y-m-d')), $samedis, true)) {
                $this->em->remove($place);
            }
        }
        $this->em->flush();
        $this->addFlash('succes', new Phrases(t('%trimestre% est relié au nouveau Google Sheet.', ['%trimestre%' => $trimestre->getLibelle()]), self::resume($rapport)));

        return $retour;
    }

    #[Route('/trimestres/{id}/synchroniser', name: 'trimestre_synchroniser', methods: ['POST'])]
    public function synchroniser(Trimestre $trimestre, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('synchroniser', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        return $this->synchroniserEtRevenir($trimestre);
    }

    #[Route('/trimestres/{id}/suivant', name: 'trimestre_suivant', methods: ['POST'])]
    public function genererLeSuivant(Trimestre $trimestre, Request $request, GenerateurTrimestre $generateur): Response
    {
        if (!$this->isCsrfTokenValid('suivant', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        try {
            $nouveau = $generateur->generer($trimestre);
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('Le Google Sheet du trimestre suivant n’a pas pu être préparé : %erreur%', ['%erreur%' => Traduisible::de($e)]));

            return $this->redirectToRoute('accueil', ['trimestre' => $trimestre->getId()]);
        }

        return $this->annoncerLeNouveau($nouveau);
    }

    private function annoncerLeNouveau(Trimestre $nouveau): Response
    {
        $this->addFlash('succes', t(
            'Le Google Sheet « %trimestre% » est prêt, à la racine de votre Google Drive. Rangez-le avec les autres et partagez-le avec les responsables.',
            ['%trimestre%' => $nouveau->getLibelle()],
        ));

        return $this->redirectToRoute('accueil', ['trimestre' => $nouveau->getId()]);
    }

    private function synchroniserEtRevenir(Trimestre $trimestre): Response
    {
        try {
            $this->addFlash('succes', self::resume($this->synchroniseur->tirer($trimestre)));
        } catch (\Throwable $e) {
            $this->addFlash('erreur', t('La lecture du Google Sheet a échoué : %erreur%', ['%erreur%' => Traduisible::de($e)]));
        }

        return $this->redirectToRoute('accueil', ['trimestre' => $trimestre->getId()]);
    }

    public static function resume(Rapport $rapport): Phrases
    {
        return new Phrases(
            match (true) {
                $rapport->premiereSynchro => 'Planning importé depuis le Google Sheet.',
                [] === $rapport->changements => 'Synchronisé : aucun changement dans le Google Sheet.',
                default => t('Synchronisé : %n% changement(s) repris du Google Sheet.', ['%n%' => \count($rapport->changements)]),
            },
            [] === $rapport->alertes ? null : t('%n% point(s) à vérifier.', ['%n%' => \count($rapport->alertes)]),
        );
    }
}
