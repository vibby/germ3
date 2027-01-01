<?php

namespace App\Whatsapp;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\Translation\t;

/** API WhatsApp Cloud de Meta. */
final class CloudApi implements WhatsappClient
{
    private const API = 'https://graph.facebook.com/v27.0/';

    /** Frequent refusals, explained after Meta's message. */
    private const EXPLICATIONS = [
        200 => 'The token has no access to this WhatsApp Business account: check the account ID and the system user’s access at Meta.',
        190 => 'The access token has expired or been revoked: enter a new one in Settings.',
        131030 => 'With the test number, the recipient must be in the “To” list at Meta.',
        131037 => 'The number’s display name is not approved yet: see WhatsApp Manager › Phone numbers.',
        131047 => 'The person has not written for more than 24 hours: only an approved template can be sent to them.',
    ];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly WhatsappSettings $settings,
    ) {
    }

    public function sendTemplate(string $number, string $template, string $language, array $parameters, ?string $linkEnd = null): string
    {
        if (!$this->settings->isConfigured()) {
            throw new SendRefused('WhatsApp is not configured.');
        }
        [$status, $data] = $this->call('POST', $this->settings->numberId().'/messages', ['json' => [
            'messaging_product' => 'whatsapp',
            'to' => ltrim($number, '+'),
            'type' => 'template',
            'template' => ['name' => $template, 'language' => ['code' => $language]] + ([] === $parameters ? [] : [
                // Without parameters (hello_world), Meta refuses an empty body.
                'components' => [[
                    'type' => 'body',
                    'parameters' => array_map(static fn (string $p) => ['type' => 'text', 'text' => $p], $parameters),
                ], ...(null === $linkEnd ? [] : [[
                    'type' => 'button',
                    'sub_type' => 'url',
                    'index' => '0',
                    'parameters' => [['type' => 'text', 'text' => $linkEnd]],
                ]])],
            ]),
        ]], 'WhatsApp did not answer: the message may have gone. Check before sending it again.');
        $id = $data['messages'][0]['id'] ?? null;

        return \is_string($id) ? $id : throw self::refusal($status, $data);
    }

    public function sendText(string $number, string $text): string
    {
        if (!$this->settings->isConfigured()) {
            throw new SendRefused('WhatsApp is not configured.');
        }
        [$status, $data] = $this->call('POST', $this->settings->numberId().'/messages', ['json' => [
            'messaging_product' => 'whatsapp',
            'to' => ltrim($number, '+'),
            'type' => 'text',
            'text' => ['body' => $text],
        ]], 'WhatsApp did not answer: the message may have gone.');
        $id = $data['messages'][0]['id'] ?? null;

        return \is_string($id) ? $id : throw self::refusal($status, $data);
    }

    public function readNumber(): WhatsappNumber
    {
        $fields = 'display_phone_number,verified_name,name_status,quality_rating';
        // new_name_status does not exist for every number: without it if Meta refuses it.
        foreach ([$fields.',new_name_status', $fields] as $list) {
            [$status, $data] = $this->call('GET', $this->settings->numberId(), ['query' => ['fields' => $list]], 'WhatsApp did not answer: the number’s status is unknown.');
            if (isset($data['display_phone_number'])) {
                return new WhatsappNumber(
                    (string) $data['display_phone_number'],
                    (string) ($data['verified_name'] ?? ''),
                    (string) ($data['name_status'] ?? 'NONE'),
                    isset($data['new_name_status']) ? (string) $data['new_name_status'] : null,
                    isset($data['quality_rating']) ? (string) $data['quality_rating'] : null,
                );
            }
        }

        throw self::refusal($status, $data);
    }

    public function readTemplate(string $template, string $language): ?WhatsappTemplate
    {
        return $this->readTemplates($template)[$language] ?? null;
    }

    public function readTemplates(string $template): array
    {
        [$status, $data] = $this->call('GET', $this->settings->accountId().'/message_templates', ['query' => [
            'name' => $template,
            'fields' => 'id,name,language,status,category,rejected_reason,components',
            'limit' => 100,
        ]], 'WhatsApp did not answer: the template’s status is unknown.');
        if (!\is_array($data['data'] ?? null)) {
            throw self::refusal($status, $data);
        }
        $byLanguage = [];
        // Meta's filter may also return neighbouring names.
        foreach ($data['data'] as $m) {
            if ($template !== ($m['name'] ?? null) || !\is_string($m['language'] ?? null)) {
                continue;
            }
            $text = '';
            $buttons = [];
            foreach ($m['components'] ?? [] as $component) {
                if ('BODY' === ($component['type'] ?? null)) {
                    $text = $component['text'] ?? '';
                }
                if ('BUTTONS' === ($component['type'] ?? null)) {
                    foreach ($component['buttons'] ?? [] as $button) {
                        $buttons[] = (string) ($button['text'] ?? '');
                    }
                }
            }
            $reason = $m['rejected_reason'] ?? 'NONE';
            $byLanguage[$m['language']] ??= new WhatsappTemplate((string) $m['id'], $m['status'] ?? '', $m['category'] ?? '', $text, 'NONE' === $reason ? null : $reason, $buttons);
        }

        return $byLanguage;
    }

    public function submitTemplate(?string $id, string $template, string $language, string $text, array $examples, array $buttons, ?array $link = null): void
    {
        // The link first (button 0, the one sendTemplate completes), then the quick replies:
        // Meta wants buttons grouped by type.
        $allButtons = [
            ...(null === $link ? [] : [['type' => 'URL', 'text' => $link['text'], 'url' => $link['address'], 'example' => [$link['example']]]]),
            ...array_map(static fn (string $b) => ['type' => 'QUICK_REPLY', 'text' => $b], $buttons),
        ];
        $content = ['components' => [
            ['type' => 'BODY', 'text' => $text, 'example' => ['body_text' => [$examples]]],
            // A message without any button (the thanks) has no BUTTONS component: Meta refuses an empty one.
            ...([] === $allButtons ? [] : [['type' => 'BUTTONS', 'buttons' => $allButtons]]),
        ]];
        if (null === $id) {
            $content = ['name' => $template, 'language' => $language, 'category' => 'UTILITY'] + $content;
        }
        [$status, $data] = $this->call('POST', $id ?? $this->settings->accountId().'/message_templates', ['json' => $content], 'WhatsApp did not answer: the text may have been submitted. Reload the page before trying again.');
        if (!isset($data['id']) && true !== ($data['success'] ?? null)) {
            throw self::refusal($status, $data);
        }
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, array<string, mixed>}
     */
    private function call(string $method, string $path, array $options, string $outage): array
    {
        try {
            $response = $this->httpClient->request($method, self::API.$path, $options + [
                'auth_bearer' => $this->settings->token(),
                'timeout' => 15,
            ]);
            $data = json_decode($response->getContent(false), true);

            return [$response->getStatusCode(), \is_array($data) ? $data : []];
        } catch (ExceptionInterface) {
            throw new SendRefused($outage);
        }
    }

    /** @param array<string, mixed> $data */
    private static function refusal(int $status, array $data): SendRefused
    {
        $error = $data['error'] ?? [];
        $code = $error['code'] ?? $status;

        $detail = $error['error_data']['details'] ?? $error['error_user_msg'] ?? $error['message'] ?? null;
        $refusal = ['%detail%' => $detail ?? t('unexpected answer'), '%code%' => $code];
        $explanation = self::EXPLICATIONS[$code] ?? null;
        if (\in_array($code, TemplateNotInLanguage::CODES, true)) {
            return TemplateNotInLanguage::translatable('Refused by WhatsApp: %detail% (code %code%).', $refusal);
        }

        return null === $explanation
            ? SendRefused::translatable('Refused by WhatsApp: %detail% (code %code%).', $refusal)
            : SendRefused::translatable('Refused by WhatsApp: %detail% (code %code%). %explanation%', [...$refusal, '%explanation%' => t($explanation)]);
    }
}
