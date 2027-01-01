<?php

namespace App\Planning\Cycle;

use App\Planning\Quarter\QuarterPeriod;
use App\Settings\Settings;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The steps that prepare each quarter, on a fixed date before its first day
 * (1 January, April, July or October). The hourly task runs each step once,
 * in order, and catches up a step missed by a few days.
 */
final class QuarterCycle
{
    /** code => [days before the start of the quarter, label] */
    public const STEPS = [
        'sheet' => [90, 'Create the quarter’s Google Sheet'],
        'disponibilites' => [30, 'Send everyone the link to their availability'],
        'planning' => [15, 'Fill the schedule with the availability'],
        'sabbats' => [15, 'Send everyone their services for the quarter'],
        'merci' => [3, 'Thank everyone for the quarter ending'],
    ];

    /** Beyond this, a step not done is no longer run on its own: a coordinator decides. */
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
        private readonly \App\Planning\Alerts $alerts,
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
                // In the page's language when the step kept its sentences, otherwise the French text of before.
                'detail' => match (true) {
                    isset($note['faite']) => isset($note['sentences']) ? $this->alerts->summary(new Summary($note['sentences'])) : $note['faite'],
                    isset($note['failure']) => $this->alerts->summary(new Summary([$note['failure']])),
                    default => $note['erreur'] ?? null,
                },
            ];
        }

        return $steps;
    }

    /**
     * Hourly task run: runs, in order, the next quarter's due steps. A step in
     * error stops the following ones; it is run again on the next run.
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
                $result['done'][] = $period->label().' : '.$this->alerts->summary($this->run($step['code'], $period), 'fr');
            } catch (\Throwable $e) {
                $result['errors'][] = $period->label().', '.mb_strtolower(\App\Language\Translatable::french($step['label'])).' : '.\App\Language\Translatable::inFrench(\App\Language\Translatable::of($e));
                break;
            }
        }

        return $result;
    }

    /** Runs a step by hand: what it did, in the page's language. */
    public function launch(string $code, QuarterPeriod $period): string
    {
        return $this->alerts->summary($this->run($code, $period));
    }

    /** Runs a step, by hand or through the hourly task, and notes the result. */
    private function run(string $code, QuarterPeriod $period): Summary
    {
        $action = $this->actions[$code] ?? throw new \InvalidArgumentException('This step is not programmed in germ yet.');
        try {
            $summary = $action->run($period);
        } catch (\Throwable $e) {
            $failure = self::sentence(\App\Language\Translatable::of($e));
            $this->record($period, $code, ['erreur' => $this->alerts->summary(new Summary([$failure]), 'fr'), 'failure' => $failure]);
            throw $e;
        }
        $this->record($period, $code, ['faite' => $this->alerts->summary($summary, 'fr'), 'sentences' => $summary->sentences]);

        return $summary;
    }

    /**
     * An error's text as a sentence to keep (key and values), its values translatable too; an error from
     * elsewhere (Meta, Google…) has no key and stays as it is.
     *
     * @return array{trans: string, values: array<string, mixed>}
     */
    private static function sentence(\Symfony\Component\Translation\TranslatableMessage $text): array
    {
        $values = [];
        foreach ($text->getParameters() as $name => $v) {
            $values[(string) $name] = $v instanceof \Symfony\Component\Translation\TranslatableMessage ? self::sentence($v) : (\is_scalar($v) || $v instanceof \Stringable ? (string) $v : '');
        }

        return \App\Planning\Alerts::trans($text->getMessage(), $values);
    }

    /** @return array<string, array<string, array{le?: string, faite?: string, erreur?: string, sentences?: list<array{trans: string, values: array<string, mixed>}>, failure?: array{trans: string, values: array<string, mixed>}}>> stored as is (French keys of before) */
    private function state(): array
    {
        $state = json_decode((string) $this->settings->read(self::SETTING_STATE), true);

        // Written by record() only: read back as written.
        /** @var array<string, array<string, array{le?: string, faite?: string, erreur?: string, sentences?: list<array{trans: string, values: array<string, mixed>}>, failure?: array{trans: string, values: array<string, mixed>}}>> $known */
        $known = \is_array($state) ? $state : [];

        return $known;
    }

    /** @param array{faite?: string, erreur?: string, sentences?: list<array{trans: string, values: array<string, mixed>}>, failure?: array{trans: string, values: array<string, mixed>}} $note */
    private function record(QuarterPeriod $period, string $code, array $note): void
    {
        $state = $this->state();
        $state[$period->code()][$code] = ['le' => $this->clock->now()->format(\DATE_ATOM)] + $note;
        // Only recent quarters are kept.
        ksort($state);
        $state = \array_slice($state, -4, null, true);
        $this->settings->write(self::SETTING_STATE, json_encode($state, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }
}
