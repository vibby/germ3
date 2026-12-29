<?php

namespace App\Planning\Synchronisation;

use App\Planning\Grille\Texte;
use App\Reglages\Reglages;

/**
 * Les textes du Sheet qu'un responsable a dit ne pas être des personnes
 * (« Garder comme texte ») : aux imports suivants, ils restent des notes.
 * Une ligne par texte dans le réglage, modifiable dans les paramètres.
 */
final class NotesConnues
{
    public const REGLAGE = 'planning.notes';

    /** @var ?array<string, string> clé => texte */
    private ?array $cache = null;

    public function __construct(private readonly Reglages $reglages)
    {
    }

    /** @return list<string> */
    public function liste(): array
    {
        return array_values($this->parCle());
    }

    public function contient(string $texte): bool
    {
        return isset($this->parCle()[Texte::cle($texte)]);
    }

    /** Une case qui ressemble à une note, ou qu'un responsable a déjà gardée comme texte. */
    public function estUneNote(string $texte): bool
    {
        return Texte::ressembleAUneNote($texte) || $this->contient($texte);
    }

    public function ajouter(string $texte): void
    {
        $liste = $this->parCle();
        $liste[Texte::cle($texte)] = Texte::note($texte);
        $this->enregistrer($liste);
    }

    /** @param list<string> $textes */
    public function remplacer(array $textes): void
    {
        $liste = [];
        foreach ($textes as $texte) {
            if ('' !== Texte::note($texte)) {
                $liste[Texte::cle($texte)] = Texte::note($texte);
            }
        }
        $this->enregistrer($liste);
    }

    /** @return array<string, string> */
    private function parCle(): array
    {
        if (null === $this->cache) {
            $this->cache = [];
            foreach (explode("\n", (string) $this->reglages->lire(self::REGLAGE)) as $ligne) {
                if ('' !== Texte::note($ligne)) {
                    $this->cache[Texte::cle($ligne)] = Texte::note($ligne);
                }
            }
        }

        return $this->cache;
    }

    /** @param array<string, string> $liste */
    private function enregistrer(array $liste): void
    {
        natcasesort($liste);
        $this->reglages->ecrire(self::REGLAGE, implode("\n", $liste));
        $this->cache = $liste;
    }
}
