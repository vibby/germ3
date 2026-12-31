<?php

namespace App\Controller;

use App\Entity\Alert;
use App\Entity\Quarter;
use App\Planning\Remplissage\Proposition;
use App\Planning\Statut;
use App\Planning\Synchronisation\NomsInconnus;
use App\Planning\Synchronisation\PostesManquants;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Repository\AssignmentRepository;
use App\Repository\AlertRepository;
use App\Repository\PersonRepository;
use App\Repository\DutyRepository;
use App\Repository\QuarterRepository;
use App\Security\Perimetre;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

final class PlanningController extends AbstractController
{
    #[Route('/planning', name: 'accueil', methods: ['GET'])]
    public function accueil(Request $request, \App\Repository\QuarterRepository $trimestres, \App\Repository\AssignmentRepository $affectations, \App\Repository\AlertRepository $alertes, \App\Repository\DutyRepository $postes, GenerateurTrimestre $generateur, ClockInterface $horloge, NomsInconnus $inconnus, PostesManquants $manquants, Proposition $proposition, \App\Repository\PersonRepository $personnes, \App\Google\AutorisationGoogle $google, Perimetre $perimetre, TranslatorInterface $traducteur): Response
    {
        $super = $perimetre->estSuperAdmin();
        $trimestre = $request->query->has('trimestre')
            ? $trimestres->find($request->query->getInt('trimestre'))
            : $trimestres->findOneBy([], ['id' => 'DESC']);

        $aujourdhui = $horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'));
        $lignes = [];
        $passees = 0;
        $listePostes = [];
        if (null !== $trimestre) {
            $places = [];
            $listePostes = $perimetre->postes($postes->enOrdre());
            foreach ($affectations->findBy(['quarter' => $trimestre]) as $a) {
                $places[$a->getDate()->format('Y-m-d')][$a->getDuty()->getKey()][$a->getPosition()] = $a;
            }
            $ouverte = false;
            foreach ($trimestre->getSaturdays() as $date) {
                // Les semaines finies (vendredi qui suit leur samedi passé) ne sont pas affichées.
                if ($date < $aujourdhui->modify('-6 days')->format('Y-m-d')) {
                    ++$passees;
                    continue;
                }
                // Une semaine : ses événements, chacun avec ses postes et leurs places.
                $evenements = [];
                $compte = ['places' => 0, 'confirme' => 0, 'attente' => 0, 'vide' => 0];
                foreach ($listePostes as $poste) {
                    $evenement = $poste->getEvent();
                    $jour = $poste->dateForSaturday($date);
                    $evenements[$evenement->getId()] ??= ['evenement' => $evenement, 'date' => Synchroniseur::dateLisible($jour, $request->getLocale()), 'postes' => []];
                    $cases = [];
                    for ($p = 0; $p < $poste->getPlaces(); ++$p) {
                        $a = $places[$jour][$poste->getKey()][$p] ?? null;
                        $cases[] = $a;
                        // Une note (« Baptême »…) n'est pas une place à tenir.
                        if (true === $a?->isNote()) {
                            continue;
                        }
                        ++$compte['places'];
                        match (true) {
                            null === $a?->getPerson() || Statut::Refuse === $a->getStatus() => ++$compte['vide'],
                            Statut::Confirme === $a->getStatus() => ++$compte['confirme'],
                            default => ++$compte['attente'],
                        };
                    }
                    $evenements[$evenement->getId()]['postes'][] = ['poste' => $poste, 'places' => $cases];
                }
                // La semaine en cours (jusqu'au vendredi qui suit son samedi), ou sinon la prochaine, est ouverte.
                $ouvrir = !$ouverte && $date >= $aujourdhui->modify('-6 days')->format('Y-m-d');
                $ouverte = $ouverte || $ouvrir;
                $lignes[] = [
                    'date' => Synchroniseur::dateLisible($date, $request->getLocale()),
                    'semaine' => self::semaine($date, $request->getLocale(), $traducteur),
                    'jour' => $date,
                    'a_venir' => $date >= $aujourdhui->format('Y-m-d'),
                    'ouverte' => $ouvrir,
                    'compte' => $compte,
                    'evenements' => array_values($evenements),
                ];
            }
        }

        $suivant = null === $trimestre ? null : $generateur->periodeSuivante($trimestre);

        return $this->render('planning/accueil.html.twig', [
            'trimestre' => $trimestre,
            'postes' => $listePostes,
            'suivant' => $suivant,
            'suivant_proche' => $suivant?->estProche($aujourdhui) ?? false,
            'suivant_existe' => null === $trimestre ? null : $generateur->dejaGenere($trimestre),
            'lignes' => $lignes,
            'selecteur_pret' => null !== $trimestre && !$trimestre->isLinked() && $google->selecteurPret(),
            'passees' => $passees,
            // Reconnaître un nom, donner un rôle : des fiches de personnes, donc pour un super admin.
            'inconnus' => null === $trimestre || !$super ? [] : $inconnus->du($trimestre),
            'manquants' => null === $trimestre || !$super ? [] : $manquants->du($trimestre),
            'a_remplir' => null !== $trimestre && self::resteARemplir($proposition->placesLibres($trimestre, $aujourdhui), $listePostes),
            'personnes' => $super ? $personnes->findBy([], ['name' => 'ASC']) : [],
            'alertes' => null === $trimestre ? [] : $perimetre->alertes($alertes->findBy(['quarter' => $trimestre, 'handledAt' => null], ['id' => 'DESC'])),
            'super' => $super,
            'departement' => $perimetre->departement(),
        ]);
    }

    #[Route('/alertes/{id}/traiter', name: 'alerte_traiter', methods: ['POST'])]
    public function traiterAlerte(\App\Entity\Alert $alerte, Request $request, EntityManagerInterface $em, Perimetre $perimetre): Response
    {
        if (!$this->isCsrfTokenValid('alerte', (string) $request->request->get('_token')) || [] === $perimetre->alertes([$alerte])) {
            throw $this->createAccessDeniedException();
        }
        $alerte->handle();
        $em->flush();

        return $this->redirectToRoute('accueil', ['trimestre' => $alerte->getQuarter()?->getId()]);
    }

    /**
     * @param array<string, array<int, int>> $libres  date => id du poste => places libres
     * @param list<\App\Entity\Duty>       $postes
     */
    private static function resteARemplir(array $libres, array $postes): bool
    {
        foreach ($libres as $parPoste) {
            foreach ($postes as $poste) {
                if (($parPoste[$poste->getId()] ?? 0) > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /** « Semaine du 2 janvier 2027 », « Semaine du 1er mai 2027 ». */
    private static function semaine(string $samedi, string $langue, TranslatorInterface $traducteur): string
    {
        if ('fr' !== $langue) {
            return $traducteur->trans('Week of %date%', ['%date%' => \App\Langue\Dates::complete($samedi, $langue)]);
        }
        static $mois = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $d = new \DateTimeImmutable($samedi);
        $jour = (int) $d->format('j');

        return sprintf('Semaine du %s %s %s', 1 === $jour ? '1er' : $jour, $mois[(int) $d->format('n')], $d->format('Y'));
    }
}
