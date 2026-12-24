<?php

namespace App\Tests\Support;

use App\Whatsapp\ClientWhatsapp;
use App\Whatsapp\EnvoiRefuse;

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
}
