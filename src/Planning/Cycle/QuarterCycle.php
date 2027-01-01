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

    public function activate(bool $active): void
    {
        $this->settings->write(self::SETTING_ACTIVE, $active ? '1' : '0');
    }

    public function today(): \DateTimeImmutable
    {
        return new \DateTimeImmutable($this->clock->now()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d'));
    }

    /**
     * The next quarter's steps, with their date and state: done, error, due,
     * upcoming, missed or soon (not yet programmed in germ). The stored
     * memory keeps its French keys (le, faite, erreur).
     *
     * @return list<array{code: string, label: string, date: \DateTimeImmutable, state: string, on: ?\DateTimeImmutable, detail: ?string}>
     */
    public function schedule(QuarterPeriod $period, ?\DateTimeImmutable $today = null): array
    {
        $today ??= $this->today();
        $memory = $this->state()[$period->code()] ?? [];
        $steps = [];
        foreach (self::STEPS as $code => [$days, $label]) {
            $date = $period->start()->modify(sprintf('-%d days', $days));
            $note = $memory[$code] ?? null;
            $state = match (true) {
                isset($note['faite']) => 'done',
                !isset($this->actions[$code]) => 'soon',
                $date > $today => 'upcoming',
                $date < $today->modify(sprintf('-%d days', self::CATCH_UP_DAYS)) => isset($note['erreur']) ? 'error' : 'missed',
                isset($note['erreur']) => 'error',
                default => 'due',
            };
            $steps[] = [
                'code' => $code,
                'label' => $label,
                'date' => $date,
                'state' => $state,
                'on' => isset($note['le']) ? new \DateTimeImmutable($note['le']) : null,
                'detail' => $note['faite'] ?? $note['erreur'] ?? null,
            ];
        }

        return $steps;
    }

    /**
     * Passage de la tâche horaire : lance, dans l'ordre, les étapes dues du
     * prochain trimestre. Une étape en erreur arrête les suivantes ; elle est
     * relancée au passage suivant.
     *
     * @return array{done: list<string>, errors: list<string>}
     */
    public function skip(?\DateTimeImmutable $today = null): array
    {
        $result = ['done' => [], 'errors' => []];
        if (!$this->isActive()) {
            return $result;
        }
        $today ??= $this->today();
        $period = QuarterPeriod::nextAfter($today);
        foreach ($this->schedule($period, $today) as $step) {
            if ('upcoming' === $step['state']) {
                break;
            }
            if (!\in_array($step['state'], ['due', 'error'], true) || $step['date'] < $today->modify(sprintf('-%d days', self::CATCH_UP_DAYS))) {
                continue;
            }
            try {
                $result['done'][] = $period->label().' : '.$this->launch($step['code'], $period);
            } catch (\Throwable $e) {
                $result['errors'][] = $period->label().', '.mb_strtolower(\App\Language\Translatable::french($step['label'])).' : '.$e->getMessage();
                break;
            }
        }

        return $result;
    }

    /** Lance une étape, à la main ou par la tâche horaire, et note le résultat. */
    public function launch(string $code, QuarterPeriod $period): string
    {
        $action = $this->actions[$code] ?? throw new \InvalidArgumentException('Cette étape n’est pas encore programmée dans germ.');
        try {
            $summary = $action->run($period);
        } catch (\Throwable $e) {
            $this->record($period, $code, ['erreur' => $e->getMessage()]);
            throw $e;
        }
        $this->record($period, $code, ['faite' => $summary]);

        return $summary;
    }

    /** @return array<string, array<string, array{le?: string, faite?: string, erreur?: string}>> */
    private function state(): array
    {
        $state = json_decode((string) $this->settings->read(self::SETTING_STATE), true);

        return \is_array($state) ? $state : [];
    }

    /** @param array{faite?: string, erreur?: string} $note */
    private function record(QuarterPeriod $period, string $code, array $note): void
    {
        $state = $this->state();
        $state[$period->code()][$code] = ['le' => $this->clock->now()->format(\DATE_ATOM)] + $note;
        // On ne garde que les trimestres récents.
        ksort($state);
        $state = \array_slice($state, -4, null, true);
        $this->settings->write(self::SETTING_STATE, json_encode($state, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }
}
