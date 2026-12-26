<?php

namespace App\Command;

use App\Reglages\Reglages;
use Symfony\Component\Clock\ClockInterface;

/** Résultat du dernier passage de la tâche horaire, affiché dans Paramètres. */
final class TacheHoraire
{
    private const REGLAGE = 'tache_horaire';

    public function __construct(
        private readonly Reglages $reglages,
        private readonly ClockInterface $horloge,
    ) {
    }

    /** @param list<string> $erreurs */
    public function noter(array $erreurs): void
    {
        $this->reglages->ecrire(self::REGLAGE, json_encode([
            'le' => $this->horloge->now()->format(\DATE_ATOM),
            'erreurs' => $erreurs,
        ], \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }

    /** @return array{le: \DateTimeImmutable, erreurs: list<string>, en_retard: bool}|null */
    public function dernierPassage(): ?array
    {
        $donnees = json_decode((string) $this->reglages->lire(self::REGLAGE), true);
        if (!\is_array($donnees) || !isset($donnees['le'])) {
            return null;
        }
        $le = new \DateTimeImmutable($donnees['le']);

        return [
            'le' => $le,
            'erreurs' => array_values(array_map('strval', $donnees['erreurs'] ?? [])),
            // Lancée toutes les heures : trois heures sans passage, elle est sans doute arrêtée.
            'en_retard' => $le < $this->horloge->now()->modify('-3 hours'),
        ];
    }
}
