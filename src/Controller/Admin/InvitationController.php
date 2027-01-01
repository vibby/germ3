<?php

namespace App\Controller\Admin;

use App\Entity\Invitation;
use App\Language\Translatable;
use App\Security\AdminUser;
use App\Security\Invitations;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;

use function Symfony\Component\Translation\t;

/** An admin invites an e-mail address; the person creates their account through the link received (Token\InvitationController). */
final class InvitationController extends AbstractController
{
    public function __construct(private readonly Invitations $invitations)
    {
    }

    #[Route(['fr' => '/fr/personnes/inviter', 'en' => '/en/people/invite', 'de' => '/de/personen/einladen', 'es' => '/es/personas/invitar', 'pt' => '/pt/pessoas/convidar'], name: 'invitation_send', methods: ['POST'])]
    public function send(Request $request, \App\Repository\PersonRepository $people, LoggerInterface $logger, \App\Repository\DepartmentRepository $departments): Response
    {
        if (!$this->isCsrfTokenValid('invitation', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $email = mb_strtolower(trim((string) $request->request->get('email')));
        $id = (int) $request->request->get('person');
        $person = $id > 0 ? $people->find($id) : null;
        $departmentId = (int) $request->request->get('department');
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
            $logger->error('Invitation not sent: {error}', ['error' => $e->getMessage()]);
            $this->addFlash('error', 'The e-mail could not be sent. Try again later.');
        }

        return $this->back($request, $person);
    }

    /** The coordinators' page: those of the admin group, inviting a new one, the pending invitations. */
    #[Route(['fr' => '/fr/personnes/responsables', 'en' => '/en/people/coordinators', 'de' => '/de/personen/koordinatoren', 'es' => '/es/personas/coordinadores', 'pt' => '/pt/pessoas/coordenadores'], name: 'admins', methods: ['GET'])]
    public function admins(\App\Repository\PersonRepository $people, \App\Repository\DepartmentRepository $departments): Response
    {
        $everyOne = $people->findBy([], ['name' => 'ASC']);

        return $this->render('people/admins.html.twig', [
            'coordinators' => array_values(array_filter($everyOne, fn ($p) => $p->isAdmin())),
            'without_account' => array_values(array_filter($everyOne, fn ($p) => !$p->canLogIn())),
            'departments' => $departments->inOrder(),
            'invitations' => $this->invitations->pending(),
        ]);
    }

    /**
     * Demotes a coordinator to a mere member: they leave the admin group and
     * their department, their password is erased (their sessions are worth
     * nothing any more), their pending invitations are cancelled. Their record
     * stays.
     */
    #[Route(['fr' => '/fr/personnes/{id}/declasser', 'en' => '/en/people/{id}/demote', 'de' => '/de/personen/{id}/herabstufen', 'es' => '/es/personas/{id}/degradar', 'pt' => '/pt/pessoas/{id}/rebaixar'], name: 'person_demote', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function demote(\App\Entity\Person $person, Request $request, \Doctrine\ORM\EntityManagerInterface $em): Response
    {
        // Garde-fou d'abord : il ne fait que refuser.
        if (AdminUser::isSelf($this->getUser(), $person)) {
            $this->addFlash('error', 'You cannot demote yourself: ask another super admin.');

            return $this->back($request, $person);
        }
        if (!$this->isCsrfTokenValid('demote_'.$person->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        foreach ($this->invitations->pendingFor($person) as $invitation) {
            $this->invitations->cancel($invitation);
        }
        if ($person->isAdmin()) {
            $person->setAdmin(false);
            $person->setDepartment(null);
            $em->flush();
            $this->addFlash('success', t('%name% is no longer a coordinator: plain member, with no access to germ.', ['%name%' => $person->getFullName()]));
        }

        return $this->back($request, $person);
    }

    /** Sent or cancelled from a person's record, go back there; otherwise, to the Coordinators page. */
    private function back(Request $request, ?\App\Entity\Person $person): Response
    {
        return $request->request->getBoolean('from_record') && null !== $person
            ? $this->redirectToRoute('person_edit', ['id' => $person->getId(), '_fragment' => 'access'])
            : $this->redirectToRoute('admins', ['_fragment' => 'invite']);
    }

    #[Route(['fr' => '/fr/personnes/invitations/{id}/annuler', 'en' => '/en/people/invitations/{id}/cancel', 'de' => '/de/personen/einladungen/{id}/abbrechen', 'es' => '/es/personas/invitaciones/{id}/cancelar', 'pt' => '/pt/pessoas/convites/{id}/cancelar'], name: 'invitation_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function cancel(Invitation $invitation, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('invitation_cancel_'.$invitation->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->invitations->cancel($invitation);
        $this->addFlash('success', t('The link sent to %email% no longer works.', ['%email%' => $invitation->getEmail()]));

        return $this->back($request, $invitation->getPerson());
    }
}
