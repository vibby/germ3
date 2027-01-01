<?php

namespace App\Controller;

use App\Entity\Invitation;
use App\Language\Translatable;
use App\Repository\PersonRepository;
use App\Security\Invitations;
use App\Security\AdminUser;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/** Un admin invite une adresse e-mail ; la personne crée son compte par le lien reçu. */
final class InvitationController extends AbstractController
{
    public function __construct(private readonly Invitations $invitations, private readonly \App\Map\Locator $locator)
    {
    }

    #[Route(['fr' => '/personnes/inviter', 'en' => '/en/people/invite', 'de' => '/de/personen/einladen', 'es' => '/es/personas/invitar', 'pt' => '/pt/pessoas/convidar'], name: 'invitation_send', methods: ['POST'])]
    public function send(Request $request, \App\Repository\PersonRepository $people, LoggerInterface $logger, \App\Repository\DepartmentRepository $departments): Response
    {
        if (!$this->isCsrfTokenValid('invitation', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $email = mb_strtolower(trim((string) $request->request->get('email')));
        $id = (int) $request->request->get('personne');
        $person = $id > 0 ? $people->find($id) : null;
        $departmentId = (int) $request->request->get('departement');
        $department = $departmentId > 0 ? $departments->find($departmentId) : null;
        if ($departmentId > 0 && null === $department) {
            $this->addFlash('error', 'This department no longer exists. Choose another one.');

            return $this->back($request, $person);
        }
        $user = $this->getUser();
        if (AdminUser::isSelf($user, $person) || ($user instanceof AdminUser && $email === mb_strtolower($user->getUserIdentifier()))) {
            $this->addFlash('error', 'You cannot invite yourself: your account already exists.');

            return $this->back($request, $person);
        }
        try {
            $this->invitations->invite($email, $person, $user instanceof AdminUser ? mb_convert_case($user->getName(), \MB_CASE_TITLE) : 'Un responsable du planning', $department);
            $this->addFlash('success', t('Invitation sent to %email%: the link is valid for 24 hours.', ['%email%' => $email]));
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('error', Translatable::of($e));
        } catch (TransportExceptionInterface $e) {
            $logger->error('Invitation non envoyée : {erreur}', ['erreur' => $e->getMessage()]);
            $this->addFlash('error', 'The e-mail could not be sent. Try again later.');
        }

        return $this->back($request, $person);
    }

    /** La page des responsables : ceux du groupe admin, l'invitation d'un nouveau, les invitations en attente. */
    #[Route(['fr' => '/personnes/responsables', 'en' => '/en/people/coordinators', 'de' => '/de/personen/koordinatoren', 'es' => '/es/personas/coordinadores', 'pt' => '/pt/pessoas/coordenadores'], name: 'admins', methods: ['GET'])]
    public function admins(\App\Repository\PersonRepository $people, \App\Repository\DepartmentRepository $departments): Response
    {
        $everyOne = $people->findBy([], ['name' => 'ASC']);

        return $this->render('people/admins.html.twig', [
            'responsables' => array_values(array_filter($everyOne, fn ($p) => $p->isAdmin())),
            'sans_compte' => array_values(array_filter($everyOne, fn ($p) => !$p->canLogIn())),
            'departements' => $departments->inOrder(),
            'invitations' => $this->invitations->pending(),
        ]);
    }

    /**
     * Déclasse un responsable en simple membre : il quitte le groupe admin et
     * son département, son mot de passe est effacé (ses sessions ne valent plus
     * rien), ses invitations en attente sont annulées. Sa fiche reste.
     */
    #[Route(['fr' => '/personnes/{id}/declasser', 'en' => '/en/people/{id}/demote', 'de' => '/de/personen/{id}/herabstufen', 'es' => '/es/personas/{id}/degradar', 'pt' => '/pt/pessoas/{id}/rebaixar'], name: 'person_demote', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function demote(\App\Entity\Person $person, Request $request, \Doctrine\ORM\EntityManagerInterface $em): Response
    {
        // Garde-fou d'abord : il ne fait que refuser.
        if (AdminUser::isSelf($this->getUser(), $person)) {
            $this->addFlash('error', 'You cannot demote yourself: ask another super admin.');

            return $this->back($request, $person);
        }
        if (!$this->isCsrfTokenValid('declasser_'.$person->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        foreach ($this->invitations->pendingFor($person) as $invitation) {
            $this->invitations->cancel($invitation);
        }
        if ($person->isAdmin()) {
            $person->setAdmin(false);
            $person->setDepartment(null);
            $em->flush();
            $this->addFlash('success', t('%nom% is no longer a coordinator: plain member, with no access to germ.', ['%nom%' => $person->getFullName()]));
        }

        return $this->back($request, $person);
    }

    /** Envoyée ou annulée depuis la fiche d'une personne, on y revient ; sinon, à la page Responsables. */
    private function back(Request $request, ?\App\Entity\Person $person): Response
    {
        return $request->request->getBoolean('depuis_la_fiche') && null !== $person
            ? $this->redirectToRoute('person_edit', ['id' => $person->getId(), '_fragment' => 'acces'])
            : $this->redirectToRoute('admins', ['_fragment' => 'inviter']);
    }

    #[Route(['fr' => '/personnes/invitations/{id}/annuler', 'en' => '/en/people/invitations/{id}/cancel', 'de' => '/de/personen/einladungen/{id}/abbrechen', 'es' => '/es/personas/invitaciones/{id}/cancelar', 'pt' => '/pt/pessoas/convites/{id}/cancelar'], name: 'invitation_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function cancel(Invitation $invitation, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('invitation_annuler_'.$invitation->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->invitations->cancel($invitation);
        $this->addFlash('success', t('The link sent to %email% no longer works.', ['%email%' => $invitation->getEmail()]));

        return $this->back($request, $invitation->getPerson());
    }

    #[Route(['fr' => '/invitation/{token}', 'en' => '/en/invitation/{token}', 'de' => '/de/einladung/{token}', 'es' => '/es/invitacion/{token}', 'pt' => '/pt/convite/{token}'], name: 'invitation', requirements: ['token' => '[A-Za-z0-9_-]{20,}'], methods: ['GET', 'POST'])]
    public function createAccount(string $token, Request $request, \Doctrine\ORM\EntityManagerInterface $em): Response
    {
        $invitation = $this->invitations->find($token);
        if (null === $invitation) {
            return self::protect($this->render('invitation/expired.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }
        $firstName = trim((string) $request->request->get('prenom'));
        $family = trim((string) $request->request->get('nom_de_famille'));
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('invitation_compte', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $password = (string) $request->request->get('mot_de_passe');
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
                // Une adresse laissée vide ne retire pas celle de la fiche.
                if ('' !== implode('', $address)) {
                    $this->locator->locate($person, $address);
                    $em->flush();
                }
                $this->addFlash('success', 'Account created. Log in with your e-mail address and this password.');

                return $this->redirectToRoute('login', ['identifiant' => $person->getEmail()]);
            }
        }

        return self::protect($this->render('invitation/account.html.twig', [
            'invitation' => $invitation,
            'prenom' => $invitation->getPerson()?->getFirstName(),
            // Le prénom et le nom ne sont demandés que s'ils manquent.
            'identifiee' => true === $invitation->getPerson()?->isIdentified(),
            'saisie' => [
                'prenom' => '' !== $firstName ? $firstName : ($invitation->getPerson()?->getFirstName() ?? ''),
                'nom_de_famille' => $family,
            ],
            'adresse' => $address ?? \App\Map\Locator::fromPerson($invitation->getPerson()),
            'probleme_adresse' => $problem ?? null,
            'erreur' => $error,
            'minimum' => PersonController::MIN_PASSWORD_LENGTH,
        ], new Response(status: null === $error ? 200 : 422)));
    }

    /** Pages hors session : ni moteur de recherche, ni cache, ni adresse transmise. */
    private static function protect(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
