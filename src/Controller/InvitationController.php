<?php

namespace App\Controller;

use App\Entity\Invitation;
use App\Langue\Traduisible;
use App\Repository\PersonneRepository;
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
    public function envoyer(Request $request, PersonneRepository $personnes, LoggerInterface $logger, \App\Repository\DepartementRepository $departements): Response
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
            $this->addFlash('erreur', 'Ce département n’existe plus. Choisissez-en un autre.');

            return $this->retour($request, $personne);
        }
        $utilisateur = $this->getUser();
        if (Responsable::estSoiMeme($utilisateur, $personne) || ($utilisateur instanceof Responsable && $email === mb_strtolower($utilisateur->getUserIdentifier()))) {
            $this->addFlash('erreur', 'Vous ne pouvez pas vous inviter vous-même : votre compte existe déjà.');

            return $this->retour($request, $personne);
        }
        try {
            $this->invitations->inviter($email, $personne, $utilisateur instanceof Responsable ? mb_convert_case($utilisateur->getNom(), \MB_CASE_TITLE) : 'Un responsable du planning', $departement);
            $this->addFlash('succes', t('Invitation envoyée à %email% : le lien est valable 24 heures.', ['%email%' => $email]));
        } catch (\InvalidArgumentException $e) {
            $this->addFlash('erreur', Traduisible::de($e));
        } catch (TransportExceptionInterface $e) {
            $logger->error('Invitation non envoyée : {erreur}', ['erreur' => $e->getMessage()]);
            $this->addFlash('erreur', 'L’e-mail n’a pas pu partir. Réessayez plus tard.');
        }

        return $this->retour($request, $personne);
    }

    /** La page des responsables : ceux du groupe admin, l'invitation d'un nouveau, les invitations en attente. */
    #[Route('/personnes/responsables', name: 'responsables', methods: ['GET'])]
    public function responsables(PersonneRepository $personnes, \App\Repository\DepartementRepository $departements): Response
    {
        $toutes = $personnes->findBy([], ['nom' => 'ASC']);

        return $this->render('personnes/responsables.html.twig', [
            'responsables' => array_values(array_filter($toutes, fn ($p) => $p->estAdmin())),
            'sans_compte' => array_values(array_filter($toutes, fn ($p) => !$p->peutSeConnecter())),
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
    public function declasser(\App\Entity\Personne $personne, Request $request, \Doctrine\ORM\EntityManagerInterface $em): Response
    {
        // Garde-fou d'abord : il ne fait que refuser.
        if (Responsable::estSoiMeme($this->getUser(), $personne)) {
            $this->addFlash('erreur', 'Vous ne pouvez pas vous déclasser vous-même : demandez-le à un autre super admin.');

            return $this->retour($request, $personne);
        }
        if (!$this->isCsrfTokenValid('declasser_'.$personne->getId(), (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        foreach ($this->invitations->enAttentePour($personne) as $invitation) {
            $this->invitations->annuler($invitation);
        }
        if ($personne->estAdmin()) {
            $personne->setAdmin(false);
            $personne->setDepartement(null);
            $em->flush();
            $this->addFlash('succes', t('%nom% n’est plus responsable : simple membre, sans accès à germ.', ['%nom%' => $personne->getNomComplet()]));
        }

        return $this->retour($request, $personne);
    }

    /** Envoyée ou annulée depuis la fiche d'une personne, on y revient ; sinon, à la page Responsables. */
    private function retour(Request $request, ?\App\Entity\Personne $personne): Response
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
        $this->addFlash('succes', t('Le lien envoyé à %email% ne sert plus.', ['%email%' => $invitation->getEmail()]));

        return $this->retour($request, $invitation->getPersonne());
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
                mb_strlen($motDePasse) < PersonneController::MOT_DE_PASSE_MIN => t('Le mot de passe doit avoir au moins %n% caractères.', ['%n%' => PersonneController::MOT_DE_PASSE_MIN]),
                $motDePasse !== (string) $request->request->get('confirmation') => 'Les deux saisies du mot de passe sont différentes.',
                default => null,
            };
            if (null === $erreur) {
                $personne = $this->invitations->accepter($invitation, $prenom, $famille, $motDePasse, $request->getLocale());
                // Une adresse laissée vide ne retire pas celle de la fiche.
                if ('' !== implode('', $adresse)) {
                    $this->localisation->situer($personne, $adresse);
                    $em->flush();
                }
                $this->addFlash('succes', 'Compte créé. Connectez-vous avec votre adresse e-mail et ce mot de passe.');

                return $this->redirectToRoute('connexion', ['identifiant' => $personne->getEmail()]);
            }
        }

        return self::proteger($this->render('invitation/compte.html.twig', [
            'invitation' => $invitation,
            'prenom' => $invitation->getPersonne()?->getPrenom(),
            // Le prénom et le nom ne sont demandés que s'ils manquent.
            'identifiee' => true === $invitation->getPersonne()?->estIdentifiee(),
            'saisie' => [
                'prenom' => '' !== $prenom ? $prenom : ($invitation->getPersonne()?->getPrenom() ?? ''),
                'nom_de_famille' => $famille,
            ],
            'adresse' => $adresse ?? \App\Carte\Localisation::deLaFiche($invitation->getPersonne()),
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
