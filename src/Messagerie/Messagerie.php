<?php

namespace App\Messagerie;

use App\Entity\MessageWhatsapp;
use App\Entity\Personne;
use App\Telegram\ClientTelegram;
use App\Telegram\ReglagesTelegram;
use App\Whatsapp\ClientWhatsapp;
use App\Whatsapp\EnvoiRefuse;
use App\Whatsapp\ReglagesWhatsapp;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * Envoie les messages du planning par le canal que chaque personne a choisi.
 *
 * - WhatsApp : un modèle approuvé par Meta ; les réponses arrivent par le webhook.
 * - E-mail : le même texte ; chaque bouton devient un lien personnel vers une
 *   page de germ, où la personne confirme sa réponse (voir ReponseController).
 * - Telegram : le même texte et les mêmes boutons ; un clic revient par le
 *   webhook du bot (voir ReceptionTelegram).
 */
final class Messagerie
{
    public function __construct(
        private readonly ClientWhatsapp $whatsapp,
        private readonly ReglagesWhatsapp $reglages,
        private readonly ClientTelegram $telegram,
        private readonly ReglagesTelegram $reglagesTelegram,
        private readonly MailerInterface $mailer,
        private readonly Environment $twig,
        private readonly UrlGeneratorInterface $urls,
        private readonly LoggerInterface $logger,
        private readonly LiensPersonnels $liensPersonnels,
    ) {
    }

    /**
     * « 1 par WhatsApp, 2 par e-mail ».
     *
     * @param array<string, int> $parCanal
     */
    public static function repartition(array $parCanal): string
    {
        $morceaux = [];
        foreach (Personne::CANAUX as $canal => $libelle) {
            if (($parCanal[$canal] ?? 0) > 0) {
                $morceaux[] = sprintf('%d par %s', $parCanal[$canal], Personne::CANAL_EMAIL === $canal ? 'e-mail' : $libelle);
            }
        }

        return implode(', ', $morceaux);
    }

    public function whatsappEstPret(): bool
    {
        return $this->reglages->estConfigure();
    }

    /** Pourquoi on ne peut pas écrire à cette personne, ou null. */
    public function empechement(Personne $personne): ?string
    {
        if ($personne->recoitParEmail()) {
            return null === $personne->getEmail() ? 'pas d’adresse e-mail' : null;
        }
        if ($personne->recoitParTelegram()) {
            return match (true) {
                !$this->reglagesTelegram->estConfigure() => 'Telegram n’est pas configuré',
                null === $personne->getTelegramChat() => 'n’a pas encore ouvert le bot Telegram',
                default => null,
            };
        }

        return match (true) {
            null === $personne->getTelephone() => 'WhatsApp sans numéro',
            null === $personne->getAccordWhatsappLe() => 'WhatsApp sans son accord',
            !$this->reglages->estConfigure() => 'WhatsApp n’est pas configuré',
            default => null,
        };
    }

