<?php

namespace App\Tests\Support;

use App\Whatsapp\ClientWhatsapp;
use App\Whatsapp\EnvoiRefuse;
use App\Whatsapp\ModeleMessage;

/** N'envoie rien : garde les messages en mémoire. */
final class FauxWhatsapp implements ClientWhatsapp
{
    /** @var list<array{string, string, string, list<string>}> */
    public array $messages = [];

    /** Numéro que WhatsApp refuse. */
    public ?string $refuse = null;

    public function envoyerModele(string $numero, string $modele, string $langue, array $parametres): string
    {
        if ($numero === $this->refuse) {
            throw new EnvoiRefuse('Refusé par WhatsApp : essai (code 1).');
        }
        $this->messages[] = [$numero, $modele, $langue, $parametres];

        return 'wamid.'.\count($this->messages);
    }

    /** Le modèle connu de Meta. */
    public ?ModeleMessage $modele = null;

    /** @var list<array{?string, string, string, string, list<string>, list<string>}> */
    public array $soumis = [];

    public function lireModele(string $modele, string $langue): ?ModeleMessage
    {
        return $this->modele;
    }

    public function soumettreModele(?string $id, string $modele, string $langue, string $texte, array $exemples, array $boutons): void
    {
        $this->soumis[] = [$id, $modele, $langue, $texte, $exemples, $boutons];
        $this->modele = new ModeleMessage($id ?? '1', 'PENDING', 'UTILITY', $texte);
    }
}
