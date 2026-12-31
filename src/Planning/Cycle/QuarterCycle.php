<?php

namespace App\Planning\Cycle;

use App\Planning\Quarter\QuarterPeriod;
use App\Settings\Settings;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Les étapes qui préparent chaque trimestre, à une date fixe avant son
 * premier jour (le 1er janvier, avril, juillet ou octobre). La tâche horaire
 * exécute chaque étape une fois, dans l'ordre, et rattrape une étape manquée
 * de quelques jours.
 */
final class QuarterCycle
{
    /** code => [jours avant le début du trimestre, libellé] */
    public const STEPS = [
        'sheet' => [90, 'Create the quarter’s Google Sheet'],
        'disponibilites' => [30, 'Send everyone the link to their availability'],
        'planning' => [15, 'Fill the schedule with the availability'],
        'sabbats' => [15, 'Send everyone their services for the quarter'],
    ];

    /** Au-delà, une étape non faite n'est plus lancée seule : un responsable décide. */
    public const CATCH_UP_DAYS = 7;

    private const SETTING_ACTIVE = 'cycle_actif';
    private const SETTING_STATE = 'cycle_etat';

    /** @var array<string, CycleStep> */
    private array $actions = [];

    /** @param iterable<CycleStep> $actions */
    public function __construct(
        private readonly Settings $settings,
        private readonly ClockInterface $clock,
        #[AutowireIterator(CycleStep::class)] iterable $actions,
    ) {
        foreach ($actions as $action) {
            $this->actions[$action->code()] = $action;
        }
    }

    public function isActive(): bool
    {
        return '1' === $this->settings->read(self::SETTING_ACTIVE);
    }

    public function activate(bool $actif): void
    {
        $this->settings->write(self::SETTING_ACTIVE, $actif ? '1' : '0');
    }

    public function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
    }

    /**
     * Les étapes du prochain trimestre, avec leur date et leur état :
     * faite, erreur, due, a_venir, manquee ou bientot (pas encore programmée dans germ).
     *
     * @return list<array{code: string, libelle: string, date: \DateTimeImmutable, etat: string, le: ?\DateTimeImmutable, detail: ?string}>
     */
    public function schedule(QuarterPeriod $periode, ?\DateTimeImmutable $aujourdhui = null): array
    {
        $aujourdhui ??= $this->today();
        $memoire = $this->state()[$periode->code()] ?? [];
        $etapes = [];
        foreach (self::STEPS as $code => [$jours, $libelle]) {
            $date = $periode->start()->modify(sprintf('-%d days', $jours));
            $note = $memoire[$code] ?? null;
            $etat = match (true) {
                isset($note['faite']) => 'faite',
                !isset($this->actions[$code]) => 'bientot',
                $date > $aujourdhui => 'a_venir',
                $date < $aujourdhui->modify(sprintf('-%d days', self::CATCH_UP_DAYS)) => isset($note['erreur']) ? 'erreur' : 'manquee',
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
    public function skip(?\DateTimeImmutable $aujourdhui = null): array
    {
        $resultat = ['faites' => [], 'erreurs' => []];
        if (!$this->isActive()) {
            return $resultat;
        }
        $aujourdhui ??= $this->today();
        $periode = QuarterPeriod::nextAfter($aujourdhui);
        foreach ($this->schedule($periode, $aujourdhui) as $etape) {
            if ('a_venir' === $etape['etat']) {
                break;
            }
            if (!\in_array($etape['etat'], ['due', 'erreur'], true) || $etape['date'] < $aujourdhui->modify(sprintf('-%d days', self::CATCH_UP_DAYS))) {
                continue;
            }
            try {
                $resultat['faites'][] = $periode->label().' : '.$this->launch($etape['code'], $periode);
            } catch (\Throwable $e) {
                $resultat['erreurs'][] = $periode->label().', '.mb_strtolower(\App\Language\Translatable::french($etape['libelle'])).' : '.$e->getMessage();
                break;
            }
        }

        return $resultat;
    }

    /** Lance une étape, à la main ou par la tâche horaire, et note le résultat. */
    public function launch(string $code, QuarterPeriod $periode): string
    {
        $action = $this->actions[$code] ?? throw new \InvalidArgumentException('Cette étape n’est pas encore programmée dans germ.');
        try {
            $resume = $action->run($periode);
        } catch (\Throwable $e) {
            $this->record($periode, $code, ['erreur' => $e->getMessage()]);
            throw $e;
        }
        $this->record($periode, $code, ['faite' => $resume]);

        return $resume;
    }

    /** @return array<string, array<string, array{le?: string, faite?: string, erreur?: string}>> */
    private function state(): array
    {
        $etat = json_decode((string) $this->settings->read(self::SETTING_STATE), true);

        return \is_array($etat) ? $etat : [];
    }

    /** @param array{faite?: string, erreur?: string} $note */
    private function record(QuarterPeriod $periode, string $code, array $note): void
    {
        $etat = $this->state();
        $etat[$periode->code()][$code] = ['le' => $this->clock->now()->format(\DATE_ATOM)] + $note;
        // On ne garde que les trimestres récents.
        ksort($etat);
        $etat = \array_slice($etat, -4, null, true);
        $this->settings->write(self::SETTING_STATE, json_encode($etat, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }
}
