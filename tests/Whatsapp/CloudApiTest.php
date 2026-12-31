<?php

namespace App\Tests\Whatsapp;

use App\Tests\Support\BaseVide;
use App\Whatsapp\CloudApi;
use App\Whatsapp\EnvoiRefuse;
use App\Whatsapp\ReglagesWhatsapp;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CloudApiTest extends KernelTestCase
{
    use BaseVide;

    private ReglagesWhatsapp $reglages;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->viderLaBase(static::getContainer()->get(EntityManagerInterface::class));
        $this->reglages = static::getContainer()->get(ReglagesWhatsapp::class);
        $this->reglages->enregistrer('123456789', 'jeton-secret', 'rappel_planning');
    }

    public function testEnvoieLeModele(): void
    {
        $reponse = new MockResponse('{"messages":[{"id":"wamid.X"}]}');
        $id = (new CloudApi(new MockHttpClient($reponse), $this->reglages))->envoyerModele('+33639980001', 'rappel_planning', 'fr', ['Zoé', 'samedi']);

        self::assertSame('wamid.X', $id);
        self::assertSame('https://graph.facebook.com/v27.0/123456789/messages', $reponse->getRequestUrl());
        self::assertContains('Authorization: Bearer jeton-secret', $reponse->getRequestOptions()['headers']);
        self::assertSame([
            'messaging_product' => 'whatsapp',
            'to' => '33639980001',
            'type' => 'template',
            'template' => [
                'name' => 'rappel_planning',
                'language' => ['code' => 'fr'],
                'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Zoé'], ['type' => 'text', 'text' => 'samedi']]]],
            ],
        ], json_decode($reponse->getRequestOptions()['body'], true));
    }

    public function testModeleSansParametre(): void
    {
        $reponse = new MockResponse('{"messages":[{"id":"wamid.Y"}]}');
        (new CloudApi(new MockHttpClient($reponse), $this->reglages))->envoyerModele('+33639980001', 'hello_world', 'en_US', []);

        self::assertSame(
            ['name' => 'hello_world', 'language' => ['code' => 'en_US']],
            json_decode($reponse->getRequestOptions()['body'], true)['template'],
        );
    }

    public function testEnvoieUnTexteLibre(): void
    {
        $reponse = new MockResponse('{"messages":[{"id":"wamid.T"}]}');
        $id = (new CloudApi(new MockHttpClient($reponse), $this->reglages))->envoyerTexte('+33639980001', 'Oui');

        self::assertSame('wamid.T', $id);
        self::assertSame(
            ['messaging_product' => 'whatsapp', 'to' => '33639980001', 'type' => 'text', 'text' => ['body' => 'Oui']],
            json_decode($reponse->getRequestOptions()['body'], true),
        );
    }

    public function testExpliqueEnClairLesRefusFrequents(): void
    {
        $reponse = new MockResponse('{"error":{"message":"(#131037) WhatsApp provided number needs display name approval before message can be sent.","code":131037,"error_data":{"details":"WhatsApp provided number needs display name approval before message can be sent."}}}', ['http_code' => 400]);

        $this->expectExceptionMessage('before message can be sent. (code 131037). Le nom affiché du numéro n’est pas encore approuvé');
        (new CloudApi(new MockHttpClient($reponse), $this->reglages))->envoyerTexte('+33639980001', 'Oui');
    }

    public function testExpliqueUnAccesBloque(): void
    {
        $reponse = new MockResponse('{"error":{"message":"API access blocked.","type":"OAuthException","code":200}}', ['http_code' => 400]);

        $this->expectExceptionMessage('API access blocked. (code 200). Le jeton n’a pas accès à ce compte WhatsApp Business');
        (new CloudApi(new MockHttpClient($reponse), $this->reglages))->envoyerTexte('+33639980001', 'Oui');
    }

    public function testExpliqueUnRefus(): void
    {
        $reponse = new MockResponse('{"error":{"message":"(#132001) Template name does not exist","code":132001}}', ['http_code' => 404]);

        $this->expectException(EnvoiRefuse::class);
        $this->expectExceptionMessage('Template name does not exist (code 132001)');
        (new CloudApi(new MockHttpClient($reponse), $this->reglages))->envoyerModele('+33639980001', 'x', 'fr', []);
    }

    public function testPanneReseau(): void
    {
        $this->expectExceptionMessage('the message may have gone');
        (new CloudApi(new MockHttpClient(new MockResponse('', ['error' => 'coupure'])), $this->reglages))->envoyerModele('+33639980001', 'x', 'fr', []);
    }

    public function testLitLeModeleDeCeNomEtDeCetteLangue(): void
    {
        $this->reglages->enregistrer('123456789', '', 'rappel_planning', '987654321');
        $corps = [['type' => 'BODY', 'text' => 'Bonjour']];
        $reponse = new MockResponse(json_encode(['data' => [
            ['id' => '1', 'name' => 'rappel_planning_2', 'language' => 'fr', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $corps],
            ['id' => '2', 'name' => 'rappel_planning', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $corps],
            ['id' => '3', 'name' => 'rappel_planning', 'language' => 'fr', 'status' => 'REJECTED', 'category' => 'UTILITY', 'rejected_reason' => 'INVALID_FORMAT', 'components' => $corps],
        ]]));
        $modele = (new CloudApi(new MockHttpClient($reponse), $this->reglages))->lireModele('rappel_planning', 'fr');

        self::assertSame(['3', 'REJECTED', 'Bonjour', 'INVALID_FORMAT'], [$modele->id, $modele->statut, $modele->texte, $modele->motif]);
        self::assertStringStartsWith('https://graph.facebook.com/v27.0/987654321/message_templates?', $reponse->getRequestUrl());
        self::assertNull((new CloudApi(new MockHttpClient(new MockResponse('{"data":[]}')), $this->reglages))->lireModele('rappel_planning', 'fr'));
    }

    public function testCreeOuModifieLeModele(): void
    {
        $this->reglages->enregistrer('123456789', '', 'rappel_planning', '987654321');
        $creation = new MockResponse('{"id":"3","status":"PENDING","category":"UTILITY"}');
        $edition = new MockResponse('{"success":true}');
        $api = new CloudApi(new MockHttpClient([$creation, $edition]), $this->reglages);
        $api->soumettreModele(null, 'rappel_planning', 'fr', 'Bonjour {{1}} !', ['Zoé'], ['Oui']);
        $api->soumettreModele('3', 'rappel_planning', 'fr', 'Salut {{1}} !', ['Zoé'], ['Oui']);

        self::assertSame('https://graph.facebook.com/v27.0/987654321/message_templates', $creation->getRequestUrl());
        self::assertSame([
            'name' => 'rappel_planning',
            'language' => 'fr',
            'category' => 'UTILITY',
            'components' => [
                ['type' => 'BODY', 'text' => 'Bonjour {{1}} !', 'example' => ['body_text' => [['Zoé']]]],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Oui']]],
            ],
        ], json_decode($creation->getRequestOptions()['body'], true));
        self::assertSame('https://graph.facebook.com/v27.0/3', $edition->getRequestUrl());
        self::assertSame(['components'], array_keys(json_decode($edition->getRequestOptions()['body'], true)));
    }

    public function testExpliqueLeRefusDUnModele(): void
    {
        $this->expectExceptionMessage('Une seule modification par jour (code 100)');
        $reponse = new MockResponse('{"error":{"message":"Invalid parameter","error_user_msg":"Une seule modification par jour","code":100}}', ['http_code' => 400]);
        (new CloudApi(new MockHttpClient($reponse), $this->reglages))->soumettreModele('3', 'rappel_planning', 'fr', 'x', [], []);
    }
}
