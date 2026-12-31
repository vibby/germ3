<?php

namespace App\Controller;

use App\Entity\Person;
use App\Entity\Role;
use App\Language\Translatable;
use App\Planning\Grid\Text;
use App\Planning\Sync\UnknownNames;
use App\Planning\Sync\MissingDuties;
use App\Planning\Phone;
use App\Repository\AssignmentRepository;
use App\Repository\VenueRepository;
use App\Repository\PersonRepository;
use App\Repository\DutyRepository;
use App\Repository\RoleRepository;
use App\Repository\QuarterRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;

use function Symfony\Component\Translation\t;

final class PersonController extends AbstractController
{
    /** Personnes par page de la liste. */
    public const PER_PAGE = 25;

    public function __construct(
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly \App\Repository\DutyRepository $postes,
        private readonly \App\Repository\VenueRepository $lieux,
        private readonly RoleRepository $roles,
        private readonly \App\Repository\AssignmentRepository $affectations,
        private readonly EntityManagerInterface $em,
        private readonly \App\Telegram\TelegramSettings $telegram,
        private readonly \App\Messaging\Signups $inscriptions,
        private readonly \App\Messaging\History $historique,
        private readonly \App\Messaging\SignupRequests $demandesInscription,
        private readonly \App\Calendar\Calendar $agenda,
        private readonly \App\Repository\DepartmentRepository $departements,
        private readonly \App\Security\Invitations $invitationsEnAttente,
        private readonly \App\Map\Locator $localisation,
        private readonly \App\People\ScheduleName $nomDuPlanning,
    ) {
    }

    /** Longueur minimale d'un mot de passe. */
    public const MIN_PASSWORD_LENGTH = 10;

