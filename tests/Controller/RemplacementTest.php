<?php

namespace App\Tests\Controller;

use App\Entity\Assignment;
use App\Entity\Alert;
use App\Entity\ReplacementRequest;
use App\Entity\SentMessage;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Quarter;
use App\Planning\Disponibilites\Disponibilites;
use App\Planning\Statut;
use App\Planning\Synchronisation\Synchroniseur;
use App\Planning\Trimestre\GenerateurTrimestre;
use App\Planning\Trimestre\PeriodeTrimestre;
use App\Tests\Support\BaseVide;
use App\Tests\Support\Connexion;
use App\Tests\Support\FauxSheets;
use App\Tests\Support\FauxWhatsapp;
use App\Whatsapp\Remplacements;
use App\Whatsapp\ReglagesWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

final class RemplacementTest extends WebTestCase
{
    use BaseVide;
    use ClockSensitiveTrait;
    use Connexion;

    private const SECRET = '0123456789abcdef0123456789abcdef';
    private const SAMEDI = '2027-01-16';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FauxSheets $sheets;
    private FauxWhatsapp $whatsapp;
    private \App\Entity\Quarter $trimestre;

    protected function setUp(): void
    {
        $this->client = self::connecter(static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']));
        $this->client->disableReboot();
        self::mockTime('2027-01-10 12:00');
        $c = static::getContainer();
        $this->em = $c->get(EntityManagerInterface::class);
        $this->viderLaBase($this->em);
        $this->sheets = $c->get(FauxSheets::class);
        $this->sheets->panne = null;
        $this->whatsapp = $c->get(FauxWhatsapp::class);
        $this->whatsapp->messages = $this->whatsapp->textes = [];
        $this->whatsapp->refuse = null;

        $reglages = $c->get(ReglagesWhatsapp::class);
        $reglages->enregistrer('123456', 'jeton', 'rappel_planning', '654321');
        $reglages->enregistrerReception(self::SECRET);

        $sono = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'sonorisation']);
        $video = $this->em->getRepository(\App\Entity\Duty::class)->findOneBy(['key' => 'video']);
        // nom => [poste, téléphone, accord]
        foreach ([
            'IRIS' => [$sono, '+33639980001', true],
            'JULES' => [$sono, '+33639980002', true],
            'KARL' => [$sono, '+33639980003', true],
            'LÉA' => [$sono, '+33639980004', true],   // pas disponible ce samedi
            'MONA' => [$sono, '+33639980005', false], // pas d'accord pour WhatsApp
            'NILS' => [$sono, null, true],            // pas de numéro
            'OLGA' => [$video, '+33639980007', true], // pas le poste
        ] as $nom => [$poste, $telephone, $accord]) {
            $personne = new \App\Entity\Person($nom);
            $personne->setRoles([$poste->getRole()]);
            $personne->setPhone($telephone);
            $personne->giveWhatsappConsent($accord);
            $this->em->persist($personne);
        }
        $this->em->flush();
        $periode = new PeriodeTrimestre(2027, 1);
        $c->get(Disponibilites::class)->repondre($this->personne('LÉA'), $periode, array_values(array_diff($periode->samedis(), [self::SAMEDI])));

