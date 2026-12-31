<?php

namespace App\Tests\Support;

use App\Whatsapp\WhatsappClient;
use App\Whatsapp\SendRefused;
use App\Whatsapp\WhatsappTemplate;
use App\Whatsapp\WhatsappNumber;

/** N'envoie rien : garde les messages en mémoire. */
final class FauxWhatsapp implements WhatsappClient
{
    /** @var list<array{string, string, string, list<string>}> */
    public array $messages = [];

    /** Numéro que WhatsApp refuse. */
    public ?string $refuse = null;

    /** @var array<int, string> fin du lien du bouton, par indice de message */
    public array $liens = [];

    public function sendTemplate(string $numero, string $modele, string $langue, array $parametres, ?string $finDuLien = null): string
    {
        if ($numero === $this->refuse) {
            throw new SendRefused('Refusé par WhatsApp : essai (code 1).');
        }
        $this->messages[] = [$numero, $modele, $langue, $parametres];
        if (null !== $finDuLien) {
            $this->liens[\count($this->messages) - 1] = $finDuLien;
        }

        return 'wamid.'.\count($this->messages);
    }

    /** @var list<array{string, string}> */
    public array $textes = [];

    public function sendText(string $numero, string $texte): string
    {
        if ($numero === $this->refuse) {
            throw new SendRefused('Refusé par WhatsApp : essai (code 1).');
        }
        $this->textes[] = [$numero, $texte];

        return 'wamid.texte'.\count($this->textes);
    }

    /** Le modèle connu de Meta. */
    public ?WhatsappTemplate $modele = null;

    /** @var list<array{?string, string, string, string, list<string>, list<string>}> */
    public array $soumis = [];

    public ?WhatsappNumber $numero = null;

    public function readNumber(): WhatsappNumber
    {
        if (null !== $this->refuse) {
            throw new SendRefused($this->refuse);
        }

        return $this->numero ?? new WhatsappNumber('+33 6 00 00 00 00', 'Test', 'APPROVED');
    }

    public function readTemplate(string $modele, string $langue): ?WhatsappTemplate
    {
        return $this->modele;
    }

    /** @var list<?array{texte: string, adresse: string, exemple: string}> */
    public array $liensSoumis = [];

    public function submitTemplate(?string $id, string $modele, string $langue, string $texte, array $exemples, array $boutons, ?array $lien = null): void
    {
        $this->soumis[] = [$id, $modele, $langue, $texte, $exemples, $boutons];
        $this->liensSoumis[] = $lien;
        $this->modele = new WhatsappTemplate($id ?? '1', 'PENDING', 'UTILITY', $texte, null, [...(null === $lien ? [] : [$lien['texte']]), ...$boutons]);
    }
}
