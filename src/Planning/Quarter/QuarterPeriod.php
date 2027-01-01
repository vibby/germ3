<?php

namespace App\Planning\Quarter;

/** Un trimestre civil : T1 = janvier à mars… */
final class QuarterPeriod
{
    private const MONTHS = ['JANVIER', 'FÉVRIER', 'MARS', 'AVRIL', 'MAI', 'JUIN', 'JUILLET', 'AOÛT', 'SEPTEMBRE', 'OCTOBRE', 'NOVEMBRE', 'DÉCEMBRE'];

    public function __construct(public readonly int $year, public readonly int $number)
    {
        if ($number < 1 || $number > 4) {
            throw new \InvalidArgumentException('Un trimestre est numéroté de 1 à 4.');
        }
    }

    public static function containing(string $date): self
    {
        $d = new \DateTimeImmutable($date);

        return new self((int) $d->format('Y'), intdiv((int) $d->format('n') - 1, 3) + 1);
    }

    public function next(): self
    {
        return 4 === $this->number ? new self($this->year + 1, 1) : new self($this->year, $this->number + 1);
    }

    public function previous(): self
    {
        return 1 === $this->number ? new self($this->year - 1, 4) : new self($this->year, $this->number - 1);
    }

    /** Le premier trimestre qui commence après ce jour. */
    public static function nextAfter(\DateTimeImmutable $day): self
    {
        return self::containing($day->format('Y-m-d'))->next();
    }

    public function start(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(sprintf('%d-%02d-01', $this->year, ($this->number - 1) * 3 + 1));
    }

    /** Commence dans deux mois ou moins, ou a déjà commencé. */
    public function isNear(\DateTimeImmutable $today): bool
    {
        return $this->start()->modify('-2 months')->format('Y-m-d') <= $today->format('Y-m-d');
    }

    /** @return list<string> Y-m-d */
    public function saturdays(): array
    {
        $start = $this->start();
        $end = $start->modify('+3 months');
        $saturdays = [];
        for ($d = $start->modify('saturday this week'); $d < $end; $d = $d->modify('+7 days')) {
            if ($d >= $start) {
                $saturdays[] = $d->format('Y-m-d');
            }
        }

        return $saturdays;
    }

    /** @return list<string> les trois mois, en majuscules accentuées */
    public function months(): array
    {
        return \array_slice(self::MONTHS, ($this->number - 1) * 3, 3);
    }

    /** « 2027-T1 » */
    public function code(): string
    {
        return sprintf('%d-T%d', $this->year, $this->number);
    }

    /** « Janvier – mars 2027 » */
    public function label(): string
    {
        [$first, , $lastOne] = $this->months();

        return sprintf('%s – %s %d', mb_convert_case($first, MB_CASE_TITLE), mb_strtolower($lastOne), $this->year);
    }

    /**
     * Dans une phrase, en toutes lettres dans la langue de la page : « janvier – mars 2027 »,
     * « January – March 2027 », « Januar – März 2027 ».
     */
    public function labelIn(string $language): string
    {
        if ('fr' === $language) {
            return mb_strtolower($this->label());
        }
        $month = new \IntlDateFormatter($language, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'Europe/Paris', null, 'LLLL');
        $year = $this->year;
        $name = static fn (int $m): string => (string) $month->format(new \DateTimeImmutable(sprintf('%d-%02d-15 12:00', $year, $m), new \DateTimeZone('Europe/Paris')));
        $first = ($this->number - 1) * 3 + 1;

        return sprintf('%s – %s %d', $name($first), $name($first + 2), $this->year);
    }

    /** « PLANNING JANVIER FÉVRIER MARS 2027 », comme dans le Sheet. */
    public function sheetTitle(): string
    {
        return sprintf('PLANNING %s %d', implode(' ', $this->months()), $this->year);
    }

    /** « PLANNING-2027-T1-JANVIER-FEVRIER-MARS », comme les fichiers existants. */
    public function fileName(): string
    {
        $month = array_map(fn (string $m) => strtr($m, ['É' => 'E', 'Û' => 'U']), $this->months());

        return sprintf('PLANNING-%d-T%d-%s', $this->year, $this->number, implode('-', $month));
    }
}
