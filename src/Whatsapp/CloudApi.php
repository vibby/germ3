<?php

namespace App\Whatsapp;

use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use function Symfony\Component\Translation\t;

/** API WhatsApp Cloud de Meta. */
final class CloudApi implements ClientWhatsapp
{
    private const API = 'https://graph.facebook.com/v27.0/';

    /** Refus fréquents, expliqués après le message de Meta. */
    private const EXPLICATIONS = [
        200 => 'The token has no access to this WhatsApp Business account: check the account ID and the system user’s access at Meta.',
        190 => 'The access token has expired or been revoked: enter a new one in Settings.',
        131030 => 'With the test number, the recipient must be in the “To” list at Meta.',
        131037 => 'The number’s display name is not approved yet: see WhatsApp Manager › Phone numbers.',
        131047 => 'The person has not written for more than 24 hours: only an approved template can be sent to them.',
    ];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ReglagesWhatsapp $reglages,
    ) {
    }

    public function envoyerModele(string $numero, string $modele, string $langue, array $parametres, ?string $finDuLien = null): string
    {
        if (!$this->reglages->estConfigure()) {
            throw new EnvoiRefuse('WhatsApp is not configured.');
        }
        [$statut, $donnees] = $this->appeler('POST', $this->reglages->idNumero().'/messages', ['json' => [
            'messaging_product' => 'whatsapp',
            'to' => ltrim($numero, '+'),
            'type' => 'template',
            'template' => ['name' => $modele, 'language' => ['code' => $langue]] + ([] === $parametres ? [] : [
                // Sans paramètre (hello_world), Meta refuse un corps vide.
                'components' => [[
                    'type' => 'body',
                    'parameters' => array_map(static fn (string $p) => ['type' => 'text', 'text' => $p], $parametres),
                ], ...(null === $finDuLien ? [] : [[
                    'type' => 'button',
                    'sub_type' => 'url',
                    'index' => '0',
                    'parameters' => [['type' => 'text', 'text' => $finDuLien]],
                ]])],
            ]),
        ]], 'WhatsApp did not answer: the message may have gone. Check before sending it again.');
        $id = $donnees['messages'][0]['id'] ?? null;

        return \is_string($id) ? $id : throw self::refus($statut, $donnees);
    }

    public function envoyerTexte(string $numero, string $texte): string
    {
        if (!$this->reglages->estConfigure()) {
            throw new EnvoiRefuse('WhatsApp is not configured.');
        }
        [$statut, $donnees] = $this->appeler('POST', $this->reglages->idNumero().'/messages', ['json' => [
            'messaging_product' => 'whatsapp',
            'to' => ltrim($numero, '+'),
            'type' => 'text',
            'text' => ['body' => $texte],
        ]], 'WhatsApp did not answer: the message may have gone.');
        $id = $donnees['messages'][0]['id'] ?? null;

        return \is_string($id) ? $id : throw self::refus($statut, $donnees);
    }

    public function lireNumero(): NumeroWhatsapp
    {
        $champs = 'display_phone_number,verified_name,name_status,quality_rating';
        // new_name_status n'existe pas pour tous les numéros : sans lui si Meta le refuse.
        foreach ([$champs.',new_name_status', $champs] as $liste) {
            [$statut, $donnees] = $this->appeler('GET', $this->reglages->idNumero(), ['query' => ['fields' => $liste]], 'WhatsApp did not answer: the number’s status is unknown.');
            if (isset($donnees['display_phone_number'])) {
                return new NumeroWhatsapp(
                    (string) $donnees['display_phone_number'],
                    (string) ($donnees['verified_name'] ?? ''),
                    (string) ($donnees['name_status'] ?? 'NONE'),
                    isset($donnees['new_name_status']) ? (string) $donnees['new_name_status'] : null,
                    isset($donnees['quality_rating']) ? (string) $donnees['quality_rating'] : null,
                );
            }
        }

        throw self::refus($statut, $donnees);
    }

    public function lireModele(string $modele, string $langue): ?ModeleMessage
    {
        [$statut, $donnees] = $this->appeler('GET', $this->reglages->idCompte().'/message_templates', ['query' => [
            'name' => $modele,
            'fields' => 'id,name,language,status,category,rejected_reason,components',
            'limit' => 100,
        ]], 'WhatsApp did not answer: the template’s status is unknown.');
        if (!\is_array($donnees['data'] ?? null)) {
            throw self::refus($statut, $donnees);
        }
        // Le filtre de Meta peut aussi rendre des noms voisins et d'autres langues.
        foreach ($donnees['data'] as $m) {
            if ($modele !== ($m['name'] ?? null) || $langue !== ($m['language'] ?? null)) {
                continue;
            }
            $texte = '';
            $boutons = [];
            foreach ($m['components'] ?? [] as $composant) {
                if ('BODY' === ($composant['type'] ?? null)) {
                    $texte = $composant['text'] ?? '';
                }
                if ('BUTTONS' === ($composant['type'] ?? null)) {
                    foreach ($composant['buttons'] ?? [] as $bouton) {
                        $boutons[] = (string) ($bouton['text'] ?? '');
                    }
                }
            }
            $motif = $m['rejected_reason'] ?? 'NONE';

            return new ModeleMessage((string) $m['id'], $m['status'] ?? '', $m['category'] ?? '', $texte, 'NONE' === $motif ? null : $motif, $boutons);
        }

        return null;
    }

    public function soumettreModele(?string $id, string $modele, string $langue, string $texte, array $exemples, array $boutons, ?array $lien = null): void
    {
        $contenu = ['components' => [
            ['type' => 'BODY', 'text' => $texte, 'example' => ['body_text' => [$exemples]]],
            // Le lien d'abord (bouton 0, celui que complète envoyerModele), puis les réponses rapides :
            // Meta veut des boutons groupés par type.
            ['type' => 'BUTTONS', 'buttons' => [
                ...(null === $lien ? [] : [['type' => 'URL', 'text' => $lien['texte'], 'url' => $lien['adresse'], 'example' => [$lien['exemple']]]]),
                ...array_map(static fn (string $b) => ['type' => 'QUICK_REPLY', 'text' => $b], $boutons),
            ]],
        ]];
        if (null === $id) {
            $contenu = ['name' => $modele, 'language' => $langue, 'category' => 'UTILITY'] + $contenu;
        }
        [$statut, $donnees] = $this->appeler('POST', $id ?? $this->reglages->idCompte().'/message_templates', ['json' => $contenu], 'WhatsApp did not answer: the text may have been submitted. Reload the page before trying again.');
        if (!isset($donnees['id']) && true !== ($donnees['success'] ?? null)) {
            throw self::refus($statut, $donnees);
        }
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{int, array<string, mixed>}
     */
    private function appeler(string $methode, string $chemin, array $options, string $panne): array
    {
        try {
            $reponse = $this->httpClient->request($methode, self::API.$chemin, $options + [
                'auth_bearer' => $this->reglages->jeton(),
                'timeout' => 15,
            ]);
            $donnees = json_decode($reponse->getContent(false), true);

            return [$reponse->getStatusCode(), \is_array($donnees) ? $donnees : []];
        } catch (ExceptionInterface) {
            throw new EnvoiRefuse($panne);
        }
    }

    /** @param array<string, mixed> $donnees */
    private static function refus(int $statut, array $donnees): EnvoiRefuse
    {
        $erreur = $donnees['error'] ?? [];
        $code = $erreur['code'] ?? $statut;

        $detail = $erreur['error_data']['details'] ?? $erreur['error_user_msg'] ?? $erreur['message'] ?? null;
        $refus = ['%detail%' => $detail ?? t('unexpected answer'), '%code%' => $code];
        $explication = self::EXPLICATIONS[$code] ?? null;

        return null === $explication
            ? EnvoiRefuse::traduisible('Refused by WhatsApp: %detail% (code %code%).', $refus)
            : EnvoiRefuse::traduisible('Refused by WhatsApp: %detail% (code %code%). %explication%', [...$refus, '%explication%' => t($explication)]);
    }
}
