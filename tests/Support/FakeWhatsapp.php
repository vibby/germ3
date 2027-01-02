<?php

namespace App\Tests\Support;

use App\Whatsapp\SendRefused;
use App\Whatsapp\TemplateNotInLanguage;
use App\Whatsapp\WhatsappClient;
use App\Whatsapp\WhatsappNumber;
use App\Whatsapp\WhatsappTemplate;

/** Sends nothing: keeps the messages in memory. */
final class FakeWhatsapp implements WhatsappClient
{
    /** @var list<array{string, string, string, list<string>}> */
    public array $messages = [];

    /** Number WhatsApp refuses. */
    public ?string $refused = null;

    /** @var array<int, string> end of the button's link, by message index */
    public array $links = [];

    /** @var list<string> the languages Meta has approved (Meta codes); empty: all of them */
    public array $approvedLanguages = [];

    public function sendTemplate(string $number, string $template, string $language, array $parameters, ?string $linkEnd = null): string
    {
        if ($number === $this->refused) {
            throw new SendRefused('Refusé par WhatsApp : essai (code 1).');
        }
        if ([] !== $this->approvedLanguages && !\in_array($language, $this->approvedLanguages, true)) {
            throw new TemplateNotInLanguage('Refusé par WhatsApp : pas de traduction (code 132001).');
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

    /** @var list<array{string, string, array<string, string>, ?string}> number, text, buttons, image */
    public array $buttons = [];

    public function sendButtons(string $number, string $text, array $buttons, ?string $image = null): string
    {
        if ($number === $this->refused) {
            throw new SendRefused('Refusé par WhatsApp : essai (code 1).');
        }
        $this->buttons[] = [$number, $text, $buttons, $image];

        return 'wamid.boutons'.\count($this->buttons);
    }

    /** The template known to Meta, in every language… */
    public ?WhatsappTemplate $template = null;

    /** @var array<string, WhatsappTemplate> …unless one is given for a language (Meta code) */
    public array $templates = [];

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

    /** Each language is a template of its own at Meta: nothing shared through $template. */
    public bool $byLanguage = false;

    /** Number of calls that read templates at Meta. */
    public int $reads = 0;

    public function readTemplates(string $template): array
    {
        ++$this->reads;
        $byLanguage = [];
        foreach (['fr', 'en', 'de', 'es', 'pt_PT'] as $language) {
            $found = $this->byLanguage ? ($this->templates[$language] ?? null) : ($this->templates[$language] ?? $this->template);
            if (null !== $found) {
                $byLanguage[$language] = $found;
            }
        }

        return $byLanguage;
    }

    public function readTemplate(string $template, string $language): ?WhatsappTemplate
    {
        ++$this->reads;
        if ($this->byLanguage) {
            return $this->templates[$language] ?? null;
        }

        return $this->templates[$language] ?? $this->template;
    }

    /** @var list<?array{text: string, address: string, example: string}> */
    public array $submittedLinks = [];

    public function submitTemplate(?string $id, string $template, string $language, string $text, array $examples, array $buttons, ?array $link = null): void
    {
        $this->submitted[] = [$id, $template, $language, $text, $examples, $buttons];
        $this->submittedLinks[] = $link;
        $this->template = new WhatsappTemplate($id ?? '1', 'PENDING', 'UTILITY', $text, null, [...(null === $link ? [] : [$link['text']]), ...$buttons]);
        if ($this->byLanguage) {
            $this->templates[$language] = $this->template;
        }
    }
}
