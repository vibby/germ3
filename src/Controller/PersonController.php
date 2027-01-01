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
        private readonly \App\Repository\PersonRepository $people,
        private readonly \App\Repository\DutyRepository $duties,
        private readonly \App\Repository\VenueRepository $venues,
        private readonly RoleRepository $roles,
        private readonly \App\Repository\AssignmentRepository $assignments,
        private readonly EntityManagerInterface $em,
        private readonly \App\Telegram\TelegramSettings $telegram,
        private readonly \App\Messaging\Signups $signups,
        private readonly \App\Messaging\History $history,
        private readonly \App\Messaging\SignupRequests $signupRequests,
        private readonly \App\Calendar\Calendar $calendar,
        private readonly \App\Repository\DepartmentRepository $departments,
        private readonly \App\Security\Invitations $pendingInvitations,
        private readonly \App\Map\Locator $locator,
        private readonly \App\People\ScheduleName $scheduleName,
    ) {
    }

    /** Longueur minimale d'un mot de passe. */
    public const MIN_PASSWORD_LENGTH = 10;

    #[Route(['fr' => '/personnes', 'en' => '/en/people', 'de' => '/de/personen', 'es' => '/es/personas', 'pt' => '/pt/pessoas'], name: 'people', methods: ['GET'])]
    public function list(\App\Security\Invitations $invitations, Request $request, \App\Map\MapView $plan): Response
    {
        // Deux présentations des mêmes résultats : la liste, par pages, et la carte, entière.
        $map = 'carte' === $request->query->get('vue');
        $name = mb_substr(trim((string) $request->query->get('nom')), 0, 100);
        // « Tous les rôles » envoie role= (vide) : getInt() refuserait ce texte par une erreur 400.
        $roleId = ctype_digit($r = (string) $request->query->get('role')) ? ((int) $r ?: null) : null;
        $role = null === $roleId ? null : $this->roles->find($roleId);
        $page = max(1, ctype_digit($n = (string) $request->query->get('page')) ? (int) $n : 1);
        if ($map) {
            $everyOne = $this->people->filter($name, $role?->getId());
            $result = ['personnes' => $everyOne, 'total' => \count($everyOne)];
            $page = 1;
        } else {
            $result = $this->people->search($name, $role?->getId(), $page, self::PER_PAGE);
        }
        $pages = $map ? 1 : max(1, (int) ceil($result['total'] / self::PER_PAGE));
        if ($page > $pages) {
            return $this->redirectToRoute('people', array_filter(['nom' => $name, 'role' => $role?->getId(), 'page' => $pages]));
        }
        $requests = $this->signupRequests->pending();

        $response = $this->render('people/list.html.twig', [
            'vue' => $map ? 'carte' : 'liste',
            'carte' => $map ? $plan->of($result['personnes']) : null,
            'personnes' => $result['personnes'],
            'filtre' => ['nom' => $name, 'role' => $role],
            'roles' => $this->roles->inOrder(),
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $result['total'], 'par_page' => self::PER_PAGE],
            // Pour rattacher une demande d'inscription : toutes les fiches.
            'toutes' => [] === $requests ? [] : $this->people->findBy([], ['name' => 'ASC']),
            'invitations' => $invitations->pending(),
            'departements' => $this->departments->inOrder(),
            'demandes' => array_map(fn ($d) => ['demande' => $d, 'fiche' => $this->signupRequests->likelyPerson($d)], $requests),
            'lieu_par_defaut' => $this->venues->byDefault()?->getName() ?? '',
        ]);

        return $map ? \App\Map\MapView::escape($response) : $response;
    }

    #[Route(['fr' => '/personnes/nouvelle', 'en' => '/en/people/new', 'de' => '/de/personen/neu', 'es' => '/es/personas/nueva', 'pt' => '/pt/pessoas/nova'], name: 'person_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        return $this->form($request, null);
    }

    /** Depuis « À vérifier » : à qui correspond ce nom du Sheet ? */
    #[Route(['fr' => '/personnes/identifier', 'en' => '/en/people/identify', 'de' => '/de/personen/zuordnen', 'es' => '/es/personas/identificar', 'pt' => '/pt/pessoas/identificar'], name: 'person_identify', methods: ['POST'])]
    public function identify(Request $request, UnknownNames $unknown): Response
    {
        if (!$this->isCsrfTokenValid('personne_identifier', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $name = (string) $request->request->get('nom');
        try {
            if (\in_array($request->request->get('action'), ['texte', 'ecarter'], true)) {
                $unknown->keepAsText($name);
                $this->addFlash('success', t('“%nom%” is kept as text in the schedule: it is not a person.', ['%nom%' => $name]));
            } elseif ('creer' === $request->request->get('action')) {
                $this->addFlash('success', t('%nom% is now in the list of people.', ['%nom%' => $unknown->create($name, $request->request->getBoolean('avec_postes'))->getName()]));
            } else {
                $person = $this->people->find($request->request->getInt('personne')) ?? throw new \DomainException('Choose the person to link.');
                $unknown->associate($name, $person, $request->request->getBoolean('avec_postes'));
                $this->addFlash('success', t('“%texte%” is now recognised as %nom%.', ['%texte%' => $name, '%nom%' => $person->getName()]));
            }
        } catch (\DomainException $e) {
            $this->addFlash('error', Translatable::of($e));
        }

        return $this->redirectToRoute('schedule', ['trimestre' => $request->request->getInt('trimestre')]);
    }

    /** Depuis « À vérifier » : une personne placée sur un poste dont elle n'a pas le rôle. */
    #[Route(['fr' => '/personnes/{id}/poste-manquant', 'en' => '/en/people/{id}/missing-position', 'de' => '/de/personen/{id}/fehlende-aufgabe', 'es' => '/es/personas/{id}/puesto-faltante', 'pt' => '/pt/pessoas/{id}/funcao-em-falta'], name: 'person_missing_duty', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function missingDuty(\App\Entity\Person $person, Request $request, MissingDuties $missing, \App\Repository\QuarterRepository $quarters): Response
    {
        if (!$this->isCsrfTokenValid('poste_manquant', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $duty = $this->duties->find($request->request->getInt('poste')) ?? throw $this->createNotFoundException();
        $quarter = $quarters->find($request->request->getInt('trimestre')) ?? throw $this->createNotFoundException();
        if ('ajouter' === $request->request->get('action')) {
            $missing->addDuty($person, $duty);
            $this->addFlash('success', t('%nom% now has the role “%poste%”.', ['%nom%' => $person->getName(), '%poste%' => $duty->getLabel()]));
        } else {
            $missing->accept($person, $duty, $quarter);
            $this->addFlash('success', t('%nom% stays in the schedule without having the role “%poste%”.', ['%nom%' => $person->getName(), '%poste%' => $duty->getLabel()]));
        }

        return $this->redirectToRoute('schedule', ['trimestre' => $quarter->getId()]);
    }

    #[Route(['fr' => '/personnes/{id}', 'en' => '/en/people/{id}', 'de' => '/de/personen/{id}', 'es' => '/es/personas/{id}', 'pt' => '/pt/pessoas/{id}'], name: 'person_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(\App\Entity\Person $person, Request $request): Response
    {
        return $this->form($request, $person);
    }

    #[Route(['fr' => '/personnes/{id}/supprimer', 'en' => '/en/people/{id}/delete', 'de' => '/de/personen/{id}/loeschen', 'es' => '/es/personas/{id}/eliminar', 'pt' => '/pt/pessoas/{id}/excluir'], name: 'person_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(\App\Entity\Person $person, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('personne_supprimer', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (\App\Security\AdminUser::isSelf($this->getUser(), $person)) {
            $this->addFlash('error', 'You cannot delete your own record: ask another super admin.');

            return $this->redirectToRoute('person_edit', ['id' => $person->getId()]);
        }
        $this->em->remove($person);
        $this->em->flush();
        $this->addFlash('success', t('%nom% has been removed from the list. The Google Sheet was not touched.', ['%nom%' => $person->getName()]));

        return $this->redirectToRoute('people');
    }

    private function form(Request $request, ?\App\Entity\Person $person): Response
    {
        $input = [
            'nom' => $person?->getName() ?? '',
            // Une fiche à compléter propose son nom du planning comme prénom.
            'prenom' => $person?->getEnteredFirstName() ?? (null === $person ? '' : mb_convert_case($person->getName(), \MB_CASE_TITLE)),
            'nom_de_famille' => $person?->getLastName() ?? '',
            'alias' => implode(', ', $person?->getAlias() ?? []),
            'telephone' => $person?->getReadablePhone() ?? '',
            ...\App\Map\Locator::fromPerson($person),
            'latitude' => null === $person?->getLatitude() ? '' : (string) $person->getLatitude(),
            'longitude' => null === $person?->getLongitude() ? '' : (string) $person->getLongitude(),
            'accord_whatsapp' => null !== $person?->getWhatsappConsentAt(),
            'roles' => array_map(fn (Role $r) => $r->getId(), $person?->getRoles() ?? []),
            'lieu' => ($person?->getVenue() ?? $this->venues->byDefault())?->getId() ?? 0,
            'admin' => $person?->isAdmin() ?? false,
            'departement' => $person?->getDepartment()?->getId() ?? 0,
            'email' => $person?->getEmail() ?? '',
            'langue' => $person?->getLanguage() ?? '',
            'canal' => $person?->getChannel() ?? \App\Entity\Person::CHANNEL_WHATSAPP,
            'inviter' => false,
        ];
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('personne', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $firstName = trim((string) preg_replace('/\s+/u', ' ', (string) $request->request->get('prenom')));
            $family = trim((string) preg_replace('/\s+/u', ' ', (string) $request->request->get('nom_de_famille')));
            $input = [
                // Le nom du planning est tiré du prénom et du nom de famille.
                'nom' => '' === $firstName ? '' : $this->scheduleName->for($firstName, $family, $person),
                'prenom' => $firstName,
                'nom_de_famille' => $family,
                'alias' => trim((string) $request->request->get('alias')),
                'telephone' => trim((string) $request->request->get('telephone')),
                ...\App\Map\Locator::input($request),
                'latitude' => trim((string) $request->request->get('latitude')),
                'longitude' => trim((string) $request->request->get('longitude')),
                'accord_whatsapp' => $request->request->getBoolean('accord_whatsapp'),
                'roles' => array_map('intval', $request->request->all('roles')),
                'lieu' => (int) $request->request->get('lieu'),
                // On entre au groupe admin par une invitation, on en sort par « Déclasser » : la fiche n'y touche pas.
                'admin' => $person?->isAdmin() ?? false,
                'departement' => (int) $request->request->get('departement'),
                'email' => mb_strtolower(trim((string) $request->request->get('email'))),
                'langue' => (string) $request->request->get('langue'),
                'canal' => (string) $request->request->get('canal', \App\Entity\Person::CHANNEL_WHATSAPP),
                'inviter' => $request->request->getBoolean('inviter'),
            ];
            $alias = array_values(array_filter(array_map([Text::class, 'name'], preg_split('/[,\n]/', $input['alias']) ?: [])));
            $phone = Phone::normalize($input['telephone']);
            $error = match (true) {
                '' === $firstName => 'Enter the first name.',
                '' === $family => 'Enter the last name.',
                mb_strlen($firstName) > 100 || mb_strlen($family) > 100 => 'First name and last name are at most 100 characters.',
                default => $this->error($person, $input['nom'], $alias),
            };
            if (null === $error && '' !== $input['telephone'] && null === $phone) {
                $error = 'This phone number is not valid. Examples: 06 39 98 00 01, or +44 7700 900123 abroad.';
            }
            $error ??= $input['inviter'] && '' === $input['email'] ? 'Enter their e-mail address to send them the invitation.' : null;
            $error ??= \App\Entity\Person::CHANNEL_EMAIL === $input['canal'] && '' === $input['email'] ? 'Enter an e-mail address so that this person receives the messages by e-mail.' : null;
            $error ??= $this->loginError($person, $input['admin'], $input['email']);
            $error ??= $this->departmentError($input['departement']);
            // Garde-fou : un super admin ne se range pas lui-même dans un département (il perdrait la gestion de l'outil).
            $error ??= \App\Security\AdminUser::isSelf($this->getUser(), $person) && $input['departement'] !== ($person->getDepartment()?->getId() ?? 0)
                ? 'You cannot change your own department: ask another super admin.' : null;
            [$gps, $gpsError] = self::coordinates($input['latitude'], $input['longitude']);
            $error ??= $gpsError;
            $problem = null === $error ? $this->locator->complete($input) : null;
            $error ??= $problem['message'] ?? \App\Map\Locator::error($input);
            if (null === $error) {
                return $this->save($person, $input['nom'], $alias, $input['roles'], $input['lieu'], $phone, $input['accord_whatsapp'], $input['admin'], $input['email'], $input['canal'], $input['inviter'], $input['departement'], ['rue' => $input['rue'], 'code_postal' => $input['code_postal'], 'commune' => $input['commune']], $gps, $firstName, $family, $input['langue']);
            }
        }

        return $this->render('people/form.html.twig', [
            'personne' => $person,
            'saisie' => $input,
            'erreur' => $error,
            'probleme_adresse' => $problem ?? null,
            'roles' => $this->roles->inOrder(),
            'postes' => $this->duties->inOrder(),
            'lieux' => $this->venues->inOrder(),
            'canaux' => \App\Entity\Person::CHANNELS,
            'telegram_configure' => $this->telegram->isConfigured(),
            'historique' => null === $person ? [] : $this->history->latest($person),
            // L'invitation en attente vers cette fiche, ou vers son adresse.
            'invitation' => null === $person ? null : (array_values(array_filter($this->pendingInvitations->pending(), fn ($i) => $i->getPerson() === $person || (null !== $person->getEmail() && $i->getEmail() === $person->getEmail())))[0] ?? null),
            'departements' => $this->departments->inOrder(),
            'agenda' => null === $person?->getId() ? null : $this->calendar->url($person),
        ], new Response(status: null === $error ? 200 : 422));
    }

    /** @param list<string> $alias */
    private function error(?\App\Entity\Person $person, string $name, array $alias): string|TranslatableMessage|null
    {
        foreach ([$name, ...$alias] as $n) {
            if (null !== $refusal = $this->people->nameRefusalFor($n, $person)) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * @param list<string> $alias
     * @param list<int>    $roleIds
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

    private function departmentError(int $departmentId): ?string
    {
        return 0 !== $departmentId && null === $this->departments->find($departmentId) ? 'This department no longer exists. Choose another one.' : null;
    }

    private function loginError(?\App\Entity\Person $person, bool $admin, string $email): string|TranslatableMessage|null
    {
        if ('' !== $email && false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return 'This e-mail address is not valid.';
        }
        if ('' !== $email && null !== ($other = $this->people->findOneBy(['email' => $email])) && $other !== $person) {
            return t('This e-mail address already belongs to %nom%.', ['%nom%' => $other->getFullName()]);
        }
        if (!$admin) {
            return null;
        }
        if ('' === $email) {
            return 'A member of the admin group needs an e-mail address to log in.';
        }

        return null;
    }

    private function save(?\App\Entity\Person $person, string $name, array $alias, array $roleIds, int $venueId, ?string $phone, bool $whatsappConsent, bool $admin, string $email, string $channel = \App\Entity\Person::CHANNEL_WHATSAPP, bool $invite = false, int $departmentId = 0, array $address = ['rue' => '', 'code_postal' => '', 'commune' => ''], ?array $gps = null, string $firstName = '', string $lastName = '', string $language = ''): Response
    {
        if (null === $person) {
            $person = new \App\Entity\Person($name);
            $this->em->persist($person);
        }
        $person->setAlias($alias);
        $person->rename($name);
        if ('' !== $firstName && '' !== $lastName) {
            $person->identify($firstName, $lastName);
        }
        $person->setPhone($phone);
        if (null !== $message = $this->locator->locate($person, $address, $gps, true)) {
            $this->addFlash(...$message);
        }
        $person->giveWhatsappConsent($whatsappConsent);
        $person->setRoles([] === $roleIds ? [] : $this->roles->findBy(['id' => $roleIds]));
        $venue = $this->venues->find($venueId);
        $person->setVenue(null === $venue || $venue->isDefault() ? null : $venue);
        $person->setEmail($email);
        $person->setLanguage('' === $language ? null : $language);
        $person->chooseChannel($channel);
        $person->setAdmin($admin);
        // Le département ne compte que pour un admin ; sans département, un admin est super admin.
        $person->setDepartment($admin && 0 !== $departmentId ? $this->departments->find($departmentId) : null);
        // Les noms du planning restés inconnus jusqu'ici.
        foreach ($this->assignments->findBy(['person' => null, 'note' => false]) as $assignment) {
            if ($person->answersTo($assignment->getNameInSheet())) {
                $assignment->recognize($person);
            }
        }
        $this->em->flush();
        $this->addFlash('success', t('%nom% is saved (“%planning%” in the schedule).', ['%nom%' => $person->getFullName(), '%planning%' => $person->getName()]));
        if ($invite) {
            $user = $this->getUser();
            try {
                $this->signups->invite($person, $user instanceof \App\Security\AdminUser ? mb_convert_case($user->getName(), \MB_CASE_TITLE) : 'Un responsable du planning');
                $this->addFlash('success', t('Invitation sent to %email%: the person chooses how to receive the messages.', ['%email%' => $person->getEmail()]));
            } catch (\App\Whatsapp\SendRefused $e) {
                $this->addFlash('error', Translatable::of($e));
            }
        }

        return $this->redirectToRoute('people');
    }
}
