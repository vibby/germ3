<?php

namespace App\Controller;

use App\Entity\Invitation;
use App\Langue\Traduisible;
use App\Repository\PersonRepository;
use App\Security\Invitations;
use App\Security\Responsable;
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
    public function __construct(private readonly Invitations $invitations, private readonly \App\Carte\Localisation $localisation)
    {
    }

    #[Route('/personnes/inviter', name: 'invitation_envoyer', methods: ['POST'])]
    public function envoyer(Request $request, \App\Repository\PersonRepository $personnes, LoggerInterface $logger, \App\Repository\DepartmentRepository $departements): Response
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

            return $this->retour($request, $personne);
        }
        $utilisateur = $this->getUser();
        if (Responsable::estSoiMeme($utilisateur, $personne) || ($utilisateur instanceof Responsable && $email === mb_strtolower($utilisateur->getUserIdentifier()))) {
            $this->addFlash('erreur', 'You cannot invite yourself: your account already exists.');

            return $this->retour($request, $personne);
        }
        try {
            $this->invitations->inviter($email, $personne, $utilisateur instanceof Responsable ? mb_convert_case($utilisateur->getNom(), \MB_CASE_TITLE) : 'Un responsable du planning', $departement);
            $this->addFlash('succes', t('Invitation sent to %email%: the link is valid for 24 hours.', ['%email%' => $email]));
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('erreur', Traduisible::de($e));
        } catch (TransportExceptionInterface $e) {
            $logger->error('Invitation non envoyée : {erreur}', ['erreur' => $e->getMessage()]);
            $this->addFlash('erreur', 'The e-mail could not be sent. Try again later.');
        }

        return $this->retour($request, $personne);
    }

    /** La page des responsables : ceux du groupe admin, l'invitation d'un nouveau, les invitations en attente. */
    #[Route('/personnes/responsables', name: 'responsables', methods: ['GET'])]
    public function responsables(\App\Repository\PersonRepository $personnes, \App\Repository\DepartmentRepository $departements): Response
    {
        $toutes = $personnes->findBy([], ['name' => 'ASC']);

        return $this->render('personnes/responsables.html.twig', [
            'responsables' => array_values(array_filter($toutes, fn ($p) => $p->isAdmin())),
            'sans_compte' => array_values(array_filter($toutes, fn ($p) => !$p->canLogIn())),
            'departements' => $departements->enOrdre(),
            'invitations' => $this->invitations->enAttente(),
        ]);
    }

    /**
     * Déclasse un responsable en simple membre : il quitte le groupe admin et
     * son département, son mot de passe est effacé (ses sessions ne valent plus
     * rien), ses invitations en attente sont annulées. Sa fiche reste.
     */
    #[Route('/personnes/{id}/declasser', name: 'personne_declasser', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function declasser(\App\Entity\Person $personne, Request $request, \Doctrine\ORM\EntityManagerInterface $em): Response
    {
        // Garde-fou d'abord : il ne fait que refuser.
        if (Responsable::estSoiMeme($this->getUser(), $personne)) {
            $this->addFlash('erreur', 'You cannot demote yourself: ask another super admin.');

            return $this->retour($request, $personne);
        }
        if (!$this->isCsrfTokenValid('declasser_'.$personne->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        foreach ($this->invitations->enAttentePour($personne) as $invitation) {
            $this->invitations->annuler($invitation);
        }
        if ($personne->isAdmin()) {
            $personne->setAdmin(false);
            $personne->setDepartment(null);
            $em->flush();
            $this->addFlash('succes', t('%nom% is no longer a coordinator: plain member, with no access to germ.', ['%nom%' => $personne->getFullName()]));
        }

        return $this->retour($request, $personne);
    }

    /** Envoyée ou annulée depuis la fiche d'une personne, on y revient ; sinon, à la page Responsables. */
    private function retour(Request $request, ?\App\Entity\Person $personne): Response
    {
        return $request->request->getBoolean('depuis_la_fiche') && null !== $personne
            ? $this->redirectToRoute('personne_modifier', ['id' => $personne->getId(), '_fragment' => 'acces'])
            : $this->redirectToRoute('responsables', ['_fragment' => 'inviter']);
    }

    #[Route('/personnes/invitations/{id}/annuler', name: 'invitation_annuler', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function annuler(Invitation $invitation, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('invitation_annuler_'.$invitation->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $this->invitations->annuler($invitation);
        $this->addFlash('succes', t('The link sent to %email% no longer works.', ['%email%' => $invitation->getEmail()]));

        return $this->retour($request, $invitation->getPerson());
    }

    #[Route('/invitation/{jeton}', name: 'invitation', requirements: ['jeton' => '[A-Za-z0-9_-]{20,}'], methods: ['GET', 'POST'])]
    public function creerLeCompte(string $jeton, Request $request, \Doctrine\ORM\EntityManagerInterface $em): Response
    {
        $invitation = $this->invitations->trouver($jeton);
        if (null === $invitation) {
            return self::proteger($this->render('invitation/expiree.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }
        $prenom = trim((string) $request->request->get('prenom'));
        $famille = trim((string) $request->request->get('nom_de_famille'));
        $erreur = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('invitation_compte', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $motDePasse = (string) $request->request->get('mot_de_passe');
            $adresse = \App\Carte\Localisation::saisie($request);
            $erreur = $this->invitations->refusDuNom($invitation, $prenom, $famille);
            $probleme = null === $erreur ? $this->localisation->completer($adresse) : null;
            $erreur ??= $probleme['message'] ?? \App\Carte\Localisation::erreur($adresse) ?? match (true) {
                mb_strlen($motDePasse) < PersonneController::MOT_DE_PASSE_MIN => t('The password must have at least %n% characters.', ['%n%' => PersonneController::MOT_DE_PASSE_MIN]),
                $motDePasse !== (string) $request->request->get('confirmation') => 'The two password entries are different.',
                default => null,
            };
            if (null === $erreur) {
                $personne = $this->invitations->accepter($invitation, $prenom, $famille, $motDePasse, $request->getLocale());
                // Une adresse laissée vide ne retire pas celle de la fiche.
                if ('' !== implode('', $adresse)) {
                    $this->localisation->situer($personne, $adresse);
                    $em->flush();
                }
                $this->addFlash('succes', 'Account created. Log in with your e-mail address and this password.');

                return $this->redirectToRoute('connexion', ['identifiant' => $personne->getEmail()]);
            }
        }

        return self::proteger($this->render('invitation/compte.html.twig', [
            'invitation' => $invitation,
            'prenom' => $invitation->getPerson()?->getFirstName(),
            // Le prénom et le nom ne sont demandés que s'ils manquent.
            'identifiee' => true === $invitation->getPerson()?->isIdentified(),
            'saisie' => [
                'prenom' => '' !== $prenom ? $prenom : ($invitation->getPerson()?->getFirstName() ?? ''),
                'nom_de_famille' => $famille,
            ],
            'adresse' => $adresse ?? \App\Carte\Localisation::deLaFiche($invitation->getPerson()),
            'probleme_adresse' => $probleme ?? null,
            'erreur' => $erreur,
            'minimum' => PersonneController::MOT_DE_PASSE_MIN,
        ], new Response(status: null === $erreur ? 200 : 422)));
    }

    /** Pages hors session : ni moteur de recherche, ni cache, ni adresse transmise. */
    private static function proteger(Response $reponse): Response
    {
        $reponse->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $reponse->headers->set('Referrer-Policy', 'no-referrer');
        $reponse->setPrivate();
        $reponse->headers->addCacheControlDirective('no-store');

        return $reponse;
    }
}