    #[Route(['fr' => '/personnes', 'en' => '/en/people', 'de' => '/de/personen', 'es' => '/es/personas', 'pt' => '/pt/pessoas'], name: 'people', methods: ['GET'])]
    public function list(\App\Security\Invitations $invitations, Request $request, \App\Map\MapView $plan): Response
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
            $resultat = $this->personnes->rechercher($nom, $role?->getId(), $page, self::PER_PAGE);
        }
        $pages = $carte ? 1 : max(1, (int) ceil($resultat['total'] / self::PER_PAGE));
        if ($page > $pages) {
            return $this->redirectToRoute('people', array_filter(['nom' => $nom, 'role' => $role?->getId(), 'page' => $pages]));
        }
        $demandes = $this->demandesInscription->pending();

        $reponse = $this->render('personnes/liste.html.twig', [
            'vue' => $carte ? 'carte' : 'liste',
            'carte' => $carte ? $plan->of($resultat['personnes']) : null,
            'personnes' => $resultat['personnes'],
            'filtre' => ['nom' => $nom, 'role' => $role],
            'roles' => $this->roles->enOrdre(),
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $resultat['total'], 'par_page' => self::PER_PAGE],
            // Pour rattacher une demande d'inscription : toutes les fiches.
            'toutes' => [] === $demandes ? [] : $this->personnes->findBy([], ['name' => 'ASC']),
            'invitations' => $invitations->pending(),
            'departements' => $this->departements->enOrdre(),
            'demandes' => array_map(fn ($d) => ['demande' => $d, 'fiche' => $this->demandesInscription->likelyPerson($d)], $demandes),
            'lieu_par_defaut' => $this->lieux->parDefaut()?->getName() ?? '',
        ]);

        return $carte ? \App\Map\MapView::escape($reponse) : $reponse;
    }

    #[Route(['fr' => '/personnes/nouvelle', 'en' => '/en/people/new', 'de' => '/de/personen/neu', 'es' => '/es/personas/nueva', 'pt' => '/pt/pessoas/nova'], name: 'person_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        return $this->form($request, null);
    }

    /** Depuis « À vérifier » : à qui correspond ce nom du Sheet ? */
    #[Route(['fr' => '/personnes/identifier', 'en' => '/en/people/identify', 'de' => '/de/personen/zuordnen', 'es' => '/es/personas/identificar', 'pt' => '/pt/pessoas/identificar'], name: 'person_identify', methods: ['POST'])]
    public function identify(Request $request, UnknownNames $inconnus): Response
    {
        if (!$this->isCsrfTokenValid('personne_identifier', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $nom = (string) $request->request->get('nom');
        try {
            if (\in_array($request->request->get('action'), ['texte', 'ecarter'], true)) {
                $inconnus->keepAsText($nom);
                $this->addFlash('succes', t('“%nom%” is kept as text in the schedule: it is not a person.', ['%nom%' => $nom]));
            } elseif ('creer' === $request->request->get('action')) {
                $this->addFlash('succes', t('%nom% is now in the list of people.', ['%nom%' => $inconnus->create($nom, $request->request->getBoolean('avec_postes'))->getName()]));
            } else {
                $personne = $this->personnes->find($request->request->getInt('personne')) ?? throw new \DomainException('Choose the person to link.');
                $inconnus->associate($nom, $personne, $request->request->getBoolean('avec_postes'));
                $this->addFlash('succes', t('“%texte%” is now recognised as %nom%.', ['%texte%' => $nom, '%nom%' => $personne->getName()]));
            }
        } catch (\DomainException $e) {
            $this->addFlash('erreur', Translatable::of($e));
        }

        return $this->redirectToRoute('schedule', ['trimestre' => $request->request->getInt('trimestre')]);
    }

    /** Depuis « À vérifier » : une personne placée sur un poste dont elle n'a pas le rôle. */
    #[Route(['fr' => '/personnes/{id}/poste-manquant', 'en' => '/en/people/{id}/missing-position', 'de' => '/de/personen/{id}/fehlende-aufgabe', 'es' => '/es/personas/{id}/puesto-faltante', 'pt' => '/pt/pessoas/{id}/funcao-em-falta'], name: 'person_missing_duty', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function missingDuty(\App\Entity\Person $personne, Request $request, MissingDuties $manquants, \App\Repository\QuarterRepository $trimestres): Response
    {
        if (!$this->isCsrfTokenValid('poste_manquant', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $poste = $this->postes->find($request->request->getInt('poste')) ?? throw $this->createNotFoundException();
        $trimestre = $trimestres->find($request->request->getInt('trimestre')) ?? throw $this->createNotFoundException();
        if ('ajouter' === $request->request->get('action')) {
            $manquants->addDuty($personne, $poste);
            $this->addFlash('succes', t('%nom% now has the role “%poste%”.', ['%nom%' => $personne->getName(), '%poste%' => $poste->getLabel()]));
        } else {
            $manquants->accept($personne, $poste, $trimestre);
            $this->addFlash('succes', t('%nom% stays in the schedule without having the role “%poste%”.', ['%nom%' => $personne->getName(), '%poste%' => $poste->getLabel()]));
        }

        return $this->redirectToRoute('schedule', ['trimestre' => $trimestre->getId()]);
    }

    #[Route(['fr' => '/personnes/{id}', 'en' => '/en/people/{id}', 'de' => '/de/personen/{id}', 'es' => '/es/personas/{id}', 'pt' => '/pt/pessoas/{id}'], name: 'person_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(\App\Entity\Person $personne, Request $request): Response
    {
        return $this->form($request, $personne);
    }

    #[Route(['fr' => '/personnes/{id}/supprimer', 'en' => '/en/people/{id}/delete', 'de' => '/de/personen/{id}/loeschen', 'es' => '/es/personas/{id}/eliminar', 'pt' => '/pt/pessoas/{id}/excluir'], name: 'person_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(\App\Entity\Person $personne, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('personne_supprimer', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (\App\Security\AdminUser::isSelf($this->getUser(), $personne)) {
            $this->addFlash('erreur', 'You cannot delete your own record: ask another super admin.');

            return $this->redirectToRoute('person_edit', ['id' => $personne->getId()]);
        }
        $this->em->remove($personne);
        $this->em->flush();
        $this->addFlash('succes', t('%nom% has been removed from the list. The Google Sheet was not touched.', ['%nom%' => $personne->getName()]));

        return $this->redirectToRoute('people');
    }

    private function form(Request $request, ?\App\Entity\Person $personne): Response
    {
        $saisie = [
            'nom' => $personne?->getName() ?? '',
            // Une fiche à compléter propose son nom du planning comme prénom.
            'prenom' => $personne?->getEnteredFirstName() ?? (null === $personne ? '' : mb_convert_case($personne->getName(), \MB_CASE_TITLE)),
            'nom_de_famille' => $personne?->getLastName() ?? '',
            'alias' => implode(', ', $personne?->getAlias() ?? []),
            'telephone' => $personne?->getReadablePhone() ?? '',
            ...\App\Map\Locator::fromPerson($personne),
            'latitude' => null === $personne?->getLatitude() ? '' : (string) $personne->getLatitude(),
            'longitude' => null === $personne?->getLongitude() ? '' : (string) $personne->getLongitude(),
            'accord_whatsapp' => null !== $personne?->getWhatsappConsentAt(),
            'roles' => array_map(fn (Role $r) => $r->getId(), $personne?->getRoles() ?? []),
            'lieu' => ($personne?->getVenue() ?? $this->lieux->parDefaut())?->getId() ?? 0,
            'admin' => $personne?->isAdmin() ?? false,
            'departement' => $personne?->getDepartment()?->getId() ?? 0,
            'email' => $personne?->getEmail() ?? '',
            'langue' => $personne?->getLanguage() ?? '',
            'canal' => $personne?->getChannel() ?? \App\Entity\Person::CHANNEL_WHATSAPP,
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
                'nom' => '' === $prenom ? '' : $this->nomDuPlanning->for($prenom, $famille, $personne),
                'prenom' => $prenom,
                'nom_de_famille' => $famille,
                'alias' => trim((string) $request->request->get('alias')),
                'telephone' => trim((string) $request->request->get('telephone')),
                ...\App\Map\Locator::input($request),
                'latitude' => trim((string) $request->request->get('latitude')),
                'longitude' => trim((string) $request->request->get('longitude')),
                'accord_whatsapp' => $request->request->getBoolean('accord_whatsapp'),
                'roles' => array_map('intval', $request->request->all('roles')),
                'lieu' => (int) $request->request->get('lieu'),
                // On entre au groupe admin par une invitation, on en sort par « Déclasser » : la fiche n'y touche pas.
                'admin' => $personne?->isAdmin() ?? false,
                'departement' => (int) $request->request->get('departement'),
                'email' => mb_strtolower(trim((string) $request->request->get('email'))),
                'langue' => (string) $request->request->get('langue'),
                'canal' => (string) $request->request->get('canal', \App\Entity\Person::CHANNEL_WHATSAPP),
                'inviter' => $request->request->getBoolean('inviter'),
            ];
            $alias = array_values(array_filter(array_map([Text::class, 'name'], preg_split('/[,\n]/', $saisie['alias']) ?: [])));
            $telephone = Phone::normalize($saisie['telephone']);
            $erreur = match (true) {
                '' === $prenom => 'Enter the first name.',
                '' === $famille => 'Enter the last name.',
                mb_strlen($prenom) > 100 || mb_strlen($famille) > 100 => 'First name and last name are at most 100 characters.',
                default => $this->error($personne, $saisie['nom'], $alias),
            };
            if (null === $erreur && '' !== $saisie['telephone'] && null === $telephone) {
                $erreur = 'This phone number is not valid. Examples: 06 39 98 00 01, or +44 7700 900123 abroad.';
            }
            $erreur ??= $saisie['inviter'] && '' === $saisie['email'] ? 'Enter their e-mail address to send them the invitation.' : null;
            $erreur ??= \App\Entity\Person::CHANNEL_EMAIL === $saisie['canal'] && '' === $saisie['email'] ? 'Enter an e-mail address so that this person receives the messages by e-mail.' : null;
            $erreur ??= $this->loginError($personne, $saisie['admin'], $saisie['email']);
            $erreur ??= $this->departmentError($saisie['departement']);
            // Garde-fou : un super admin ne se range pas lui-même dans un département (il perdrait la gestion de l'outil).
            $erreur ??= \App\Security\AdminUser::isSelf($this->getUser(), $personne) && $saisie['departement'] !== ($personne->getDepartment()?->getId() ?? 0)
                ? 'You cannot change your own department: ask another super admin.' : null;
            [$gps, $erreurGps] = self::coordinates($saisie['latitude'], $saisie['longitude']);
            $erreur ??= $erreurGps;
            $probleme = null === $erreur ? $this->localisation->complete($saisie) : null;
            $erreur ??= $probleme['message'] ?? \App\Map\Locator::error($saisie);
            if (null === $erreur) {
                return $this->save($personne, $saisie['nom'], $alias, $saisie['roles'], $saisie['lieu'], $telephone, $saisie['accord_whatsapp'], $saisie['admin'], $saisie['email'], $saisie['canal'], $saisie['inviter'], $saisie['departement'], ['rue' => $saisie['rue'], 'code_postal' => $saisie['code_postal'], 'commune' => $saisie['commune']], $gps, $prenom, $famille, $saisie['langue']);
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
            'canaux' => \App\Entity\Person::CHANNELS,
            'telegram_configure' => $this->telegram->isConfigured(),
            'historique' => null === $personne ? [] : $this->historique->latest($personne),
            // L'invitation en attente vers cette fiche, ou vers son adresse.
            'invitation' => null === $personne ? null : (array_values(array_filter($this->invitationsEnAttente->pending(), fn ($i) => $i->getPerson() === $personne || (null !== $personne->getEmail() && $i->getEmail() === $personne->getEmail())))[0] ?? null),
            'departements' => $this->departements->enOrdre(),
            'agenda' => null === $personne?->getId() ? null : $this->agenda->url($personne),
        ], new Response(status: null === $erreur ? 200 : 422));
    }

    /** @param list<string> $alias */
    private function error(?\App\Entity\Person $personne, string $nom, array $alias): string|TranslatableMessage|null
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
    private static function coordinates(string $latitude, string $longitude): array
    {
        if ('' === $latitude && '' === $longitude) {
            return [null, null];
        }
        $lat = str_replace(',', '.', $latitude);
        $lon = str_replace(',', '.', $longitude);
        if (!is_numeric($lat) || !is_numeric($lon)) {
            return [null, 'Enter latitude and longitude in decimal degrees (for example 47.218371 and -1.553621), or leave both empty.'];
        }
        if (abs((float) $lat) > 90 || abs((float) $lon) > 180) {
            return [null, 'Latitude goes from -90 to 90, longitude from -180 to 180.'];
        }

        return [[(float) $lat, (float) $lon], null];
    }

    private function departmentError(int $idDepartement): ?string
    {
        return 0 !== $idDepartement && null === $this->departements->find($idDepartement) ? 'This department no longer exists. Choose another one.' : null;
    }

    private function loginError(?\App\Entity\Person $personne, bool $admin, string $email): string|TranslatableMessage|null
    {
        if ('' !== $email && false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return 'This e-mail address is not valid.';
        }
        if ('' !== $email && null !== ($autre = $this->personnes->findOneBy(['email' => $email])) && $autre !== $personne) {
            return t('This e-mail address already belongs to %nom%.', ['%nom%' => $autre->getFullName()]);
        }
        if (!$admin) {
            return null;
        }
        if ('' === $email) {
            return 'A member of the admin group needs an e-mail address to log in.';
        }

        return null;
    }

    private function save(?\App\Entity\Person $personne, string $nom, array $alias, array $idRoles, int $idLieu, ?string $telephone, bool $accordWhatsapp, bool $admin, string $email, string $canal = \App\Entity\Person::CHANNEL_WHATSAPP, bool $inviter = false, int $idDepartement = 0, array $adresse = ['rue' => '', 'code_postal' => '', 'commune' => ''], ?array $gps = null, string $prenom = '', string $nomDeFamille = '', string $langue = ''): Response
    {
        if (null === $personne) {
            $personne = new \App\Entity\Person($nom);
            $this->em->persist($personne);
        }
        $personne->setAlias($alias);
        $personne->rename($nom);
        if ('' !== $prenom && '' !== $nomDeFamille) {
            $personne->identify($prenom, $nomDeFamille);
        }
        $personne->setPhone($telephone);
        if (null !== $message = $this->localisation->locate($personne, $adresse, $gps, true)) {
            $this->addFlash(...$message);
        }
        $personne->giveWhatsappConsent($accordWhatsapp);
        $personne->setRoles([] === $idRoles ? [] : $this->roles->findBy(['id' => $idRoles]));
        $lieu = $this->lieux->find($idLieu);
        $personne->setVenue(null === $lieu || $lieu->isDefault() ? null : $lieu);
        $personne->setEmail($email);
        $personne->setLanguage('' === $langue ? null : $langue);
        $personne->chooseChannel($canal);
        $personne->setAdmin($admin);
        // Le département ne compte que pour un admin ; sans département, un admin est super admin.
        $personne->setDepartment($admin && 0 !== $idDepartement ? $this->departements->find($idDepartement) : null);
        // Les noms du planning restés inconnus jusqu'ici.
        foreach ($this->affectations->findBy(['person' => null, 'note' => false]) as $affectation) {
            if ($personne->answersTo($affectation->getNameInSheet())) {
                $affectation->recognize($personne);
            }
        }
        $this->em->flush();
        $this->addFlash('succes', t('%nom% is saved (“%planning%” in the schedule).', ['%nom%' => $personne->getFullName(), '%planning%' => $personne->getName()]));
        if ($inviter) {
            $utilisateur = $this->getUser();
            try {
                $this->inscriptions->invite($personne, $utilisateur instanceof \App\Security\AdminUser ? mb_convert_case($utilisateur->getName(), \MB_CASE_TITLE) : 'Un responsable du planning');
                $this->addFlash('succes', t('Invitation sent to %email%: the person chooses how to receive the messages.', ['%email%' => $personne->getEmail()]));
            } catch (\App\Whatsapp\SendRefused $e) {
                $this->addFlash('erreur', Translatable::of($e));
            }
        }

        return $this->redirectToRoute('people');
    }
}
