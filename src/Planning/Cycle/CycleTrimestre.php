<?php

namespace App\Planning\Cycle;

use App\Planning\Trimestre\PeriodeTrimestre;
use App\Reglages\Reglages;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Les étapes qui préparent chaque trimestre, à une date fixe avant son
 * premier jour (le 1er janvier, avril, juillet ou octobre). La tâche horaire
 * exécute chaque étape une fois, dans l'ordre, et rattrape une étape manquée
 * de quelques jours.
 */
final class CycleTrimestre
{
    /** code => [jours avant le début du trimestre, libellé] */
    public const ETAPES = [
        'sheet' => [90, 'Create the quarter’s Google Sheet'],
        'disponibilites' => [30, 'Send everyone the link to their availability'],
        'planning' => [15, 'Fill the schedule with the availability'],
        'sabbats' => [15, 'Send everyone their services for the quarter'],
    ];

    /** Au-delà, une étape non faite n'est plus lancée seule : un responsable décide. */
    public const RATTRAPAGE_JOURS = 7;

    private const REGLAGE_ACTIF = 'cycle_actif';
    private const REGLAGE_ETAT = 'cycle_etat';

    /** @var array<string, EtapeDuCycle> */
    private array $actions = [];

    /** @param iterable<EtapeDuCycle> $actions */
    public function __construct(
        private readonly Reglages $reglages,
        private readonly ClockInterface $horloge,
        #[AutowireIterator(EtapeDuCycle::class)] iterable $actions,
    ) {
        foreach ($actions as $action) {
            $this->actions[$action->code()] = $action;
        }
    }

    public function estActif(): bool
    {
        return '1' === $this->reglages->lire(self::REGLAGE_ACTIF);
    }

    public function activer(bool $actif): void
    {
        $this->reglages->ecrire(self::REGLAGE_ACTIF, $actif ? '1' : '0');
    }

    public function aujourdhui(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->horloge->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
    }

    /**
     * Les étapes du prochain trimestre, avec leur date et leur état :
     * faite, erreur, due, a_venir, manquee ou bientot (pas encore programmée dans germ).
     *
     * @return list<array{code: string, libelle: string, date: \DateTimeImmutable, etat: string, le: ?\DateTimeImmutable, detail: ?string}>
     */
    public function calendrier(PeriodeTrimestre $periode, ?\DateTimeImmutable $aujourdhui = null): array
    {
        $aujourdhui ??= $this->aujourdhui();
        $memoire = $this->etat()[$periode->code()] ?? [];
        $etapes = [];
        foreach (self::ETAPES as $code => [$jours, $libelle]) {
            $date = $periode->debut()->modify(sprintf('-%d days', $jours));
            $note = $memoire[$code] ?? null;
            $etat = match (true) {
                isset($note['faite']) => 'faite',
                !isset($this->actions[$code]) => 'bientot',
                $date > $aujourdhui => 'a_venir',
                $date < $aujourdhui->modify(sprintf('-%d days', self::RATTRAPAGE_JOURS)) => isset($note['erreur']) ? 'erreur' : 'manquee',
                isset($note['erreur']) => 'erreur',
                default => 'due',
            };
            $etapes[] = [
                'code' => $code,
                'libelle' => $libelle,
                'date' => $date,
                'etat' => $etat,
                'le' => isset($note['le']) ? new \DateTimeImmutable($note['le']) : null,
                'detail' => $note['faite'] ?? $note['erreur'] ?? null,
            ];
        }

        return $etapes;
    }

    /**
     * Passage de la tâche horaire : lance, dans l'ordre, les étapes dues du
     * prochain trimestre. Une étape en erreur arrête les suivantes ; elle est
     * relancée au passage suivant.
     *
     * @return array{faites: list<string>, erreurs: list<string>}
     */
    public function passer(?\DateTimeImmutable $aujourdhui = null): array
    {
        $resultat = ['faites' => [], 'erreurs' => []];
        if (!$this->estActif()) {
            return $resultat;
        }
        $aujourdhui ??= $this->aujourdhui();
        $periode = PeriodeTrimestre::prochainApres($aujourdhui);
        foreach ($this->calendrier($periode, $aujourdhui) as $etape) {
            if ('a_venir' === $etape['etat']) {
                break;
            }
            if (!\in_array($etape['etat'], ['due', 'erreur'], true) || $etape['date'] < $aujourdhui->modify(sprintf('-%d days', self::RATTRAPAGE_JOURS))) {
                continue;
            }
            try {
                $resultat['faites'][] = $periode->libelle().' : '.$this->lancer($etape['code'], $periode);
            } catch (\Throwable $e) {
                $resultat['erreurs'][] = $periode->libelle().', '.mb_strtolower(\App\Langue\Traduisible::francais($etape['libelle'])).' : '.$e->getMessage();
                break;
            }
        }

        return $resultat;
    }

    /** Lance une étape, à la main ou par la tâche horaire, et note le résultat. */
    public function lancer(string $code, PeriodeTrimestre $periode): string
    {
        $action = $this->actions[$code] ?? throw new \InvalidArgumentException('Cette étape n’est pas encore programmée dans germ.');
        try {
            $resume = $action->executer($periode);
        } catch (\Throwable $e) {
            $this->noter($periode, $code, ['erreur' => $e->getMessage()]);
            throw $e;
        }
        $this->noter($periode, $code, ['faite' => $resume]);

        return $resume;
    }

    /** @return array<string, array<string, array{le?: string, faite?: string, erreur?: string}>> */
    private function etat(): array
    {
        $etat = json_decode((string) $this->reglages->lire(self::REGLAGE_ETAT), true);

        return \is_array($etat) ? $etat : [];
    }

    /** @param array{faite?: string, erreur?: string} $note */
    private function noter(PeriodeTrimestre $periode, string $code, array $note): void
    {
        $etat = $this->etat();
        $etat[$periode->code()][$code] = ['le' => $this->horloge->now()->format(\DATE_ATOM)] + $note;
        // On ne garde que les trimestres récents.
        ksort($etat);
        $etat = \array_slice($etat, -4, null, true);
        $this->reglages->ecrire(self::REGLAGE_ETAT, json_encode($etat, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }
}