        $this->trimestre = $c->get(GenerateurTrimestre::class)->genererVierge($periode);
        // Iris à la sono le 16 janvier.
        $this->sheets->taper($this->trimestre->getSpreadsheetId(), 'E9', 'IRIS');
        $c->get(Synchroniseur::class)->tirer($this->trimestre);
        $rappel = new \App\Entity\SentMessage($this->personne('IRIS'), new \DateTimeImmutable(self::SAMEDI), 'Rappel');
        $rappel->sent('rappel-iris');
        $this->em->persist($rappel);
        $this->em->flush();
    }

    private function personne(string $nom): \App\Entity\Person
    {
        return $this->em->getRepository(\App\Entity\Person::class)->findOneBy(['name' => $nom]);
    }

    /** Le lien d'un bouton dans le dernier e-mail envoyé à cette adresse. */
    private function lienDeLEmail(string $adresse, string $bouton): string
    {
        $courriels = array_values(array_filter(self::getMailerMessages(), fn ($m) => $m->getTo()[0]->getAddress() === $adresse));
        self::assertNotEmpty($courriels, 'un e-mail pour '.$adresse);
        $texte = end($courriels)->getTextBody();
        self::assertSame(1, preg_match('#'.preg_quote($bouton, '#').' : (https?://\S+)#u', $texte, $m), $texte);

        return parse_url($m[1], \PHP_URL_PATH);
    }

    private function parEmail(string $nom, string $adresse): void
    {
        $personne = $this->personne($nom);
        $personne->setEmail($adresse);
        $personne->chooseChannel(\App\Entity\Person::CHANNEL_EMAIL);
        $this->em->flush();
    }

    public function testRappelParEmailEtDesistementParLien(): void
    {
        $this->parEmail('IRIS', 'iris@example.org');
        $rappels = static::getContainer()->get(\App\Whatsapp\Rappels::class);
        $prepares = $rappels->preparer($this->trimestre, self::SAMEDI);
        $iris = $this->personne('IRIS');
        self::assertNull($prepares[$iris->getId()]['empechement']);
        $envoi = $rappels->envoyer($this->trimestre, self::SAMEDI, [$iris->getId() => $prepares[$iris->getId()]['dernier']->getId()]);
        self::assertSame(1, $envoi['envoyes']);
        self::assertSame([], $this->whatsapp->messages, 'rien par WhatsApp');
        $courriel = self::getMailerMessages()[0];
        self::assertSame('Planning : rappel pour le samedi 16 janv.', $courriel->getSubject());
        self::assertStringContainsString('tu es au planning du samedi 16 janv. pour sonorisation', $courriel->getTextBody());

        $lien = $this->lienDeLEmail('iris@example.org', 'Je ne suis plus disponible');
        // Ouvrir le lien ne change rien : une messagerie peut l'avoir vérifié.
        $crawler = $this->client->request('GET', $lien);
        self::assertResponseIsSuccessful();
        self::assertSame(Statut::Planifie, $this->place()->getStatus());
        self::assertSame('no-referrer', $this->client->getResponse()->headers->get('Referrer-Policy'));

        $this->client->submit($crawler->selectButton('Envoyer ma réponse')->form());
        self::assertSelectorTextContains('#merci', 'ta place est libérée');
        self::assertSame(Statut::Refuse, $this->place()->getStatus());
        self::assertSame(['+33639980002', '+33639980003'], array_keys($this->demandesRecues()));
        $crawler = $this->client->request('GET', '/personnes/'.$this->personne('IRIS')->getId());
        self::assertStringContainsString('lien d’un e-mail', $crawler->filter('[data-historique]')->text());

        // Un lien inventé, ou une réponse que ce message ne propose pas.
        $this->client->request('GET', '/reponse/inconnu/confirme');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', str_replace('/indisponible', '/remplace', $lien));
        self::assertResponseStatusCodeSame(404);
    }

    public function testChaqueEmailPorteLesLiensDesServicesEtDesReglages(): void
    {
        $this->parEmail('IRIS', 'iris@example.org');
        $rappels = static::getContainer()->get(\App\Whatsapp\Rappels::class);
        $iris = $this->personne('IRIS');
        $prepares = $rappels->preparer($this->trimestre, self::SAMEDI);
        $rappels->envoyer($this->trimestre, self::SAMEDI, [$iris->getId() => $prepares[$iris->getId()]['dernier']->getId()]);
        $courriel = self::getMailerMessages()[0];
        self::assertStringContainsString('Tes prochains services', (string) $courriel->getHtmlBody());
        self::assertStringContainsString('Modifier tes paramètres', (string) $courriel->getHtmlBody());

        // Les services, puis les réglages : Iris passe à WhatsApp.
        $this->client->request('GET', $this->lienDeLEmail('iris@example.org', 'Tes prochains services'));
        self::assertResponseIsSuccessful();
        $crawler = $this->client->request('GET', $this->lienDeLEmail('iris@example.org', 'Modifier tes paramètres'));
        self::assertResponseIsSuccessful();
        $formulaire = $crawler->selectButton('Enregistrer mes choix')->form();
        $formulaire['canal']->select('whatsapp');
        $formulaire['accord_whatsapp']->tick();
        $this->client->submit($formulaire, ['telephone' => '06 39 98 00 01']);
        self::assertResponseRedirects();
        $this->em->clear();
        self::assertSame(\App\Entity\Person::CHANNEL_WHATSAPP, $this->personne('IRIS')->getChannel());

        // Un simple mot (« Merci, c'est noté ») les porte aussi.
        $this->parEmail('IRIS', 'iris@example.org');
        static::getContainer()->get(\App\Messagerie\Messagerie::class)->ecrire($this->personne('IRIS'), 'Merci, c’est noté.');
        self::assertStringContainsString('Modifier tes paramètres : http', end(self::getMailerMessages())->getTextBody());
    }

    public function testRemplacementAccepteParEmail(): void
    {
        $this->parEmail('JULES', 'jules@example.org');
        $this->bouton('w1', 'Je ne peux pas', 'rappel-iris', '+33639980001');
        self::assertSame(['+33639980003'], array_keys($this->demandesRecues()), 'Karl par WhatsApp, Jules par e-mail');
        self::assertStringContainsString('à 2 personne(s)', $this->alertes()[0]);

        $crawler = $this->client->request('GET', $this->lienDeLEmail('jules@example.org', 'Je le remplace'));
        $this->client->submit($crawler->selectButton('Envoyer ma réponse')->form());
        self::assertSelectorTextContains('#merci', 'Merci Jules ! C’est noté : le samedi 16 janv., tu es au poste sonorisation.');
        self::assertSame('JULES', $this->place()->getPerson()->getName());
        self::assertStringContainsString('Jules remplace Iris (réponse par e-mail)', $this->alertes()[1]);
        self::assertSame([['+33639980003', 'C’est réglé pour le samedi 16 janv., quelqu’un a pris la place. Merci Karl !']], $this->whatsapp->textes);
    }

    public function testServicesDuTrimestreParEmail(): void
    {
        $this->parEmail('IRIS', 'iris@example.org');
        $resume = static::getContainer()->get(\App\Planning\Cycle\EnvoiDesSabbats::class)->executer(new PeriodeTrimestre(2027, 1));
        self::assertStringStartsWith('1 personne(s) ont reçu leurs services : 1 par e-mail.', $resume);
        self::assertStringStartsWith('/disponibilites/', $this->lienDeLEmail('iris@example.org', 'Mes disponibilités'));

        $crawler = $this->client->request('GET', $this->lienDeLEmail('iris@example.org', 'Tout est bon'));
        $this->client->submit($crawler->selectButton('Envoyer ma réponse')->form());
        self::assertSelectorTextContains('#merci', '1 service(s) confirmé(s)');
        self::assertSame(Statut::Confirme, $this->place()->getStatus());
    }

    public function testServicesDuTrimestreEtToutEstBon(): void
    {
        $resume = static::getContainer()->get(\App\Planning\Cycle\EnvoiDesSabbats::class)->executer(new PeriodeTrimestre(2027, 1));

        self::assertStringStartsWith('1 personne(s) ont reçu leurs services : 1 par WhatsApp.', $resume);
        self::assertSame([['+33639980001', \App\Planning\Cycle\EnvoiDesSabbats::MODELE, 'fr', ['Iris', 'janvier – mars 2027', 'samedi 16 janv. (sonorisation)']]], $this->whatsapp->messages);
        self::assertNotEmpty($this->whatsapp->liens[0], 'le bouton ouvre ses disponibilités');

        $this->bouton('w9', 'Tout est bon', 'wamid.1', '+33639980001');
        $this->em->clear();
        $place = $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy(['person' => $this->personne('IRIS')]);
        self::assertSame(Statut::Confirme, $place->getStatus());
        self::assertSame([], $this->demandesRecues());

        // Relancée, l'étape n'écrit pas deux fois.
        static::getContainer()->get(\App\Planning\Cycle\EnvoiDesSabbats::class)->executer(new PeriodeTrimestre(2027, 1));
        self::assertCount(1, $this->whatsapp->messages);
    }

    public function testPlusDisponibleSurSaPageLanceUnRemplacement(): void
    {
        $jeton = static::getContainer()->get(Disponibilites::class)->creerLien($this->personne('IRIS'), new PeriodeTrimestre(2027, 1));
        $this->client->request('POST', '/disponibilites/'.$jeton, ['reponse' => [self::SAMEDI => \App\Entity\AvailabilityResponse::UNAVAILABLE]]);
        self::assertResponseRedirects();
        $crawler = $this->client->request('GET', '/personnes/'.$this->personne('IRIS')->getId());
        self::assertSame('page des disponibilités Disponibilités de janvier – mars 2027 : pas disponible le samedi 16 janv.', trim(preg_replace('/\s+\d{2}\/\d{2}\/\d{4} à \d{2}:\d{2}/', '', $crawler->filter('[data-historique]')->text())));

        $this->em->clear();
        $place = $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy(['person' => $this->personne('IRIS')]);
        self::assertSame(Statut::Refuse, $place->getStatus());
        self::assertSame(['+33639980002', '+33639980003'], array_keys($this->demandesRecues()));
        self::assertStringContainsString('Iris ne peut pas venir', $this->alertes()[0]);

        // Une deuxième réponse identique ne relance rien.
        $this->client->request('POST', '/disponibilites/'.$jeton, ['reponse' => [self::SAMEDI => \App\Entity\AvailabilityResponse::UNAVAILABLE]]);
        self::assertCount(2, $this->demandesRecues());
    }

    /** Clic sur un bouton d'un message envoyé, depuis le téléphone de la personne. */
    private function bouton(string $id, string $texte, string $cite, string $telephone): void
    {
        $numero = ltrim($telephone, '+');
        $corps = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => [
            'contacts' => [['profile' => ['name' => 'X'], 'wa_id' => $numero]],
            'messages' => [['id' => $id, 'from' => $numero, 'timestamp' => '1799600000', 'type' => 'button', 'button' => ['text' => $texte, 'payload' => $texte], 'context' => ['id' => $cite]]],
        ]]]]]]);
        $this->client->request('POST', '/webhook/whatsapp', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $corps, self::SECRET)], content: $corps);
        self::assertResponseIsSuccessful();
    }

    /** @return array<string, string> numéro => identifiant du message de demande reçu */
    private function demandesRecues(): array
    {
        $recues = [];
        foreach ($this->whatsapp->messages as $i => [$numero, $modele]) {
            if (Remplacements::MODELE === $modele) {
                $recues[$numero] = 'wamid.'.($i + 1);
            }
        }

        return $recues;
    }

    /** @return list<string> */
    private function alertes(): array
    {
        $this->em->clear();

        return array_map(fn (\App\Entity\Alert $a) => $a->getMessage(), $this->em->getRepository(\App\Entity\Alert::class)->findBy([], ['id' => 'ASC']));
    }

    private function place(): \App\Entity\Assignment
    {
        $this->em->clear();

        return $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy(['date' => new \DateTimeImmutable(self::SAMEDI)]);
    }

    public function testLePremierVolontairePrendLaPlace(): void
    {
        $this->bouton('w1', 'Je ne peux pas', 'rappel-iris', '+33639980001');

        // Seuls Jules et Karl peuvent remplacer.
        $recues = $this->demandesRecues();
        self::assertSame(['+33639980002', '+33639980003'], array_keys($recues));
        self::assertSame(['Jules', 'Iris', 'sonorisation', 'samedi 16 janv'], $this->whatsapp->messages[0][3]);
        self::assertStringContainsString('proposée par WhatsApp à 2 personne(s)', $this->alertes()[0]);
        self::assertSame(Statut::Refuse, $this->place()->getStatus());

        $this->bouton('w2', 'Je le remplace', $recues['+33639980002'], '+33639980002');

        $place = $this->place();
        self::assertSame('JULES', $place->getPerson()->getName());
        self::assertSame(Statut::Confirme, $place->getStatus());
        self::assertSame('JULES', $this->sheets->lire($this->trimestre->getSpreadsheetId())[8][4], 'Écrit dans le Google Sheet.');
        $demande = $this->em->getRepository(\App\Entity\ReplacementRequest::class)->findOneBy([]);
        self::assertSame(\App\Entity\ReplacementRequest::FILLED, $demande->getState());
        self::assertStringContainsString('Jules remplace Iris', $this->alertes()[1]);
        self::assertSame([
            ['+33639980002', 'Merci Jules ! C’est noté : le samedi 16 janv., tu es au poste sonorisation.'],
            ['+33639980003', 'C’est réglé pour le samedi 16 janv., quelqu’un a pris la place. Merci Karl !'],
        ], $this->whatsapp->textes);

        // Karl répond trop tard.
        $this->bouton('w3', 'Je le remplace', $recues['+33639980003'], '+33639980003');
        self::assertSame(['+33639980003', 'Merci Karl ! La place du samedi 16 janv. est déjà prise.'], end($this->whatsapp->textes));
        self::assertSame('JULES', $this->place()->getPerson()->getName());
    }

    public function testPasCetteFoisNeChangeRien(): void
    {
        $this->bouton('w1', 'Je ne peux pas', 'rappel-iris', '+33639980001');
        $this->bouton('w2', 'Pas cette fois', $this->demandesRecues()['+33639980002'], '+33639980002');

        self::assertSame('IRIS', $this->place()->getPerson()->getName());
        self::assertSame([], $this->whatsapp->textes);
        self::assertTrue($this->em->getRepository(\App\Entity\ReplacementRequest::class)->findOneBy([])->isOpen());
    }

    public function testSansVolontaireLeResponsableEstPrevenu(): void
    {
        $this->bouton('w1', 'Je ne peux pas', 'rappel-iris', '+33639980001');
        $remplacements = static::getContainer()->get(Remplacements::class);

        self::assertSame(0, $remplacements->cloreLesEchues(), 'Pas encore l’échéance.');
        // 48 heures plus tard.
        self::mockTime('2027-01-12 12:01');
        self::assertSame(1, $remplacements->cloreLesEchues());
        self::assertStringContainsString('personne n’a accepté de remplacer Iris', end($this->alertes()));
        self::assertSame(\App\Entity\ReplacementRequest::UNANSWERED, $this->em->getRepository(\App\Entity\ReplacementRequest::class)->findOneBy([])->getState());
    }

    public function testLaVeilleAuSoirAuPlusTard(): void
    {
        self::mockTime('2027-01-14 18:00');
        $this->bouton('w1', 'Je ne peux pas', 'rappel-iris', '+33639980001');
        $demande = $this->em->getRepository(\App\Entity\ReplacementRequest::class)->findOneBy([]);
        self::assertSame('2027-01-15 20:00', $demande->getDeadline()->setTimezone(new \DateTimeZone('Europe/Paris'))->format('Y-m-d H:i'));
    }

    public function testSansCandidatLeResponsableDoitChercher(): void
    {
        foreach (['JULES', 'KARL'] as $nom) {
            $this->personne($nom)->giveWhatsappConsent(false);
        }
        $this->em->flush();

        $this->bouton('w1', 'Je ne peux pas', 'rappel-iris', '+33639980001');

        self::assertSame([], $this->demandesRecues());
        self::assertStringContainsString('personne de disponible n’a pu être prévenu', $this->alertes()[0]);
        self::assertSame(0, $this->em->getRepository(\App\Entity\ReplacementRequest::class)->count([]));
    }
}
