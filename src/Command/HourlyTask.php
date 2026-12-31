<?php

namespace App\Command;

use App\Settings\Settings;
use Symfony\Component\Clock\ClockInterface;

/** Résultat du dernier passage de la tâche horaire, affiché dans Paramètres. */
final class HourlyTask
{
    private const SETTING = 'tache_horaire';

    public function __construct(
        private readonly Settings $settings,
        private readonly ClockInterface $clock,
    ) {
    }

    /** @param list<string> $erreurs */
    public function record(array $erreurs): void
    {
        $this->settings->write(self::SETTING, json_encode([
            'le' => $this->clock->now()->format(\DATE_ATOM),
            'erreurs' => $erreurs,
        ], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }

    /** @return array{le: \DateTimeImmutable, erreurs: list<string>, en_retard: bool}|null */
    public function lastRun(): ?array
    {
        $donnees = json_decode((string) $this->settings->read(self::SETTING), true);
        if (!\is_array($donnees) || !isset($donnees['le'])) {
            return null;
        }
        $le = new \DateTimeImmutable($donnees['le']);

        return [
            'le' => $le,
            'erreurs' => array_values(array_map('strval', $donnees['erreurs'] ?? [])),
            // Lancée toutes les heures : trois heures sans passage, elle est sans doute arrêtée.
            'en_retard' => $le < $this->clock->now()->modify('-3 hours'),
        ];
    }
}
