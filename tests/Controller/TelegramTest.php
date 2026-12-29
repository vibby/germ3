<?php

namespace App\Tests\Controller;

use App\Entity\Affectation;
use App\Entity\Personne;
use App\Entity\Poste;
use App\Entity\Trimestre;
use App\Messagerie\Reponse;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Telegram\ReceptionTelegram;
use App\Telegram\ReglagesTelegram;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxSheets;
use App\Tests\Support\FauxTelegram;
use App\Tests\Support\FauxWhatsapp;
use App\Whatsapp\Rappels;
use App\Whatsapp\ReglagesWhatsapp;
use App\Whatsapp\Remplacements;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class TelegramTest extends WebTestCase
{
    use BaseVide;
    use ClockSensitiveTrait;
    use Connexion;

    private const SAMEDI = '2027-01-16';
    private const CHAT_IRIS = '700001';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FauxTelegram $telegram;
    private FauxWhatsapp $whatsapp;
    private Trimestre $trimestre;

    protected function setUp(): void
    {
        $this->client = self::connecter(static::createClient());
        $this->client->disableReboot();
        self::mockTime('2027-01-10 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        $this->telegram = $c->get(FauxTelegram::class);
        $this->telegram->vider();
        $this->whatsapp = $c->get(FauxWhatsapp::class);
        $this->whatsapp->messages = $this->whatsapp->textes = [];
        $c->get(ReglagesWhatsapp::class)->enregistrer('123456', 'jeton', 'rappel_planning', '654321');

        $sono = $this->em->getRepository(Poste::class)->findOneBy(['cle' => 'sonorisation']);
        foreach (['IRIS' => '+33639980001', 'JULES' => '+33639980002', 'KARL' => '+33639980003'] as $nom => $telephone) {
            $personne = new Personne($nom);
            $personne->setRoles([$sono->getRole()]);
            $personne->setTelephone($telephone);
            $personne->donnerAccordWhatsapp(true);
            $this->em->persist($personne);
        }
        $this->em->flush();
        $this->trimestre = $c->get(GenerateurTrimestre::class)->genererVierge(new PeriodeTrimestre(2027, 1));
        $c->get(FauxSheets::class)->taper($this->trimestre->getSpreadsheetId(), 'E9', 'IRIS');
        $c->get(Synchroniseur::class)->tirer($this->trimestre);
    }

    private function personne(string $nom): Personne
    {
        $this->em->clear();

        return $this->em->getRepository(Personne::class)->findOneBy(['nom' => $nom]);
    }

    private function relierLeBot(): void
    {
        $crawler = $this->client->request('GET', '/parametres');
        $this->client->submit($crawler->selectButton('Relier le bot Telegram')->form(['jeton' => '123:abc']));
        $this->client->followRedirect();
    }

    /** @param array<mixed> $notification */
    private function notifier(array $notification, ?string $secret = null): void
    {
        $this->client->request('POST', '/webhook/telegram', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN' => $secret ?? static::getContainer()->get(ReglagesTelegram::class)->secretWebhook(),
        ], content: json_encode($notification));
    }

    private function ecrire(string $chat, string $texte): void
    {
        $this->notifier(['update_id' => 1, 'message' => ['message_id' => 1, 'chat' => ['id' => (int) $chat, 'type' => 'private'], 'from' => ['id' => (int) $chat], 'text' => $texte]]);
        self::assertResponseIsSuccessful();
    }

    private function cliquer(string $chat, string $donnees): void
    {
        $this->notifier(['update_id' => 2, 'callback_query' => ['id' => 'clic-'.\count($this->telegram->clics), 'from' => ['id' => (int) $chat], 'data' => $donnees]]);
        self::assertResponseIsSuccessful();
    }

    /** Iris ouvre le bot par le lien créé depuis sa fiche. */
    private function inscrireIris(): void
    {
        $this->relierLeBot();
        $crawler = $this->client->request('GET', '/personnes/'.$this->personne('IRIS')->getId());
        $this->client->submit($crawler->selectButton('Créer le lien Telegram')->form());
        $crawler = $this->client->followRedirect();
        $lien = $crawler->filter('.g-flash input')->attr('value');
        self::assertSame(1, preg_match('#^https://t\.me/germ_essai_bot\?start=([A-Za-z0-9_-]{20,64})$#', $lien, $m), $lien);
        $this->ecrire(self::CHAT_IRIS, '/start '.$m[1]);
    }

    public function testRelierLeBot(): void
    {
        $crawler = $this->client->request('GET', '/parametres');
        $this->client->submit($crawler->selectButton('Relier le bot Telegram')->form(['jeton' => 'mauvais']));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.g-flash', 'Telegram refuse ce jeton');
        self::assertFalse(static::getContainer()->get(ReglagesTelegram::class)->estConfigure());

        $this->relierLeBot();
        self::assertSelectorTextContains('.g-flash', 'Bot Telegram @germ_essai_bot relié à germ.');
        $reglages = static::getContainer()->get(ReglagesTelegram::class);
        self::assertSame([['http://localhost/webhook/telegram', $reglages->secretWebhook()]], $this->telegram->webhooks);
        self::assertSame(48, \strlen($reglages->secretWebhook()));

        // Sans le secret, Telegram n'est pas reconnu.
        $this->notifier(['message' => ['chat' => ['id' => 1, 'type' => 'private'], 'text' => '/start x']], 'faux');
        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->telegram->messages);
    }

    public function testInscriptionParLeLienDeLaFiche(): void
    {
        $this->inscrireIris();
        $iris = $this->personne('IRIS');
        self::assertSame(self::CHAT_IRIS, $iris->getTelegramChat());
        self::assertTrue($iris->recoitParTelegram());
        self::assertStringStartsWith('Bonjour Iris, c’est Onésime', end($this->telegram->messages)[1]);

        // Le lien ne resert pas ; un autre texte n'est pas lu.
        $this->ecrire('700002', '/start '.str_repeat('x', 30));
        self::assertSame(['700002', 'Ce lien ne marche plus, ou il est incomplet. Demande un nouveau lien à ton responsable de planning.', []], end($this->telegram->messages));
        $this->ecrire(self::CHAT_IRIS, 'Bonjour !');
        self::assertSame(ReceptionTelegram::NE_LIT_PAS, end($this->telegram->messages)[1]);

        $crawler = $this->client->request('GET', '/personnes/'.$iris->getId());
        self::assertSelectorTextContains('[aria-labelledby="telegram"]', 'a ouvert le bot');
        self::assertSame('telegram', $crawler->filter('input[name=canal][checked]')->attr('value'));

        $this->ecrire(self::CHAT_IRIS, '/stop');
        self::assertNull($this->personne('IRIS')->getTelegramChat());
    }

    public function testRappelEtDesistementParTelegram(): void
    {
        $this->inscrireIris();
        $this->telegram->messages = [];
        $rappels = static::getContainer()->get(Rappels::class);
        $iris = $this->personne('IRIS');
        $envoi = $rappels->envoyer($this->trimestre, self::SAMEDI, [$iris->getId() => 0]);
        self::assertSame(1, $envoi['envoyes']);
        self::assertSame([], $this->whatsapp->messages);
        [$chat, $texte, $boutons] = $this->telegram->messages[0];
        self::assertSame(self::CHAT_IRIS, $chat);
        self::assertStringContainsString('tu es au planning du samedi 16 janv. pour sonorisation', $texte);
        self::assertSame(['Je confirme', 'Je ne suis plus disponible'], array_column($boutons, 'texte'));

        // Un bouton venu d'une autre conversation ne compte pas.
        $this->cliquer('700009', $boutons[1]['reponse']);
        self::assertSame('Ce bouton ne marche plus.', end($this->telegram->clics)[1]);
        $this->cliquer(self::CHAT_IRIS, str_replace(':indisponible', ':remplace', $boutons[1]['reponse']));
        self::assertSame('Ce bouton ne marche plus.', end($this->telegram->clics)[1]);

        $this->cliquer(self::CHAT_IRIS, $boutons[1]['reponse']);
        $this->em->clear();
        $place = $this->em->getRepository(Affectation::class)->findOneBy(['date' => new \DateTimeImmutable(self::SAMEDI)]);
        self::assertSame(Statut::Refuse, $place->getStatut());
        self::assertStringContainsString('ta place est libérée', end($this->telegram->messages)[1]);
        $demandes = array_filter($this->whatsapp->messages, fn ($m) => Remplacements::MODELE === $m[1]);
        self::assertSame(['+33639980002', '+33639980003'], array_values(array_column($demandes, 0)));

        // La page des rappels dit par où le message est parti.
        $this->client->request('GET', '/rappels/'.$this->trimestre->getId().'/'.self::SAMEDI);
        self::assertSelectorTextContains('.g-rappel', 'par Telegram');
        self::assertSelectorTextContains('.g-rappel', 'envoyé par Telegram');
    }

    public function testSansConversationPasDeMessage(): void
    {
        $this->relierLeBot();
        $iris = $this->personne('IRIS');
        $iris->choisirCanal(Personne::CANAL_TELEGRAM);
        $this->em->flush();
        $prepare = static::getContainer()->get(Rappels::class)->preparer($this->trimestre, self::SAMEDI);
        self::assertSame('n’a pas encore ouvert le bot Telegram', $prepare[$iris->getId()]['empechement']);
        self::assertSame('r:abc:confirme', Reponse::donneesDuBouton('abc', Reponse::CONFIRME));
        self::assertNull(Reponse::lireLeBouton('r:abc:autre'));
    }
}
