<?php

namespace App\Tests\Controller;

use App\Entity\AvailabilityResponse;
use App\Entity\Person;
use App\Entity\ReceivedMessage;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\FakeWhatsapp;
use App\Whatsapp\DemoTour;
use App\Whatsapp\WhatsappSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** Someone unknown writes to the number: presentation, then the demo, with its pages in the application. */
final class WhatsappDemoTest extends WebTestCase
{
    use EmptyDatabase;

    private const SECRET = '0123456789abcdef0123456789abcdef';

    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private FakeWhatsapp $whatsapp;

    protected function setUp(): void
    {
        $this->client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->client->disableReboot();
        $this->em = static::getContainer()->get(EntityManagerInterface::class);
        $this->emptyDatabase($this->em);
        static::getContainer()->get('cache.app')->clear();
        $this->whatsapp = static::getContainer()->get(FakeWhatsapp::class);
        $this->whatsapp->texts = $this->whatsapp->buttons = [];
        static::getContainer()->get(WhatsappSettings::class)->saveReception(self::SECRET);
    }

    /** @param array<string, mixed> $message */
    private function receive(string $from, string $id, array $message): void
    {
        $value = ['contacts' => [['profile' => ['name' => 'Someone'], 'wa_id' => $from]], 'messages' => [['id' => $id, 'from' => $from, 'timestamp' => '1798131600'] + $message]];
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => $value]]]]], \JSON_THROW_ON_ERROR);
        $this->client->request('POST', '/webhook/whatsapp', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, self::SECRET)], content: $body);
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
    }

    private function tap(string $from, string $id, string $step): void
    {
        $this->receive($from, $id, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => DemoTour::PREFIX.$step, 'title' => 'x']]]);
    }

    /** @return array{string, string, array<string, string>, ?string} */
    private function last(): array
    {
        $last = end($this->whatsapp->buttons);
        self::assertIsArray($last);

        return $last;
    }

    public function testSomeoneUnknownIsToldWhoWritesOnceADay(): void
    {
        $this->receive('33611112222', 'wamid.a', ['type' => 'text', 'text' => ['body' => 'Bonjour, c’est qui ?']]);

        [$to, $text, $buttons] = $this->last();
        self::assertSame('+33611112222', $to);
        self::assertStringContainsString('assistant de germ', $text);
        self::assertStringContainsString('/fr', $text);
        self::assertSame(['demo:availability' => 'Voir une démo'], $buttons);
        self::assertStringNotContainsStringIgnoringCase('église', $text);
        // Their message is kept for the coordinators, as before.
        self::assertCount(1, $this->em->getRepository(ReceivedMessage::class)->findAll());

        $this->receive('33611112222', 'wamid.b', ['type' => 'text', 'text' => ['body' => 'Allo ?']]);
        self::assertCount(1, $this->whatsapp->buttons);
        self::assertSame([], $this->whatsapp->texts);
    }

    public function testTheDemoPlaysEveryStepWithoutRecordingAnything(): void
    {
        $steps = ['availability' => 'services', 'services' => 'reminder', 'reminder' => 'confirm', 'cancel' => 'replace', 'replace' => 'availability'];
        $n = 0;
        foreach ($steps as $step => $next) {
            $this->tap('33611112222', 'wamid.t'.++$n, $step);
            [$to, $text, $buttons] = $this->last();
            self::assertSame('+33611112222', $to);
            self::assertArrayHasKey(DemoTour::PREFIX.$next, $buttons, $step);
            foreach ($buttons as $title) {
                self::assertLessThanOrEqual(20, mb_strlen($title));
            }
            self::assertLessThanOrEqual(1024, mb_strlen($text), $step);
        }
        self::assertCount(5, $this->whatsapp->buttons);
        self::assertStringContainsString('Camille', $this->whatsapp->buttons[0][1]);
        self::assertStringContainsString('http://localhost/fr/demo/disponibilites', $this->whatsapp->buttons[0][1]);
        self::assertStringContainsString('/fr/demo/mes-services', $this->whatsapp->buttons[4][1]);
        self::assertStringContainsString('/fr/demo/mon-compte', $this->whatsapp->buttons[4][1]);
        self::assertStringEndsWith("👉 S’inscrire\nhttp://localhost/fr#rejoindre", $this->whatsapp->buttons[4][1]);
        self::assertStringContainsString('Noah', $this->whatsapp->buttons[3][1]);
        self::assertSame([], $this->em->getRepository(ReceivedMessage::class)->findAll());
        self::assertSame([], $this->em->getRepository(Person::class)->findAll());

        // The same tap delivered twice by Meta: played once.
        $this->tap('33611112222', 'wamid.t1', 'availability');
        self::assertCount(5, $this->whatsapp->buttons);
    }

    public function testTheDemoSpeaksTheLanguageOfTheNumber(): void
    {
        $this->tap('4915112345678', 'wamid.de', 'availability');
        self::assertStringContainsString('/de/demo/verfuegbarkeit', $this->last()[1]);
        self::assertSame(['demo:services' => 'Weiter'], $this->last()[2]);
        self::assertSame('en', DemoTour::language('+14155550100'));
        self::assertSame('pt', DemoTour::language('+5511999990000'));
        self::assertSame('fr', DemoTour::language('+33611112222'));
    }

    public function testTheDemoPagesAnswerWithoutSaving(): void
    {
        $crawler = $this->client->request('GET', '/fr/demo/disponibilites');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#demo-notice');
        $saturday = $crawler->filter('[data-saturday]')->first()->attr('data-saturday');
        $this->client->submit($crawler->filter('form.g-stack')->form(), ['response['.$saturday.']' => AvailabilityResponse::UNAVAILABLE]);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#thanks');
        self::assertNotNull($this->client->getCrawler()->filter('input[name="response['.$saturday.']"][value="non"]')->attr('checked'));

        $crawler = $this->client->request('GET', '/fr/demo/mes-services');
        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('[data-service]'));
        self::assertSelectorNotExists('#calendar');
        $this->client->submit($crawler->filter('[data-service] form')->eq(1)->form());
        self::assertSelectorTextContains('#thanks', 'ta place est libérée');
        self::assertCount(1, $this->client->getCrawler()->filter('[data-service] .g-badge, [data-service] [class*=warning]')->reduce(fn ($n) => str_contains($n->text(), 'indisponible')));
        // The next withdrawal keeps the first one.
        $this->client->submit($this->client->getCrawler()->filter('[data-service] form')->eq(1)->form());
        self::assertCount(1, $this->client->getCrawler()->filter('[data-service] form'));

        $crawler = $this->client->request('GET', '/fr/demo/mon-compte');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form')->last()->form(), ['phone' => '']);
        self::assertResponseStatusCodeSame(422);
        $this->client->submit($this->client->getCrawler()->filter('form')->last()->form(), ['channel' => 'email']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#thanks');
        $this->client->clickLink('Voir mes prochains services');
        self::assertRouteSame('demo_services');

        self::assertSame([], $this->em->getRepository(Person::class)->findAll());
        self::assertSame([], $this->em->getRepository(AvailabilityResponse::class)->findAll());
    }
}
