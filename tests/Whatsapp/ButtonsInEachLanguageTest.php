<?php

namespace App\Tests\Whatsapp;

use App\Messaging\Templates\Templates;
use App\Whatsapp\Replacements;
use App\Whatsapp\Replies;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A person presses the buttons of the version they received, in their language: germ must understand
 * each of them, as WhatsApp sends back only the button's text.
 */
final class ButtonsInEachLanguageTest extends KernelTestCase
{
    public function testEveryButtonIsUnderstoodInEveryLanguage(): void
    {
        $templates = static::getContainer()->get(Templates::class);
        foreach (Templates::languages() as $language) {
            [$yes, $no] = $templates->template('rappel', $language)->buttons;
            self::assertTrue(Replies::isShortReply($yes), $language.' : '.$yes);
            self::assertTrue(Replies::isShortReply($no), $language.' : '.$no);
            [$allGood] = $templates->template('services', $language)->buttons;
            self::assertTrue(Replies::isShortReply($allGood), $language.' : '.$allGood);
            [$replaces, $notThisTime] = $templates->template('remplacement', $language)->buttons;
            self::assertTrue(Replacements::accepts($replaces), $language.' : '.$replaces);
            self::assertFalse(Replacements::accepts($notThisTime), $language.' : '.$notThisTime);
        }
    }

    public function testEachLanguageHasItsOwnTexts(): void
    {
        $templates = static::getContainer()->get(Templates::class);
        $texts = [];
        foreach (Templates::languages() as $language) {
            $template = $templates->template('disponibilites', $language);
            self::assertSame($language, $template->language);
            $texts[$language] = $template->default;
            // The same {{…}} as the French text: the values go in the same places.
            self::assertNull(Templates::textError($template, $template->default), $language);
        }
        self::assertCount(5, array_unique($texts));
        self::assertSame('Meine Verfügbarkeit', $templates->template('disponibilites', 'de')->linkButton);
    }
}