    /**
     * Envoie le message du journal et note comment il est parti.
     *
     * @param list<string> $parametres valeurs de {{1}}, {{2}}… du modèle WhatsApp
     * @param ?string      $jetonDisponibilites lien personnel vers les disponibilités, si le message en a un
     * @param list<string> $reponses    les réponses possibles, parmi Reponse::*
     *
     * @throws EnvoiRefuse
     */
    public function envoyer(MessageWhatsapp $message, string $modele, array $parametres, ?string $jetonDisponibilites = null, array $reponses = []): void
    {
        $personne = $message->getPersonne();
        if ($personne->recoitParTelegram()) {
            // Court : Telegram limite les données d'un bouton à 64 octets.
            $jeton = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
            $message->parCanal(Personne::CANAL_TELEGRAM, $jeton);
            $boutons = array_map(fn (string $r) => ['texte' => Reponse::libelle($r), 'reponse' => Reponse::donneesDuBouton($jeton, $r)], $reponses);
            if (null !== $jetonDisponibilites) {
                $boutons[] = ['texte' => 'Mes disponibilités', 'adresse' => $this->urls->generate('disponibilites', ['jeton' => $jetonDisponibilites], UrlGeneratorInterface::ABSOLUTE_URL)];
            }
            $message->envoye($this->telegram->envoyer((string) $personne->getTelegramChat(), $message->getTexte(), $boutons));

            return;
        }
        if (!$personne->recoitParEmail()) {
            $message->envoye($this->whatsapp->envoyerModele((string) $personne->getTelephone(), $modele, ReglagesWhatsapp::LANGUE, $parametres, $jetonDisponibilites));

            return;
        }

        $jeton = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $message->parCanal(Personne::CANAL_EMAIL, $jeton);
        $liens = [];
        foreach ($reponses as $reponse) {
            $liens[] = ['texte' => Reponse::libelle($reponse), 'adresse' => $this->urls->generate('reponse', ['jeton' => $jeton, 'reponse' => $reponse], UrlGeneratorInterface::ABSOLUTE_URL)];
        }
        if (null !== $jetonDisponibilites) {
            $liens[] = ['texte' => 'Mes disponibilités', 'adresse' => $this->urls->generate('disponibilites', ['jeton' => $jetonDisponibilites], UrlGeneratorInterface::ABSOLUTE_URL)];
        }
        $this->courriel($personne, self::objet($message), $message->getTexte(), $liens);
        $message->envoye('email');
    }

    /** Un mot sans réponse attendue (« Merci, c'est noté »). Un échec est seulement noté dans le journal. */
    public function ecrire(Personne $personne, string $texte): void
    {
        try {
            if ($personne->recoitParTelegram()) {
                if (null !== $personne->getTelegramChat()) {
                    $this->telegram->envoyer($personne->getTelegramChat(), $texte);
                }
            } elseif ($personne->recoitParEmail()) {
                if (null !== $personne->getEmail()) {
                    $this->courriel($personne, 'Planning : '.mb_strimwidth($texte, 0, 60, '…'), $texte, []);
                }
            } elseif (null !== $personne->getTelephone()) {
                $this->whatsapp->envoyerTexte($personne->getTelephone(), $texte);
            }
        } catch (\Throwable $e) {
            $this->logger->info('Message à {nom} non envoyé : {erreur}', ['nom' => $personne->getNom(), 'erreur' => $e->getMessage()]);
        }
    }

    /**
     * @param list<array{texte: string, adresse: string}> $liens
     *
     * @throws EnvoiRefuse
     */
    private function courriel(Personne $personne, string $objet, string $texte, array $liens): void
    {
        // Au pied de chaque e-mail : sans réponse possible au bot, c'est le seul chemin vers ses services et ses réglages.
        $variables = ['texte' => $texte, 'liens' => $liens, 'pied' => null === $personne->getId() ? [] : $this->liensPersonnels->creer($personne)];
        try {
            $this->mailer->send((new Email())
                ->to((string) $personne->getEmail())
                ->subject($objet)
                ->text($this->twig->render('messagerie/email.txt.twig', $variables))
                ->html($this->twig->render('messagerie/email.html.twig', $variables)));
        } catch (TransportExceptionInterface $e) {
            throw EnvoiRefuse::traduisible('E-mail refusé : %erreur%', ['%erreur%' => $e->getMessage()], $e);
        }
    }

    private static function objet(MessageWhatsapp $message): string
    {
        $date = \App\Planning\Synchronisation\Synchroniseur::dateLisible($message->getDate()->format('Y-m-d'));

        return match (true) {
            null !== $message->getDemande() => sprintf('Planning : une place à reprendre le %s', $date),
            MessageWhatsapp::SUJET_DISPONIBILITES === $message->getSujet() => 'Planning : tes disponibilités',
            MessageWhatsapp::SUJET_SERVICES === $message->getSujet() => 'Planning : tes services du trimestre',
            default => sprintf('Planning : rappel pour le %s', $date),
        };
    }
}
