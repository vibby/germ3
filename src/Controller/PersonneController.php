<?php

namespace App\Controller;

use App\Entity\Personne;
use App\Entity\Role;
use App\Langue\Traduisible;
use App\Planning\Grille\Texte;
use App\Planning\Synchronisation\NomsInconnus;
use App\Planning\Synchronisation\PostesManquants;
use App\Planning\Telephone;
use App\Repository\AffectationRepository;
use App\Repository\LieuRepository;
use App\Repository\PersonneRepository;
use App\Repository\PosteRepository;
use App\Repository\RoleRepository;
use App\Repository\TrimestreRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;

use function Symfony\Component\Translation\t;

#[Route('/personnes')]
final class PersonneController extends AbstractController
{
    /** Personnes par page de la liste. */
    public const PAR_PAGE = 25;

    public function __construct(
        private readonly PersonneRepository $personnes,
        private readonly PosteRepository $postes,
        private readonly LieuRepository $lieux,
        private readonly RoleRepository $roles,
        private readonly AffectationRepository $affectations,
        private readonly EntityManagerInterface $em,
        private readonly \App\Telegram\ReglagesTelegram $telegram,
        private readonly \App\Messagerie\Inscriptions $inscriptions,
        private readonly \App\Messagerie\Historique $historique,
        private readonly \App\Messagerie\DemandesInscription $demandesInscription,
        private readonly \App\Agenda\Agenda $agenda,
        private readonly \App\Repository\DepartementRepository $departements,
        private readonly \App\Security\Invitations $invitationsEnAttente,
        private readonly \App\Carte\Localisation $localisation,
        private readonly \App\Personnes\NomDuPlanning $nomDuPlanning,
    ) {
    }

    /** Longueur minimale d'un mot de passe. */
    public const MOT_DE_PASSE_MIN = 10;

    #[Route('', name: 'personnes', methods: ['GET'])]
    public function liste(\App\Security\Invitations $invitations, Request $request, \App\Carte\Plan $plan): Response
    {
        // Deux présentations des mêmes résultats : la liste, par pages, et la carte, entière.
        $carte = 'carte' === $request->query->get('vue');
        $nom = mb_substr(trim((string) $request->query->get('nom')), 0, 100);
        // « Tous les rôles » envoie role= (vide) : getInt() refuserait ce texte par une erreur 400.
        $idRole = ctype_digit($r = (string) $request->query->get('role')) ? ((int) $r ?: null) : null;
        $role = null === $idRole ? null : $this->roles->find($idRole);
        $page = max(1, ctype_digit($n = (string) $request->query->get('page')) ? (int) $n : 1);
        if ($carte) {
            $toutes = $this->personnes->filtrer($nom, $role?->getId());
            $resultat = ['personnes' => $toutes, 'total' => \count($toutes)];
            $page = 1;
        } else {
            $resultat = $this->personnes->rechercher($nom, $role?->getId(), $page, self::PAR_PAGE);
        }
        $pages = $carte ? 1 : max(1, (int) ceil($resultat['total'] / self::PAR_PAGE));
        if ($page > $pages) {
            return $this->redirectToRoute('personnes', array_filter(['nom' => $nom, 'role' => $role?->getId(), 'page' => $pages]));
        }
        $demandes = $this->demandesInscription->enAttente();

        $reponse = $this->render('personnes/liste.html.twig', [
            'vue' => $carte ? 'carte' : 'liste',
            'carte' => $carte ? $plan->de($resultat['personnes']) : null,
            'personnes' => $resultat['personnes'],
            'filtre' => ['nom' => $nom, 'role' => $role],
            'roles' => $this->roles->enOrdre(),
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $resultat['total'], 'par_page' => self::PAR_PAGE],
            // Pour rattacher une demande d'inscription : toutes les fiches.
            'toutes' => [] === $demandes ? [] : $this->personnes->findBy([], ['nom' => 'ASC']),
            'invitations' => $invitations->enAttente(),
            'departements' => $this->departements->enOrdre(),
            'demandes' => array_map(fn ($d) => ['demande' => $d, 'fiche' => $this->demandesInscription->ficheProbable($d)], $demandes),
            'lieu_par_defaut' => $this->lieux->parDefaut()?->getNom() ?? '',
        ]);

