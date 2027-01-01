<?php

namespace App\Controller\Token;

use App\Controller\Admin\PersonController;
use App\Controller\PrivatePage;
use App\Security\PasswordReset;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/** The link of the e-mail: choosing a new password. */
final class NewPasswordController extends AbstractController
{
    use PrivatePage;

    public function __construct(private readonly PasswordReset $forgotten)
    {
    }

    #[Route(['fr' => '/fr/mot-de-passe/{token}', 'en' => '/en/password/{token}', 'de' => '/de/passwort/{token}', 'es' => '/es/contrasena/{token}', 'pt' => '/pt/senha/{token}'], name: 'new_password', requirements: ['token' => '[A-Za-z0-9_-]{20,}'], methods: ['GET', 'POST'])]
    public function new(string $token, Request $request): Response
    {
        $found = $this->forgotten->find($token);
        if (null === $found) {
            return self::protect($this->render('password/expired.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('password_new', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $password = (string) $request->request->get('password');
            $error = match (true) {
                mb_strlen($password) < PersonController::MIN_PASSWORD_LENGTH => t('The password must have at least %n% characters.', ['%n%' => PersonController::MIN_PASSWORD_LENGTH]),
                $password !== (string) $request->request->get('confirmation') => 'The two entries are different.',
                default => null,
            };
            if (null === $error) {
                $person = $this->forgotten->change($found, $password);
                $this->addFlash('success', 'Password changed. Log in with the new one.');

                return $this->redirectToRoute('login', ['username' => $person->getEmail()]);
            }
        }

        return self::protect($this->render('password/new.html.twig', [
            'first_name' => $found->getPerson()->getFirstName(),
            'email' => $found->getPerson()->getEmail(),
            'error' => $error,
            'minimum' => PersonController::MIN_PASSWORD_LENGTH,
        ], new Response(status: null === $error ? 200 : 422)));
    }
}
