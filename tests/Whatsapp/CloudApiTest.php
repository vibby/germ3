<?php

namespace App\Tests\Whatsapp;

use App\Support\Values;
use App\Tests\Support\EmptyDatabase;
use App\Tests\Support\Given;
use App\Whatsapp\CloudApi;
use App\Whatsapp\SendRefused;
use App\Whatsapp\WhatsappSettings;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class CloudApiTest extends KernelTestCase
{
    use EmptyDatabase;

    private WhatsappSettings $settings;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->emptyDatabase(static::getContainer()->get(EntityManagerInterface::class));
        $this->settings = static::getContainer()->get(WhatsappSettings::class);
        $this->settings->save('123456789', 'jeton-secret', 'rappel_planning');
    }

    public function testSendsTheTemplate(): void
    {
        $response = new MockResponse('{"messages":[{"id":"wamid.X"}]}');
        $id = (new CloudApi(new MockHttpClient($response), $this->settings))->sendTemplate('+33639980001', 'rappel_planning', 'fr', ['Zoé', 'samedi']);

        self::assertSame('wamid.X', $id);
        self::assertSame('https://graph.facebook.com/v27.0/123456789/messages', $response->getRequestUrl());
        self::assertContains('Authorization: Bearer jeton-secret', Given::array($response->getRequestOptions()['headers']));
        self::assertSame([
            'messaging_product' => 'whatsapp',
            'to' => '33639980001',
            'type' => 'template',
            'template' => [
                'name' => 'rappel_planning',
                'language' => ['code' => 'fr'],
                'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Zoé'], ['type' => 'text', 'text' => 'samedi']]]],
            ],
        ], json_decode(Given::string($response->getRequestOptions()['body']), true));
    }

    public function testTemplateWithoutParameter(): void
    {
        $response = new MockResponse('{"messages":[{"id":"wamid.Y"}]}');
        (new CloudApi(new MockHttpClient($response), $this->settings))->sendTemplate('+33639980001', 'hello_world', 'en_US', []);

        self::assertSame(
            ['name' => 'hello_world', 'language' => ['code' => 'en_US']],
            Values::at(json_decode(Given::string($response->getRequestOptions()['body']), true), 'template'),
        );
    }

    public function testSendsAFreeText(): void
    {
        $response = new MockResponse('{"messages":[{"id":"wamid.T"}]}');
        $id = (new CloudApi(new MockHttpClient($response), $this->settings))->sendText('+33639980001', 'Oui');

        self::assertSame('wamid.T', $id);
        self::assertSame(
            ['messaging_product' => 'whatsapp', 'to' => '33639980001', 'type' => 'text', 'text' => ['body' => 'Oui']],
            json_decode(Given::string($response->getRequestOptions()['body']), true),
        );
    }

    public function testExplainsCommonRefusalsPlainly(): void
    {
        $response = new MockResponse('{"error":{"message":"(#131037) WhatsApp provided number needs display name approval before message can be sent.","code":131037,"error_data":{"details":"WhatsApp provided number needs display name approval before message can be sent."}}}', ['http_code' => 400]);

        $this->expectExceptionMessage('before message can be sent. (code 131037). Le nom affiché du numéro n’est pas encore approuvé');
        (new CloudApi(new MockHttpClient($response), $this->settings))->sendText('+33639980001', 'Oui');
    }

    public function testExplainsABlockedAccess(): void
    {
        $response = new MockResponse('{"error":{"message":"API access blocked.","type":"OAuthException","code":200}}', ['http_code' => 400]);

        $this->expectExceptionMessage('API access blocked. (code 200). Le jeton n’a pas accès à ce compte WhatsApp Business');
        (new CloudApi(new MockHttpClient($response), $this->settings))->sendText('+33639980001', 'Oui');
    }

    public function testExplainsARefusal(): void
    {
        $response = new MockResponse('{"error":{"message":"(#132001) Template name does not exist","code":132001}}', ['http_code' => 404]);

        $this->expectException(SendRefused::class);
        $this->expectExceptionMessage('Template name does not exist (code 132001)');
        (new CloudApi(new MockHttpClient($response), $this->settings))->sendTemplate('+33639980001', 'x', 'fr', []);
    }

    public function testNetworkFailure(): void
    {
        $this->expectExceptionMessage('the message may have gone');
        (new CloudApi(new MockHttpClient(new MockResponse('', ['error' => 'coupure'])), $this->settings))->sendTemplate('+33639980001', 'x', 'fr', []);
    }

    public function testReadsTheTemplateOfThisNameAndLanguage(): void
    {
        $this->settings->save('123456789', '', 'rappel_planning', '987654321');
        $body = [['type' => 'BODY', 'text' => 'Bonjour']];
        $response = new MockResponse(json_encode(['data' => [
            ['id' => '1', 'name' => 'rappel_planning_2', 'language' => 'fr', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $body],
            ['id' => '2', 'name' => 'rappel_planning', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => $body],
            ['id' => '3', 'name' => 'rappel_planning', 'language' => 'fr', 'status' => 'REJECTED', 'category' => 'UTILITY', 'rejected_reason' => 'INVALID_FORMAT', 'components' => $body],
        ]], \JSON_THROW_ON_ERROR));
        $template = Given::found((new CloudApi(new MockHttpClient($response), $this->settings))->readTemplate('rappel_planning', 'fr'));

        self::assertSame(['3', 'REJECTED', 'Bonjour', 'INVALID_FORMAT'], [$template->id, $template->status, $template->text, $template->reason]);
        self::assertStringStartsWith('https://graph.facebook.com/v27.0/987654321/message_templates?', $response->getRequestUrl());
        self::assertNull((new CloudApi(new MockHttpClient(new MockResponse('{"data":[]}')), $this->settings))->readTemplate('rappel_planning', 'fr'));
    }

    public function testCreatesOrUpdatesTheTemplate(): void
    {
        $this->settings->save('123456789', '', 'rappel_planning', '987654321');
        $creation = new MockResponse('{"id":"3","status":"PENDING","category":"UTILITY"}');
        $editing = new MockResponse('{"success":true}');
        $api = new CloudApi(new MockHttpClient([$creation, $editing]), $this->settings);
        $api->submitTemplate(null, 'rappel_planning', 'fr', 'Bonjour {{1}} !', ['Zoé'], ['Oui']);
        $api->submitTemplate('3', 'rappel_planning', 'fr', 'Salut {{1}} !', ['Zoé'], ['Oui']);

        self::assertSame('https://graph.facebook.com/v27.0/987654321/message_templates', $creation->getRequestUrl());
        self::assertSame([
            'name' => 'rappel_planning',
            'language' => 'fr',
            'category' => 'UTILITY',
            'components' => [
                ['type' => 'BODY', 'text' => 'Bonjour {{1}} !', 'example' => ['body_text' => [['Zoé']]]],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'QUICK_REPLY', 'text' => 'Oui']]],
            ],
        ], json_decode(Given::string($creation->getRequestOptions()['body']), true));
        self::assertSame('https://graph.facebook.com/v27.0/3', $editing->getRequestUrl());
        self::assertSame(['components'], array_keys(Given::array(json_decode(Given::string($editing->getRequestOptions()['body']), true))));
    }

    public function testAMessageWithoutButtonsHasNoButtonsComponent(): void
    {
        $this->settings->save('123456789', '', 'rappel_planning', '987654321');
        $creation = new MockResponse('{"id":"4","status":"PENDING","category":"UTILITY"}');
        (new CloudApi(new MockHttpClient($creation), $this->settings))->submitTemplate(null, 'merci_trimestre', 'fr', 'Merci {{1}} !', ['Zoé'], []);

        self::assertSame([['type' => 'BODY', 'text' => 'Merci {{1}} !', 'example' => ['body_text' => [['Zoé']]]]],
            Values::at(json_decode(Given::string($creation->getRequestOptions()['body']), true), 'components'));
    }

    public function testExplainsATemplateRefusal(): void
    {
        $this->expectExceptionMessage('Une seule modification par jour (code 100)');
        $response = new MockResponse('{"error":{"message":"Invalid parameter","error_user_msg":"Une seule modification par jour","code":100}}', ['http_code' => 400]);
        (new CloudApi(new MockHttpClient($response), $this->settings))->submitTemplate('3', 'rappel_planning', 'fr', 'x', [], []);
    }
}
