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

    /** @param list<string> $errors */
    public function record(array $errors): void
    {
        $this->settings->write(self::SETTING, json_encode([
            'le' => $this->clock->now()->format(\DATE_ATOM),
            'erreurs' => $errors,
        ], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }

    /** @return array{le: \DateTimeImmutable, erreurs: list<string>, en_retard: bool}|null */
    public function lastRun(): ?array
    {
        $data = json_decode((string) $this->settings->read(self::SETTING), true);
        if (!\is_array($data) || !isset($data['le'])) {
            return null;
        }
        $the = new \DateTimeImmutable($data['le']);

        return [
            'le' => $the,
            'erreurs' => array_values(array_map('strval', $data['erreurs'] ?? [])),
            // Lancée toutes les heures : trois heures sans passage, elle est sans doute arrêtée.
            'en_retard' => $the < $this->clock->now()->modify('-3 hours'),
        ];
    }
}
