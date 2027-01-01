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
    public ?string $refused = null;

    /** @var array<int, string> fin du lien du bouton, par indice de message */
    public array $links = [];

    public function sendTemplate(string $number, string $template, string $language, array $parameters, ?string $linkEnd = null): string
    {
        if ($number === $this->refused) {
            throw new SendRefused('Refusé par WhatsApp : essai (code 1).');
        }
        $this->messages[] = [$number, $template, $language, $parameters];
        if (null !== $linkEnd) {
            $this->links[\count($this->messages) - 1] = $linkEnd;
        }

        return 'wamid.'.\count($this->messages);
    }

    /** @var list<array{string, string}> */
    public array $texts = [];

    public function sendText(string $number, string $text): string
    {
        if ($number === $this->refused) {
            throw new SendRefused('Refusé par WhatsApp : essai (code 1).');
        }
        $this->texts[] = [$number, $text];

        return 'wamid.texte'.\count($this->texts);
    }

    /** Le modèle connu de Meta. */
    public ?WhatsappTemplate $template = null;

    /** @var list<array{?string, string, string, string, list<string>, list<string>}> */
    public array $submitted = [];

    public ?WhatsappNumber $number = null;

    public function readNumber(): WhatsappNumber
    {
        if (null !== $this->refused) {
            throw new SendRefused($this->refused);
        }

        return $this->number ?? new WhatsappNumber('+33 6 00 00 00 00', 'Test', 'APPROVED');
    }

    public function readTemplate(string $template, string $language): ?WhatsappTemplate
    {
        return $this->template;
    }

    /** @var list<?array{texte: string, adresse: string, exemple: string}> */
    public array $submittedLinks = [];

    public function submitTemplate(?string $id, string $template, string $language, string $text, array $examples, array $buttons, ?array $link = null): void
    {
        $this->submitted[] = [$id, $template, $language, $text, $examples, $buttons];
        $this->submittedLinks[] = $link;
        $this->template = new WhatsappTemplate($id ?? '1', 'PENDING', 'UTILITY', $text, null, [...(null === $link ? [] : [$link['texte']]), ...$buttons]);
    }
}
