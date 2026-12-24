<?php

namespace App\Whatsapp;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** API WhatsApp Cloud de Meta. */
final class CloudApi implements ClientWhatsapp
{
    private const API = 'https://graph.facebook.com/v27.0/';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ReglagesWhatsapp $reglages,
    ) {
    }

    public function envoyerModele(string $numero, string $modele, string $langue, array $parametres): string
    {
        if (!$this->reglages->estConfigure()) {
            throw new EnvoiRefuse('WhatsApp n’est pas configuré.');
        }
        try {
            $reponse = $this->httpClient->request('POST', self::API.$this->reglages->idNumero().'/messages', [
                'auth_bearer' => $this->reglages->jeton(),
                'timeout' => 15,
                'json' => [
                    'messaging_product' => 'whatsapp',
                    'to' => ltrim($numero, '+'),
                    'type' => 'template',
                    'template' => ['name' => $modele, 'language' => ['code' => $langue]] + ([] === $parametres ? [] : [
                        // Sans paramètre (hello_world), Meta refuse un corps vide.
                        'components' => [[
                            'type' => 'body',
                            'parameters' => array_map(static fn (string $p) => ['type' => 'text', 'text' => $p], $parametres),
                        ]],
                    ]),
                ],
            ]);
            $donnees = json_decode($reponse->getContent(false), true);
        } catch (ExceptionInterface) {
            throw new EnvoiRefuse('WhatsApp n’a pas répondu : le message est peut-être parti. Vérifiez avant de le renvoyer.');
        }
        $id = $donnees['messages'][0]['id'] ?? null;
        if (\is_string($id)) {
            return $id;
        }

        $erreur = $donnees['error'] ?? [];
        throw new EnvoiRefuse(sprintf(
            'Refusé par WhatsApp : %s (code %s).',
            $erreur['error_data']['details'] ?? $erreur['message'] ?? 'réponse inattendue',
            $erreur['code'] ?? $reponse->getStatusCode(),
        ));
    }
}