        return $carte ? \App\Carte\Plan::proteger($reponse) : $reponse;
    }

    #[Route('/nouvelle', name: 'personne_nouvelle', methods: ['GET', 'POST'])]
    public function nouvelle(Request $request): Response
    {
        return $this->formulaire($request, null);
    }

    /** Depuis « À vérifier » : à qui correspond ce nom du Sheet ? */
    #[Route('/identifier', name: 'personne_identifier', methods: ['POST'])]
    public function identifier(Request $request, NomsInconnus $inconnus): Response
    {
        if (!$this->isCsrfTokenValid('personne_identifier', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $nom = (string) $request->request->get('nom');
        try {
            if (\in_array($request->request->get('action'), ['texte', 'ecarter'], true)) {
                $inconnus->garderCommeTexte($nom);
                $this->addFlash('succes', t('« %nom% » est gardé comme texte au planning : ce n’est pas une personne.', ['%nom%' => $nom]));
            } elseif ('creer' === $request->request->get('action')) {
                $this->addFlash('succes', t('%nom% est maintenant dans la liste des personnes.', ['%nom%' => $inconnus->creer($nom, $request->request->getBoolean('avec_postes'))->getNom()]));
            } else {
                $personne = $this->personnes->find($request->request->getInt('personne')) ?? throw new \DomainException('Choisissez la personne à associer.');
                $inconnus->associer($nom, $personne, $request->request->getBoolean('avec_postes'));
                $this->addFlash('succes', t('« %texte% » est maintenant reconnu comme %nom%.', ['%texte%' => $nom, '%nom%' => $personne->getNom()]));
            }
        } catch (\DomainException $e) {
            $this->addFlash('erreur', Traduisible::de($e));
        }

        return $this->redirectToRoute('accueil', ['trimestre' => $request->request->getInt('trimestre')]);
    }

    /** Depuis « À vérifier » : une personne placée sur un poste dont elle n'a pas le rôle. */
    #[Route('/{id}/poste-manquant', name: 'personne_poste_manquant', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function posteManquant(Personne $personne, Request $request, PostesManquants $manquants, TrimestreRepository $trimestres): Response
    {
        if (!$this->isCsrfTokenValid('poste_manquant', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $poste = $this->postes->find($request->request->getInt('poste')) ?? throw $this->createNotFoundException();
        $trimestre = $trimestres->find($request->request->getInt('trimestre')) ?? throw $this->createNotFoundException();
        if ('ajouter' === $request->request->get('action')) {
            $manquants->ajouterLePoste($personne, $poste);
            $this->addFlash('succes', t('%nom% a maintenant le rôle « %poste% ».', ['%nom%' => $personne->getNom(), '%poste%' => $poste->getLibelle()]));
        } else {
            $manquants->accepter($personne, $poste, $trimestre);
            $this->addFlash('succes', t('%nom% reste au planning sans avoir le rôle « %poste% ».', ['%nom%' => $personne->getNom(), '%poste%' => $poste->getLibelle()]));
        }

        return $this->redirectToRoute('accueil', ['trimestre' => $trimestre->getId()]);
    }

    #[Route('/{id}', name: 'personne_modifier', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function modifier(Personne $personne, Request $request): Response
    {
        return $this->formulaire($request, $personne);
    }

    #[Route('/{id}/supprimer', name: 'personne_supprimer', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function supprimer(Personne $personne, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('personne_supprimer', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (\App\Security\Responsable::estSoiMeme($this->getUser(), $personne)) {
            $this->addFlash('erreur', 'Vous ne pouvez pas supprimer votre propre fiche : demandez-le à un autre super admin.');

            return $this->redirectToRoute('personne_modifier', ['id' => $personne->getId()]);
        }
        $this->em->remove($personne);
        $this->em->flush();
        $this->addFlash('succes', t('%nom% a été supprimé de la liste. Le Google Sheet n’a pas été touché.', ['%nom%' => $personne->getNom()]));

        return $this->redirectToRoute('personnes');
    }

    private function formulaire(Request $request, ?Personne $personne): Response
    {
        $saisie = [
            'nom' => $personne?->getNom() ?? '',
            // Une fiche à compléter propose son nom du planning comme prénom.
            'prenom' => $personne?->getPrenomSaisi() ?? (null === $personne ? '' : mb_convert_case($personne->getNom(), \MB_CASE_TITLE)),
            'nom_de_famille' => $personne?->getNomDeFamille() ?? '',
            'alias' => implode(', ', $personne?->getAlias() ?? []),
            'telephone' => $personne?->getTelephoneLisible() ?? '',
            ...\App\Carte\Localisation::deLaFiche($personne),
            'latitude' => null === $personne?->getLatitude() ? '' : (string) $personne->getLatitude(),
            'longitude' => null === $personne?->getLongitude() ? '' : (string) $personne->getLongitude(),
            'accord_whatsapp' => null !== $personne?->getAccordWhatsappLe(),
            'roles' => array_map(fn (Role $r) => $r->getId(), $personne?->getRoles() ?? []),
            'lieu' => ($personne?->getLieu() ?? $this->lieux->parDefaut())?->getId() ?? 0,
            'admin' => $personne?->estAdmin() ?? false,
            'departement' => $personne?->getDepartement()?->getId() ?? 0,
            'email' => $personne?->getEmail() ?? '',
            'langue' => $personne?->getLangue() ?? '',
            'canal' => $personne?->getCanal() ?? Personne::CANAL_WHATSAPP,
            'inviter' => false,
        ];
        $erreur = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('personne', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $prenom = trim((string) preg_replace('/\s+/u', ' ', (string) $request->request->get('prenom')));
            $famille = trim((string) preg_replace('/\s+/u', ' ', (string) $request->request->get('nom_de_famille')));
            $saisie = [
                // Le nom du planning est tiré du prénom et du nom de famille.
                'nom' => '' === $prenom ? '' : $this->nomDuPlanning->pour($prenom, $famille, $personne),
                'prenom' => $prenom,
                'nom_de_famille' => $famille,
                'alias' => trim((string) $request->request->get('alias')),
                'telephone' => trim((string) $request->request->get('telephone')),
                ...\App\Carte\Localisation::saisie($request),
                'latitude' => trim((string) $request->request->get('latitude')),
                'longitude' => trim((string) $request->request->get('longitude')),
                'accord_whatsapp' => $request->request->getBoolean('accord_whatsapp'),
                'roles' => array_map('intval', $request->request->all('roles')),
                'lieu' => (int) $request->request->get('lieu'),
                // On entre au groupe admin par une invitation, on en sort par « Déclasser » : la fiche n'y touche pas.
                'admin' => $personne?->estAdmin() ?? false,
                'departement' => (int) $request->request->get('departement'),
                'email' => mb_strtolower(trim((string) $request->request->get('email'))),
                'langue' => (string) $request->request->get('langue'),
                'canal' => (string) $request->request->get('canal', Personne::CANAL_WHATSAPP),
                'inviter' => $request->request->getBoolean('inviter'),
            ];
            $alias = array_values(array_filter(array_map([Texte::class, 'nom'], preg_split('/[,\n]/', $saisie['alias']) ?: [])));
            $telephone = Telephone::normaliser($saisie['telephone']);
            $erreur = match (true) {
                '' === $prenom => 'Indiquez le prénom.',
                '' === $famille => 'Indiquez le nom de famille.',
                mb_strlen($prenom) > 100 || mb_strlen($famille) > 100 => 'Le prénom et le nom de famille ne dépassent pas 100 caractères.',
                default => $this->erreur($personne, $saisie['nom'], $alias),
            };
            if (null === $erreur && '' !== $saisie['telephone'] && null === $telephone) {
                $erreur = 'Ce numéro de téléphone n’est pas valable. Exemples : 06 39 98 00 01, ou +44 7700 900123 pour l’étranger.';
            }
            $erreur ??= $saisie['inviter'] && '' === $saisie['email'] ? 'Indiquez son adresse e-mail pour lui envoyer l’invitation.' : null;
            $erreur ??= Personne::CANAL_EMAIL === $saisie['canal'] && '' === $saisie['email'] ? 'Indiquez une adresse e-mail pour que cette personne reçoive les messages par e-mail.' : null;
            $erreur ??= $this->erreurDeConnexion($personne, $saisie['admin'], $saisie['email']);
            $erreur ??= $this->erreurDeDepartement($saisie['departement']);
            // Garde-fou : un super admin ne se range pas lui-même dans un département (il perdrait la gestion de l'outil).
            $erreur ??= \App\Security\Responsable::estSoiMeme($this->getUser(), $personne) && $saisie['departement'] !== ($personne->getDepartement()?->getId() ?? 0)
                ? 'Vous ne pouvez pas changer votre propre département : demandez-le à un autre super admin.' : null;
            [$gps, $erreurGps] = self::coordonnees($saisie['latitude'], $saisie['longitude']);
            $erreur ??= $erreurGps;
            $probleme = null === $erreur ? $this->localisation->completer($saisie) : null;
            $erreur ??= $probleme['message'] ?? \App\Carte\Localisation::erreur($saisie);
            if (null === $erreur) {
                return $this->enregistrer($personne, $saisie['nom'], $alias, $saisie['roles'], $saisie['lieu'], $telephone, $saisie['accord_whatsapp'], $saisie['admin'], $saisie['email'], $saisie['canal'], $saisie['inviter'], $saisie['departement'], ['rue' => $saisie['rue'], 'code_postal' => $saisie['code_postal'], 'commune' => $saisie['commune']], $gps, $prenom, $famille, $saisie['langue']);
            }
        }

        return $this->render('personnes/formulaire.html.twig', [
            'personne' => $personne,
            'saisie' => $saisie,
            'erreur' => $erreur,
            'probleme_adresse' => $probleme ?? null,
            'roles' => $this->roles->enOrdre(),
            'postes' => $this->postes->enOrdre(),
            'lieux' => $this->lieux->enOrdre(),
            'canaux' => Personne::CANAUX,
            'telegram_configure' => $this->telegram->estConfigure(),
            'historique' => null === $personne ? [] : $this->historique->derniers($personne),
            // L'invitation en attente vers cette fiche, ou vers son adresse.
            'invitation' => null === $personne ? null : (array_values(array_filter($this->invitationsEnAttente->enAttente(), fn ($i) => $i->getPersonne() === $personne || (null !== $personne->getEmail() && $i->getEmail() === $personne->getEmail())))[0] ?? null),
            'departements' => $this->departements->enOrdre(),
            'agenda' => null === $personne?->getId() ? null : $this->agenda->adresse($personne),
        ], new Response(status: null === $erreur ? 200 : 422));
    }

    /** @param list<string> $alias */
    private function erreur(?Personne $personne, string $nom, array $alias): string|TranslatableMessage|null
    {
        foreach ([$nom, ...$alias] as $n) {
            if (null !== $refus = $this->personnes->refusDuNom($n, $personne)) {
                return $refus;
            }
        }

        return null;
    }

    /**
     * @param list<string> $alias
     * @param list<int>    $idRoles
     */
    /**
     * Les coordonnées saisies : les deux, ou aucune. La virgule décimale est acceptée.
     *
     * @return array{0: ?array{float, float}, 1: ?string}
     */
    private static function coordonnees(string $latitude, string $longitude): array
    {
        if ('' === $latitude && '' === $longitude) {
            return [null, null];
        }
        $lat = str_replace(',', '.', $latitude);
        $lon = str_replace(',', '.', $longitude);
        if (!is_numeric($lat) || !is_numeric($lon)) {
            return [null, 'Indiquez la latitude et la longitude en degrés décimaux (par exemple 47.218371 et -1.553621), ou laissez les deux vides.'];
        }
        if (abs((float) $lat) > 90 || abs((float) $lon) > 180) {
            return [null, 'La latitude va de -90 à 90, la longitude de -180 à 180.'];
        }

        return [[(float) $lat, (float) $lon], null];
    }

    private function erreurDeDepartement(int $idDepartement): ?string
    {
        return 0 !== $idDepartement && null === $this->departements->find($idDepartement) ? 'Ce département n’existe plus. Choisissez-en un autre.' : null;
    }

    private function erreurDeConnexion(?Personne $personne, bool $admin, string $email): string|TranslatableMessage|null
    {
        if ('' !== $email && false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return 'Cette adresse e-mail n’est pas valable.';
        }
        if ('' !== $email && null !== ($autre = $this->personnes->findOneBy(['email' => $email])) && $autre !== $personne) {
            return t('Cette adresse e-mail est déjà celle de %nom%.', ['%nom%' => $autre->getNomComplet()]);
        }
        if (!$admin) {
            return null;
        }
        if ('' === $email) {
            return 'Un membre du groupe admin a besoin d’une adresse e-mail pour se connecter.';
        }

        return null;
    }

    private function enregistrer(?Personne $personne, string $nom, array $alias, array $idRoles, int $idLieu, ?string $telephone, bool $accordWhatsapp, bool $admin, string $email, string $canal = Personne::CANAL_WHATSAPP, bool $inviter = false, int $idDepartement = 0, array $adresse = ['rue' => '', 'code_postal' => '', 'commune' => ''], ?array $gps = null, string $prenom = '', string $nomDeFamille = '', string $langue = ''): Response
    {
        if (null === $personne) {
            $personne = new Personne($nom);
            $this->em->persist($personne);
        }
        $personne->setAlias($alias);
        $personne->renommer($nom);
        if ('' !== $prenom && '' !== $nomDeFamille) {
            $personne->identifier($prenom, $nomDeFamille);
        }
        $personne->setTelephone($telephone);
        if (null !== $message = $this->localisation->situer($personne, $adresse, $gps, true)) {
            $this->addFlash(...$message);
        }
        $personne->donnerAccordWhatsapp($accordWhatsapp);
        $personne->setRoles([] === $idRoles ? [] : $this->roles->findBy(['id' => $idRoles]));
        $lieu = $this->lieux->find($idLieu);
        $personne->setLieu(null === $lieu || $lieu->estParDefaut() ? null : $lieu);
        $personne->setEmail($email);
        $personne->setLangue('' === $langue ? null : $langue);
        $personne->choisirCanal($canal);
        $personne->setAdmin($admin);
        // Le département ne compte que pour un admin ; sans département, un admin est super admin.
        $personne->setDepartement($admin && 0 !== $idDepartement ? $this->departements->find($idDepartement) : null);
        // Les noms du planning restés inconnus jusqu'ici.
        foreach ($this->affectations->findBy(['personne' => null, 'note' => false]) as $affectation) {
            if ($personne->repondA($affectation->getNomDansLeSheet())) {
                $affectation->reconnaitre($personne);
            }
        }
        $this->em->flush();
        $this->addFlash('succes', t('%nom% est enregistré (« %planning% » dans le planning).', ['%nom%' => $personne->getNomComplet(), '%planning%' => $personne->getNom()]));
        if ($inviter) {
            $utilisateur = $this->getUser();
            try {
                $this->inscriptions->inviter($personne, $utilisateur instanceof \App\Security\Responsable ? mb_convert_case($utilisateur->getNom(), \MB_CASE_TITLE) : 'Un responsable du planning');
                $this->addFlash('succes', t('Invitation envoyée à %email% : la personne choisit elle-même comment recevoir les messages.', ['%email%' => $personne->getEmail()]));
            } catch (\App\Whatsapp\EnvoiRefuse $e) {
                $this->addFlash('erreur', Traduisible::de($e));
            }
        }

        return $this->redirectToRoute('personnes');
    }
}
