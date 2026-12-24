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

    public function testExpliqueUnRefus(): void
    {
        $reponse = new MockResponse('{"error":{"message":"(#132001) Template name does not exist","code":132001}}', ['http_code' => 404]);

        $this->expectException(EnvoiRefuse::class);
        $this->expectExceptionMessage('Template name does not exist (code 132001)');
        (new CloudApi(new MockHttpClient($reponse), $this->reglages))->envoyerModele('+33639980001', 'x', 'fr', []);
    }

    public function testPanneReseau(): void
    {
        $this->expectExceptionMessage('peut-être parti');
        (new CloudApi(new MockHttpClient(new MockResponse('', ['error' => 'coupure'])), $this->reglages))->envoyerModele('+33639980001', 'x', 'fr', []);
    }
}
