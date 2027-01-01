<?php

namespace App\Controller\Token;

use App\Controller\Admin\PersonController;
use App\Controller\PrivatePage;
use App\Security\Invitations;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/** The link of an invitation: the person creates their account. */
final class InvitationController extends AbstractController
{
    use PrivatePage;

    public function __construct(private readonly Invitations $invitations, private readonly \App\Map\Locator $locator)
    {
    }

    #[Route(['fr' => '/fr/invitation/{token}', 'en' => '/en/invitation/{token}', 'de' => '/de/einladung/{token}', 'es' => '/es/invitacion/{token}', 'pt' => '/pt/convite/{token}'], name: 'invitation', requirements: ['token' => '[A-Za-z0-9_-]{20,}'], methods: ['GET', 'POST'])]
    public function createAccount(string $token, Request $request, \Doctrine\ORM\EntityManagerInterface $em): Response
    {
        $invitation = $this->invitations->find($token);
        if (null === $invitation) {
            return self::protect($this->render('invitation/expired.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }
        $firstName = trim((string) $request->request->get('first_name'));
        $family = trim((string) $request->request->get('last_name'));
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('invitation_account', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $password = (string) $request->request->get('password');
            $address = \App\Map\Locator::input($request);
            $error = $this->invitations->nameRefusal($invitation, $firstName, $family);
            $problem = null === $error ? $this->locator->complete($address) : null;
            $error ??= $problem['message'] ?? \App\Map\Locator::error($address) ?? match (true) {
                mb_strlen($password) < PersonController::MIN_PASSWORD_LENGTH => t('The password must have at least %n% characters.', ['%n%' => PersonController::MIN_PASSWORD_LENGTH]),
                $password !== (string) $request->request->get('confirmation') => 'The two password entries are different.',
                default => null,
            };
            if (null === $error) {
                $person = $this->invitations->accept($invitation, $firstName, $family, $password, $request->getLocale());
                // An address left empty does not remove the record's.
                if ('' !== implode('', $address)) {
                    $this->locator->locate($person, $address);
                    $em->flush();
                }
                $this->addFlash('success', 'Account created. Log in with your e-mail address and this password.');

                return $this->redirectToRoute('login', ['username' => $person->getEmail()]);
            }
        }

        return self::protect($this->render('invitation/account.html.twig', [
            'invitation' => $invitation,
            'first_name' => $invitation->getPerson()?->getFirstName(),
            // The first name and surname are only asked for if they are missing.
            'identified' => true === $invitation->getPerson()?->isIdentified(),
            'input' => [
                'first_name' => '' !== $firstName ? $firstName : ($invitation->getPerson()?->getFirstName() ?? ''),
                'last_name' => $family,
            ],
            'address' => $address ?? \App\Map\Locator::fromPerson($invitation->getPerson()),
            'address_problem' => $problem ?? null,
            'error' => $error,
            'minimum' => PersonController::MIN_PASSWORD_LENGTH,
        ], new Response(status: null === $error ? 200 : 422)));
    }
}
