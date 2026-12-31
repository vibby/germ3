<?php

namespace App\Planning\Trimestre;

/** Un trimestre civil : T1 = janvier à mars… */
final class PeriodeTrimestre
{
    private const MOIS = ['JANVIER', 'FÉVRIER', 'MARS', 'AVRIL', 'MAI', 'JUIN', 'JUILLET', 'AOÛT', 'SEPTEMBRE', 'OCTOBRE', 'NOVEMBRE', 'DÉCEMBRE'];

    public function __construct(public readonly int $annee, public readonly int $numero)
    {
        if ($numero < 1 || $numero > 4) {
            throw new \InvalidArgumentException('Un trimestre est numéroté de 1 à 4.');
        }
    }

    public static function contenant(string $date): self
    {
        $d = new \DateTimeImmutable($date);

        return new self((int) $d->format('Y'), intdiv((int) $d->format('n') - 1, 3) + 1);
    }

    public function suivant(): self
    {
        return 4 === $this->numero ? new self($this->annee + 1, 1) : new self($this->annee, $this->numero + 1);
    }

    public function precedent(): self
    {
        return 1 === $this->numero ? new self($this->annee - 1, 4) : new self($this->annee, $this->numero - 1);
    }

    /** Le premier trimestre qui commence après ce jour. */
    public static function prochainApres(\DateTimeImmutable $jour): self
    {
        return self::contenant($jour->format('Y-m-d'))->suivant();
    }

    public function debut(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(sprintf('%d-%02d-01', $this->annee, ($this->numero - 1) * 3 + 1));
    }

    /** Commence dans deux mois ou moins, ou a déjà commencé. */
    public function estProche(\DateTimeImmutable $aujourdhui): bool
    {
        return $this->debut()->modify('-2 months')->format('Y-m-d') <= $aujourdhui->format('Y-m-d');
    }

    /** @return list<string> Y-m-d */
    public function samedis(): array
    {
        $debut = $this->debut();
        $fin = $debut->modify('+3 months');
        $samedis = [];
        for ($d = $debut->modify('saturday this week'); $d < $fin; $d = $d->modify('+7 days')) {
            if ($d >= $debut) {
                $samedis[] = $d->format('Y-m-d');
            }
        }

        return $samedis;
    }

    /** @return list<string> les trois mois, en majuscules accentuées */
    public function mois(): array
    {
        return \array_slice(self::MOIS, ($this->numero - 1) * 3, 3);
    }

    /** « 2027-T1 » */
    public function code(): string
    {
        return sprintf('%d-T%d', $this->annee, $this->numero);
    }

    /** « Janvier – mars 2027 » */
    public function libelle(): string
    {
        [$premier, , $dernier] = $this->mois();

        return sprintf('%s – %s %d', mb_convert_case($premier, MB_CASE_TITLE), mb_strtolower($dernier), $this->annee);
    }

    /**
     * Dans une phrase, en toutes lettres dans la langue de la page : « janvier – mars 2027 »,
     * « January – March 2027 », « Januar – März 2027 ».
     */
    public function libelleDans(string $langue): string
    {
        if ('fr' === $langue) {
            return mb_strtolower($this->libelle());
        }
        $mois = new \IntlDateFormatter($langue, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'Europe/Paris', null, 'LLLL');
        $annee = $this->annee;
        $nom = static fn (int $m): string => (string) $mois->format(new \DateTimeImmutable(sprintf('%d-%02d-15 12:00', $annee, $m), new \DateTimeZone('Europe/Paris')));
        $premier = ($this->numero - 1) * 3 + 1;

        return sprintf('%s – %s %d', $nom($premier), $nom($premier + 2), $this->annee);
    }

    /** « PLANNING JANVIER FÉVRIER MARS 2027 », comme dans le Sheet. */
    public function titreDansLeSheet(): string
    {
        return sprintf('PLANNING %s %d', implode(' ', $this->mois()), $this->annee);
    }

    /** « PLANNING-2027-T1-JANVIER-FEVRIER-MARS », comme les fichiers existants. */
    public function nomDeFichier(): string
    {
        $mois = array_map(fn (string $m) => strtr($m, ['É' => 'E', 'Û' => 'U']), $this->mois());

        return sprintf('PLANNING-%d-T%d-%s', $this->annee, $this->numero, implode('-', $mois));
    }
}
