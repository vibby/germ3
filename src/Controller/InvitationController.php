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
    public function __construct(private readonly Invitations $invitations, private readonly \App\Map\Locator $localisation)
    {
    }

    #[Route(['fr' => '/personnes/inviter', 'en' => '/en/people/invite', 'de' => '/de/personen/einladen', 'es' => '/es/personas/invitar', 'pt' => '/pt/pessoas/convidar'], name: 'invitation_send', methods: ['POST'])]
    public function send(Request $request, \App\Repository\PersonRepository $personnes, LoggerInterface $logger, \App\Repository\DepartmentRepository $departements): Response
    {
        if (!$this->isCsrfTokenValid('invitation', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $email = mb_strtolower(trim((string) $request->request->get('email')));
        $id = (int) $request->request->get('personne');
        $personne = $id > 0 ? $personnes->find($id) : null;
        $idDepartement = (int) $request->request->get('departement');
        $departement = $idDepartement > 0 ? $departements->find($idDepartement) : null;
        if ($idDepartement > 0 && null === $departement) {
            $this->addFlash('erreur', 'This department no longer exists. Choose another one.');

            return $this->back($request, $personne);
        }
        $utilisateur = $this->getUser();
        if (AdminUser::isSelf($utilisateur, $personne) || ($utilisateur instanceof AdminUser && $email === mb_strtolower($utilisateur->getUserIdentifier()))) {
            $this->addFlash('erreur', 'You cannot invite yourself: your account already exists.');

            return $this->back($request, $personne);
        }
        try {
            $this->invitations->invite($email, $personne, $utilisateur instanceof AdminUser ? mb_convert_case($utilisateur->getName(), \MB_CASE_TITLE) : 'Un responsable du planning', $departement);
            $this->addFlash('succes', t('Invitation sent to %email%: the link is valid for 24 hours.', ['%email%' => $email]));
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('erreur', Translatable::of($e));
        } catch (TransportExceptionInterface $e) {
            $logger->error('Invitation non envoyée : {erreur}', ['erreur' => $e->getMessage()]);
            $this->addFlash('erreur', 'The e-mail could not be sent. Try again later.');
        }

        return $this->back($request, $personne);
    }

    /** La page des responsables : ceux du groupe admin, l'invitation d'un nouveau, les invitations en attente. */
    #[Route(['fr' => '/personnes/responsables', 'en' => '/en/people/coordinators', 'de' => '/de/personen/koordinatoren', 'es' => '/es/personas/coordinadores', 'pt' => '/pt/pessoas/coordenadores'], name: 'admins', methods: ['GET'])]
    public function admins(\App\Repository\PersonRepository $personnes, \App\Repository\DepartmentRepository $departements): Response
    {
        $toutes = $personnes->findBy([], ['name' => 'ASC']);

        return $this->render('personnes/responsables.html.twig', [
            'responsables' => array_values(array_filter($toutes, fn ($p) => $p->isAdmin())),
            'sans_compte' => array_values(array_filter($toutes, fn ($p) => !$p->canLogIn())),
            'departements' => $departements->enOrdre(),
            'invitations' => $this->invitations->pending(),
        ]);
    }

    /**
     * Déclasse un responsable en simple membre : il quitte le groupe admin et
     * son département, son mot de passe est effacé (ses sessions ne valent plus
     * rien), ses invitations en attente sont annulées. Sa fiche reste.
     */
    #[Route(['fr' => '/personnes/{id}/declasser', 'en' => '/en/people/{id}/demote', 'de' => '/de/personen/{id}/herabstufen', 'es' => '/es/personas/{id}/degradar', 'pt' => '/pt/pessoas/{id}/rebaixar'], name: 'person_demote', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function demote(\App\Entity\Person $personne, Request $request, \Doctrine\ORM\EntityManagerInterface $em): Response
    {
        // Garde-fou d'abord : il ne fait que refuser.
        if (AdminUser::isSelf($this->getUser(), $personne)) {
            $this->addFlash('erreur', 'You cannot demote yourself: ask another super admin.');

            return $this->back($request, $personne);
        }
        if (!$this->isCsrfTokenValid('declasser_'.$personne->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        foreach ($this->invitations->pendingFor($personne) as $invitation) {
            $this->invitations->cancel($invitation);
        }
        if ($personne->isAdmin()) {
            $personne->setAdmin(false);
            $personne->setDepartment(null);
            $em->flush();
            $this->addFlash('succes', t('%nom% is no longer a coordinator: plain member, with no access to germ.', ['%nom%' => $personne->getFullName()]));
        }

        return $this->back($request, $personne);
    }

    /** Envoyée ou annulée depuis la fiche d'une personne, on y revient ; sinon, à la page Responsables. */
    private function back(Request $request, ?\App\Entity\Person $personne): Response
    {
        return $request->request->getBoolean('depuis_la_fiche') && null !== $personne
            ? $this->redirectToRoute('person_edit', ['id' => $personne->getId(), '_fragment' => 'acces'])
            : $this->redirectToRoute('admins', ['_fragment' => 'inviter']);
    }

    #[Route(['fr' => '/personnes/invitations/{id}/annuler', 'en' => '/en/people/invitations/{id}/cancel', 'de' => '/de/personen/einladungen/{id}/abbrechen', 'es' => '/es/personas/invitaciones/{id}/cancelar', 'pt' => '/pt/pessoas/convites/{id}/cancelar'], name: 'invitation_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function cancel(Invitation $invitation, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('invitation_annuler_'.$invitation->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->invitations->cancel($invitation);
        $this->addFlash('succes', t('The link sent to %email% no longer works.', ['%email%' => $invitation->getEmail()]));

        return $this->back($request, $invitation->getPerson());
    }

    #[Route(['fr' => '/invitation/{jeton}', 'en' => '/en/invitation/{jeton}', 'de' => '/de/einladung/{jeton}', 'es' => '/es/invitacion/{jeton}', 'pt' => '/pt/convite/{jeton}'], name: 'invitation', requirements: ['jeton' => '[A-Za-z0-9_-]{20,}'], methods: ['GET', 'POST'])]
    public function createAccount(string $jeton, Request $request, \Doctrine\ORM\EntityManagerInterface $em): Response
    {
        $invitation = $this->invitations->find($jeton);
        if (null === $invitation) {
            return self::protect($this->render('invitation/expiree.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }
        $prenom = trim((string) $request->request->get('prenom'));
        $famille = trim((string) $request->request->get('nom_de_famille'));
        $erreur = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('invitation_compte', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $motDePasse = (string) $request->request->get('mot_de_passe');
            $adresse = \App\Map\Locator::input($request);
            $erreur = $this->invitations->nameRefusal($invitation, $prenom, $famille);
            $probleme = null === $erreur ? $this->localisation->complete($adresse) : null;
            $erreur ??= $probleme['message'] ?? \App\Map\Locator::error($adresse) ?? match (true) {
                mb_strlen($motDePasse) < PersonController::MIN_PASSWORD_LENGTH => t('The password must have at least %n% characters.', ['%n%' => PersonController::MIN_PASSWORD_LENGTH]),
                $motDePasse !== (string) $request->request->get('confirmation') => 'The two password entries are different.',
                default => null,
            };
            if (null === $erreur) {
                $personne = $this->invitations->accept($invitation, $prenom, $famille, $motDePasse, $request->getLocale());
                // Une adresse laissée vide ne retire pas celle de la fiche.
                if ('' !== implode('', $adresse)) {
                    $this->localisation->locate($personne, $adresse);
                    $em->flush();
                }
                $this->addFlash('succes', 'Account created. Log in with your e-mail address and this password.');

                return $this->redirectToRoute('login', ['identifiant' => $personne->getEmail()]);
            }
        }

        return self::protect($this->render('invitation/compte.html.twig', [
            'invitation' => $invitation,
            'prenom' => $invitation->getPerson()?->getFirstName(),
            // Le prénom et le nom ne sont demandés que s'ils manquent.
            'identifiee' => true === $invitation->getPerson()?->isIdentified(),
            'saisie' => [
                'prenom' => '' !== $prenom ? $prenom : ($invitation->getPerson()?->getFirstName() ?? ''),
                'nom_de_famille' => $famille,
            ],
            'adresse' => $adresse ?? \App\Map\Locator::fromPerson($invitation->getPerson()),
            'probleme_adresse' => $probleme ?? null,
            'erreur' => $erreur,
            'minimum' => PersonController::MIN_PASSWORD_LENGTH,
        ], new Response(status: null === $erreur ? 200 : 422)));
    }

    /** Pages hors session : ni moteur de recherche, ni cache, ni adresse transmise. */
    private static function protect(Response $reponse): Response
    {
        $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $reponse->headers->set('Referrer-Policy', 'no-referrer');
        $reponse->setPrivate();
        $reponse->headers->addCacheControlDirective('no-store');

        return $reponse;
    }
}
