<?php

namespace App\Tests\Controller;

use App\Language\Languages;
use App\Tests\Support\EmptyDatabase;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\TranslatorBagInterface;
use Symfony\Component\Yaml\Yaml;

final class LanguageTest extends WebTestCase
{
    use EmptyDatabase;

    public function testTheBrowserLanguageThenTheSwitchersChoice(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'de-DE,de;q=0.9,en;q=0.5']);
        $this->emptyDatabase(static::getContainer()->get(EntityManagerInterface::class));

        $crawler = $client->request('GET', '/connexion');
        self::assertSame('de', $crawler->filter('html')->attr('lang'));
        self::assertSelectorTextContains('h1', 'Anmeldung');

        // The switcher keeps the language in a cookie and goes back to the page, at its address in that language.
        $client->click($crawler->filter('.g-languages a[hreflang="es"]')->link());
        self::assertResponseRedirects('/es/iniciar-sesion');
        $cookie = $client->getCookieJar()->get(Languages::COOKIE);
        self::assertSame('es', $cookie?->getValue());
        self::assertTrue($cookie->isHttpOnly());

        $client->followRedirect();
        self::assertSelectorTextContains('h1', 'Inicio de sesión');
        self::assertSelectorExists('.g-languages a[hreflang="es"][aria-current]');

        // An unknown language does not exist.
        $client->request('GET', '/langue/it');
        self::assertResponseStatusCodeSame(404);
    }

    public function testEachPageHasOneAddressPerLanguage(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'fr']);
        $this->emptyDatabase(static::getContainer()->get(EntityManagerInterface::class));

        // A language's address is a choice, even in a French browser; its links stay in that language.
        $crawler = $client->request('GET', '/de/anmelden');
        self::assertResponseIsSuccessful();
        self::assertSame('de', $crawler->filter('html')->attr('lang'));
        self::assertSame('/de/anmelden', $crawler->filter('form[method="post"]')->attr('action'));
        self::assertSelectorExists('a[href="/de/passwort-vergessen"]');
        $client->request('GET', '/pt/aderir');
        self::assertResponseRedirects('/pt#rejoindre', 301);

        // The French addresses, the earlier ones, still follow the browser.
        $client->setServerParameter('HTTP_ACCEPT_LANGUAGE', 'en');
        $crawler = $client->request('GET', '/connexion');
        self::assertSame('en', $crawler->filter('html')->attr('lang'));
        self::assertSame('/en/login', $crawler->filter('form[method="post"]')->attr('action'));

        // The chosen language (cookie) wins: a page in another language redirects to its own, query included.
        $client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie(Languages::COOKIE, 'es'));
        $client->request('GET', '/connexion?back=1');
        self::assertResponseRedirects('/es/iniciar-sesion?back=1');
        $client->request('GET', '/en/login');
        self::assertResponseRedirects('/es/iniciar-sesion');
        $client->request('GET', '/es/iniciar-sesion');
        self::assertResponseIsSuccessful();

        // A restricted page is restricted in all its languages.
        $client->request('GET', '/es/personas');
        self::assertResponseRedirects('/es/iniciar-sesion');
    }

    public function testABrowserWithoutAnOfferedLanguageIsInFrench(): void
    {
        $client = static::createClient([], ['HTTP_ACCEPT_LANGUAGE' => 'ja']);
        $client->request('GET', '/connexion');
        self::assertSelectorTextContains('h1', 'Connexion');
    }

    /**
     * Each translation keeps the same parameters (%name%) and the same markup as its English key.
     */
    public function testCataloguesKeepVariablesAndMarkup(): void
    {
        // The keys are the English text; French has its own catalogue too.
        foreach (array_keys(Languages::NAMES) as $language) {
            $catalogue = Yaml::parseFile(__DIR__.'/../../translations/messages.'.$language.'.yaml');
            self::assertNotEmpty($catalogue);
            foreach ($catalogue as $french => $translation) {
                self::assertIsString($translation, $french);
                self::assertSame($this->variables((string) $french), $this->variables($translation), $language.' : '.$french);
                self::assertSame(substr_count((string) $french, '<'), substr_count($translation, '<'), $language.' : '.$french);
            }
        }

        $translator = static::getContainer()->get('translator');
        self::assertInstanceOf(TranslatorBagInterface::class, $translator);
        self::assertInstanceOf(MessageCatalogueInterface::class, $translator->getCatalogue('pt'));
        self::assertSame('Iniciar sessão', $translator->trans('Login', [], null, 'pt'));
        self::assertSame('Connexion', $translator->trans('Login', [], null, 'fr'));
        // Every catalogue has the same keys.
        $keys = array_keys(Yaml::parseFile(__DIR__.'/../../translations/messages.fr.yaml'));
        foreach (array_keys(Languages::NAMES) as $language) {
            self::assertSame($keys, array_keys(Yaml::parseFile(__DIR__.'/../../translations/messages.'.$language.'.yaml')), $language);
        }
    }

    /** @return list<string> */
    private function variables(string $text): array
    {
        preg_match_all('/%\w+%/', $text, $m);
        $variables = array_values(array_unique($m[0]));
        sort($variables);

        return $variables;
    }
}
