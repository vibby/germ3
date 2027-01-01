<?php

namespace App\Controller;

use App\Privacy\ContactDetails;
use App\Language\FrenchContent;
use App\Messaging\SignupRequests;
use App\Messaging\Templates\Templates;
use App\Planning\Cycle\LinkSending;
use App\Planning\Cycle\SabbathMessages;
use App\Whatsapp\Replacements;
use App\Whatsapp\Replies;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use App\Presentation\DemoScreenshots;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Public home page: what the application is, for the people on the schedule, Google and Meta. */
final class HomeController extends AbstractController
{
    /**
     * Public page, with the sign-up form: a person asks to receive the
     * schedule's messages. The answer is the same whether the address is known
     * or not.
     */
    #[Route(['fr' => '/', 'en' => '/en', 'de' => '/de', 'es' => '/es', 'pt' => '/pt'], name: 'home', methods: ['GET', 'POST'])]
    public function page(Request $request, ContactDetails $coordinates, Templates $templates, SignupRequests $requests, RateLimiterFactory $rejoindreLimiter, TranslatorInterface $translator): Response
    {
        $input = ['first_name' => '', 'last_name' => '', 'email' => ''];
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('join', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $input = [
                'first_name' => trim((string) $request->request->get('first_name')),
                'last_name' => trim((string) $request->request->get('last_name')),
                'email' => mb_strtolower(trim((string) $request->request->get('email'))),
            ];
            $error = $requests->refusal($input['first_name'], $input['last_name'], $input['email']);
            // Invisible field: only robots fill it. They believe they succeeded.
            $robot = '' !== (string) $request->request->get('website');
            if (null === $error && !$robot) {
                if (!$rejoindreLimiter->create((string) $request->getClientIp())->consume()->isAccepted()) {
                    $error = 'Too many requests from this connection. Try again in an hour.';
                } else {
                    $requests->request($input['first_name'], $input['last_name'], $input['email'], $request->getLocale());
                }
            }
            if (null === $error) {
                return $this->redirectToRoute('home', ['signup' => 'envoyee', '_fragment' => 'rejoindre'], Response::HTTP_SEE_OTHER);
            }
        }

        return $this->render('home/page.html.twig', [
            'contact' => $coordinates,
            'steps' => self::journey($templates, $translator),
            'input' => $input,
            'error' => $error,
            'sent' => 'envoyee' === $request->query->get('signup'),
        ], new Response('', null === $error ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    /** The old sign-up page, whose link may have been shared. */
    #[Route(['fr' => '/rejoindre', 'en' => '/en/join', 'de' => '/de/beitreten', 'es' => '/es/unirse', 'pt' => '/pt/aderir'], name: 'join', methods: ['GET'])]
    public function join(): Response
    {
        return $this->redirectToRoute('home', ['_fragment' => 'rejoindre'], Response::HTTP_MOVED_PERMANENTLY);
    }

    /**
     * The demo walkthrough, seen from the phone of a person on the schedule.
     * The texts are those the application really sends, modified or not. The
     * images are screenshots of the pages, with invented data
     * (public/images/demo); x and y: the centre of the tapped element, in CSS
     * pixels of a 360 px screen.
     *
     * @return list<array{title: string, when: string, text: string, actions: list<array<string, mixed>>}>
     */
    public static function journey(Templates $templates, TranslatorInterface $translator): array
    {
        $t = static fn (string $text, array $values = []): string => $translator->trans($text, $values);
        // The buttons of the messages are French content: translated through their key.
        $french = static fn (string $text): string => FrenchContent::translate($translator, $text);
        // The assistant's messages: the original text in the page's language; a text modified by the
        // coordinators stays as it is (it exists in only one language).
        $message = static fn (string $code, array $values): string => $templates->isModified($code)
            ? $templates->fill($code, $values)
            : $templates->template($code)->fill(FrenchContent::translate($translator, $templates->template($code)->default), $values);
        $site = 'germ.beauvivre.fr';
        $captures = DemoScreenshots::for($translator->getLocale());
        // The centre of the n-th tapped element on a page.
        $pressed = static fn (string $page, int $n): array => ['type' => 'tapPage', 'x' => $captures[$page]['taps'][$n][0], 'y' => $captures[$page]['taps'][$n][1]];

        return [
            [
                'title' => $t('You choose how to be notified'),
                'when' => $t('Once'),
                'text' => $t('A coordinator invites you by e-mail, or you ask for it yourself on this page. The link you receive opens your settings: WhatsApp, e-mail or Telegram.'),
                'actions' => [
                    ['type' => 'page', 'image' => 'settings', 'height' => $captures['settings']['height'], 'address' => $site.'/inscription/…'],
                    $pressed('settings', 0),
                    ['type' => 'image', 'image' => 'settings-1'],
                    $pressed('settings', 1),
                    ['type' => 'image', 'image' => 'settings-2'],
                    $pressed('settings', 2),
                    ['type' => 'image', 'image' => 'settings-filled'],
                    $pressed('settings', 3),
                    ['type' => 'load', 'image' => 'settings-ok', 'height' => $captures['settings-ok']['height']],
                ],
            ],
            [
                'title' => $t('You give your availability'),
                'when' => $t('One month before each quarter'),
                'text' => $t('The assistant sends you a link to your Saturdays of the quarter. You say which ones you can’t make; without a reply, you are counted as available.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'day', 'text' => $t('Wednesday 2 December')],
                    ['type' => 'received', 'text' => $message('disponibilites', ['Camille', $t('january – march 2027')]), 'buttons' => [['text' => $french(LinkSending::BUTTON), 'link' => true]]],
                    ['type' => 'tap', 'button' => $french(LinkSending::BUTTON)],
                    ['type' => 'page', 'image' => 'availability', 'height' => $captures['availability']['height'], 'address' => $site.'/disponibilites/…'],
                    $pressed('availability', 0),
                    ['type' => 'image', 'image' => 'availability-1'],
                    $pressed('availability', 1),
                    ['type' => 'image', 'image' => 'availability-2'],
                    $pressed('availability', 2),
                    ['type' => 'image', 'image' => 'availability-filled'],
                    $pressed('availability', 3),
                    ['type' => 'load', 'image' => 'availability-ok', 'height' => $captures['availability-ok']['height']],
                ],
            ],
            [
                'title' => $t('You receive your services for the quarter'),
                'when' => $t('Two weeks before the quarter'),
                'text' => $t('Once the schedule is done, the assistant sends you your dates. One button is enough to say that all is well.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'day', 'text' => $t('Thursday 17 December')],
                    ['type' => 'received', 'text' => $message('services', ['Camille', $t('january – march 2027'), $t('Sat 16 Jan (sound), Sat 6 Feb (slides), Sat 13 Mar (sound)')]), 'buttons' => [['text' => $french(SabbathMessages::BUTTON_YES)]]],
                    ['type' => 'tap', 'button' => $french(SabbathMessages::BUTTON_YES)],
                ],
            ],
            [
                'title' => $t('A reminder before each service'),
                'when' => $t('Two weeks, then three days before'),
                'text' => $t('You confirm with a button. “I’m no longer available” frees the place: your coordinator is told and the place is offered to available people.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'day', 'text' => $t('Saturday 2 January')],
                    ['type' => 'received', 'text' => $message('rappel', ['Camille', $t('Sat 16 Jan'), $t('sound')]), 'buttons' => [['text' => $french(Replies::BUTTON_YES)], ['text' => $french(Replies::BUTTON_NO)]]],
                    ['type' => 'tap', 'button' => $french(Replies::BUTTON_YES)],
                ],
            ],
            [
                'title' => $t('You are asked to replace someone'),
                'when' => $t('When a person can’t make it'),
                'text' => $t('If you are available that day and have the position’s role, you can take the place. The first to accept gets it, and the schedule is updated.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'day', 'text' => $t('Wednesday 20 January')],
                    ['type' => 'received', 'text' => $message('remplacement', ['Camille', 'Noah', $t('sound'), $t('Sat 23 Jan')]), 'buttons' => [['text' => $french(Replacements::BUTTON_YES)], ['text' => $french(Replacements::BUTTON_NO)]]],
                    ['type' => 'tap', 'button' => $french(Replacements::BUTTON_YES)],
                    ['type' => 'received', 'text' => $t('Thank you Camille! Noted: on Sat 23 Jan, you’re on sound.')],
                ],
            ],
            [
                'title' => $t('You write to the assistant'),
                'when' => $t('Whenever you like'),
                'text' => $t('It can’t answer, but your message is kept for the coordinators. It sends you two links: your upcoming services, where you can say you’re unavailable, and your settings.'),
                'actions' => [
                    ['type' => 'chat'],
                    ['type' => 'day', 'text' => $t('Monday 1 February')],
                    ['type' => 'sent', 'text' => $t('I’ll be away on 6 February, sorry!')],
                    ['type' => 'received', 'text' => $message('reponse_libre', []), 'links' => [$t('Your upcoming services:').' https://'.$site.'/mes-services/…', $t('Change your settings:').' https://'.$site.'/mon-compte/…']],
                    ['type' => 'tapLink', 'link' => 0],
                    ['type' => 'page', 'image' => 'services', 'height' => $captures['services']['height'], 'address' => $site.'/mes-services/…'],
                    $pressed('services', 0),
                    ['type' => 'load', 'image' => 'services-ok', 'height' => $captures['services-ok']['height']],
                ],
            ],
        ];
    }
}
