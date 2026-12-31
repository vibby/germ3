<?php

namespace App\Planning\Sync;

use App\Planning\Grid\Text;
use App\Settings\Settings;

/**
 * Les textes du Sheet qu'un responsable a dit ne pas être des personnes
 * (« Garder comme texte ») : aux imports suivants, ils restent des notes.
 * Une ligne par texte dans le réglage, modifiable dans les paramètres.
 */
final class KnownNotes
{
    public const SETTING = 'planning.notes';

    /** @var ?array<string, string> clé => texte */
    private ?array $cache = null;

    public function __construct(private readonly Settings $settings)
    {
    }

    /** @return list<string> */
    public function all(): array
    {
        return array_values($this->byKey());
    }

    public function contains(string $texte): bool
    {
        return isset($this->byKey()[Text::key($texte)]);
    }

    /** Une case qui ressemble à une note, ou qu'un responsable a déjà gardée comme texte. */
    public function isNote(string $texte): bool
    {
        return Text::looksLikeNote($texte) || $this->contains($texte);
    }

    public function add(string $texte): void
    {
        $liste = $this->byKey();
        $liste[Text::key($texte)] = Text::note($texte);
        $this->save($liste);
    }

    /** @param list<string> $textes */
    public function replace(array $textes): void
    {
        $liste = [];
        foreach ($textes as $texte) {
            if ('' !== Text::note($texte)) {
                $liste[Text::key($texte)] = Text::note($texte);
            }
        }
        $this->save($liste);
    }

    /** @return array<string, string> */
    private function byKey(): array
    {
        if (null === $this->cache) {
            $this->cache = [];
            foreach (explode("\n", (string) $this->settings->read(self::SETTING)) as $ligne) {
                if ('' !== Text::note($ligne)) {
                    $this->cache[Text::key($ligne)] = Text::note($ligne);
                }
            }
        }

        return $this->cache;
    }

    /** @param array<string, string> $liste */
    private function save(array $liste): void
    {
        natcasesort($liste);
        $this->settings->write(self::SETTING, implode("\n", $liste));
        $this->cache = $liste;
    }
}
