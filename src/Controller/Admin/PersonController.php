<?php

namespace App\Controller\Admin;

use App\Entity\Person;
use App\Entity\Role;
use App\Language\Translatable;
use App\Planning\Grid\Text;
use App\Planning\Phone;
use App\Planning\Sync\MissingDuties;
use App\Planning\Sync\UnknownNames;
use App\Repository\AssignmentRepository;
use App\Repository\DutyRepository;
use App\Repository\PersonRepository;
use App\Repository\QuarterRepository;
use App\Repository\RoleRepository;
use App\Repository\VenueRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;

use function Symfony\Component\Translation\t;

final class PersonController extends AbstractController
{
    /** People per page of the list. */
    public const PER_PAGE = 25;

    public function __construct(
        private readonly PersonRepository $people,
        private readonly DutyRepository $duties,
        private readonly VenueRepository $venues,
        private readonly RoleRepository $roles,
        private readonly AssignmentRepository $assignments,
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

    /** Minimum length of a password. */
    public const MIN_PASSWORD_LENGTH = 10;

    #[Route(['fr' => '/fr/personnes', 'en' => '/en/people', 'de' => '/de/personen', 'es' => '/es/personas', 'pt' => '/pt/pessoas'], name: 'people', methods: ['GET'])]
    public function list(\App\Security\Invitations $invitations, Request $request, \App\Map\MapView $plan): Response
    {
        // Two views of the same results: the list, by pages, and the map, whole.
        $map = 'map' === $request->query->get('view');
        $name = mb_substr(trim((string) $request->query->get('name')), 0, 100);
        // "All roles" sends role= (empty): getInt() would refuse this text with a 400 error.
        $roleId = ctype_digit($r = (string) $request->query->get('role')) ? ((int) $r ?: null) : null;
        $role = null === $roleId ? null : $this->roles->find($roleId);
        $page = max(1, ctype_digit($n = (string) $request->query->get('page')) ? (int) $n : 1);
        if ($map) {
            $everyOne = $this->people->filter($name, $role?->getId());
            $result = ['people' => $everyOne, 'total' => \count($everyOne)];
            $page = 1;
        } else {
            $result = $this->people->search($name, $role?->getId(), $page, self::PER_PAGE);
        }
        $pages = $map ? 1 : max(1, (int) ceil($result['total'] / self::PER_PAGE));
        if ($page > $pages) {
            return $this->redirectToRoute('people', array_filter(['name' => $name, 'role' => $role?->getId(), 'page' => $pages]));
        }
        $requests = $this->signupRequests->pending();

        $response = $this->render('people/list.html.twig', [
            'view' => $map ? 'map' : 'list',
            'map' => $map ? $plan->of($result['people']) : null,
            'people' => $result['people'],
            'filter' => ['name' => $name, 'role' => $role],
            'roles' => $this->roles->inOrder(),
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $result['total'], 'per_page' => self::PER_PAGE],
            // To attach a sign-up request: every record.
            'all' => [] === $requests ? [] : $this->people->findBy([], ['name' => 'ASC']),
            'invitations' => $invitations->pending(),
            'departments' => $this->departments->inOrder(),
            'requests' => array_map(fn ($d) => ['request' => $d, 'record' => $this->signupRequests->likelyPerson($d)], $requests),
            'default_venue' => $this->venues->byDefault()?->getName() ?? '',
        ]);

        return $map ? \App\Map\MapView::escape($response) : $response;
    }

    #[Route(['fr' => '/fr/personnes/nouvelle', 'en' => '/en/people/new', 'de' => '/de/personen/neu', 'es' => '/es/personas/nueva', 'pt' => '/pt/pessoas/nova'], name: 'person_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        return $this->form($request, null);
    }

    /** From "To check": who does this Sheet name belong to? */
    #[Route(['fr' => '/fr/personnes/identifier', 'en' => '/en/people/identify', 'de' => '/de/personen/zuordnen', 'es' => '/es/personas/identificar', 'pt' => '/pt/pessoas/identificar'], name: 'person_identify', methods: ['POST'])]
    public function identify(Request $request, UnknownNames $unknown): Response
    {
        if (!$this->isCsrfTokenValid('person_identify', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $name = (string) $request->request->get('name');
        try {
            if (\in_array($request->request->get('action'), ['texte', 'ecarter'], true)) {
                $unknown->keepAsText($name);
                $this->addFlash('success', t('“%name%” is kept as text in the schedule: it is not a person.', ['%name%' => $name]));
            } elseif ('creer' === $request->request->get('action')) {
                $this->addFlash('success', t('%name% is now in the list of people.', ['%name%' => $unknown->create($name, $request->request->getBoolean('with_duties'))->getName()]));
            } else {
                $person = $this->people->find($request->request->getInt('person')) ?? throw new \DomainException('Choose the person to link.');
                $unknown->associate($name, $person, $request->request->getBoolean('with_duties'));
                $this->addFlash('success', t('“%text%” is now recognised as %name%.', ['%text%' => $name, '%name%' => $person->getName()]));
            }
        } catch (\DomainException $e) {
            $this->addFlash('error', Translatable::of($e));
        }

        return $this->redirectToRoute('schedule', ['quarter' => $request->request->getInt('quarter')]);
    }

    /** From "To check": a person placed on a position whose role they do not have. */
    #[Route(['fr' => '/fr/personnes/{id}/poste-manquant', 'en' => '/en/people/{id}/missing-position', 'de' => '/de/personen/{id}/fehlende-aufgabe', 'es' => '/es/personas/{id}/puesto-faltante', 'pt' => '/pt/pessoas/{id}/funcao-em-falta'], name: 'person_missing_duty', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function missingDuty(Person $person, Request $request, MissingDuties $missing, QuarterRepository $quarters): Response
    {
        if (!$this->isCsrfTokenValid('missing_duty', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $duty = $this->duties->find($request->request->getInt('duty')) ?? throw $this->createNotFoundException();
        $quarter = $quarters->find($request->request->getInt('quarter')) ?? throw $this->createNotFoundException();
        if ('ajouter' === $request->request->get('action')) {
            $missing->addDuty($person, $duty);
            $this->addFlash('success', t('%name% now has the role “%duty%”.', ['%name%' => $person->getName(), '%duty%' => $duty->getLabel()]));
        } else {
            $missing->accept($person, $duty, $quarter);
            $this->addFlash('success', t('%name% stays in the schedule without having the role “%duty%”.', ['%name%' => $person->getName(), '%duty%' => $duty->getLabel()]));
        }

        return $this->redirectToRoute('schedule', ['quarter' => $quarter->getId()]);
    }

    #[Route(['fr' => '/fr/personnes/{id}', 'en' => '/en/people/{id}', 'de' => '/de/personen/{id}', 'es' => '/es/personas/{id}', 'pt' => '/pt/pessoas/{id}'], name: 'person_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Person $person, Request $request): Response
    {
        return $this->form($request, $person);
    }

    #[Route(['fr' => '/fr/personnes/{id}/supprimer', 'en' => '/en/people/{id}/delete', 'de' => '/de/personen/{id}/loeschen', 'es' => '/es/personas/{id}/eliminar', 'pt' => '/pt/pessoas/{id}/excluir'], name: 'person_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Person $person, Request $request): Response
    {
        if (!$this->isCsrfTokenValid('person_delete', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }
        if (\App\Security\AdminUser::isSelf($this->getUser(), $person)) {
            $this->addFlash('error', 'You cannot delete your own record: ask another super admin.');

            return $this->redirectToRoute('person_edit', ['id' => $person->getId()]);
        }
        $this->em->remove($person);
        $this->em->flush();
        $this->addFlash('success', t('%name% has been removed from the list. The Google Sheet was not touched.', ['%name%' => $person->getName()]));

        return $this->redirectToRoute('people');
    }

    private function form(Request $request, ?Person $person): Response
    {
        $input = [
            'name' => $person?->getName() ?? '',
            // A record to complete offers its schedule name as the first name.
            'first_name' => $person?->getEnteredFirstName() ?? (null === $person ? '' : mb_convert_case($person->getName(), \MB_CASE_TITLE)),
            'last_name' => $person?->getLastName() ?? '',
            'alias' => implode(', ', $person?->getAlias() ?? []),
            'phone' => $person?->getReadablePhone() ?? '',
            ...\App\Map\Locator::fromPerson($person),
            'latitude' => null === $person?->getLatitude() ? '' : (string) $person->getLatitude(),
            'longitude' => null === $person?->getLongitude() ? '' : (string) $person->getLongitude(),
            'whatsapp_consent' => null !== $person?->getWhatsappConsentAt(),
            'roles' => array_map(fn (Role $r) => $r->getId(), $person?->getRoles() ?? []),
            'venue' => ($person?->getVenue() ?? $this->venues->byDefault())?->getId() ?? 0,
            'admin' => $person?->isAdmin() ?? false,
            'department' => $person?->getDepartment()?->getId() ?? 0,
            'email' => $person?->getEmail() ?? '',
            'language' => $person?->getLanguage() ?? '',
            'channel' => $person?->getChannel() ?? Person::CHANNEL_WHATSAPP,
            'invite' => false,
        ];
        $error = null;
        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('person', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $firstName = trim((string) preg_replace('/\s+/u', ' ', (string) $request->request->get('first_name')));
            $family = trim((string) preg_replace('/\s+/u', ' ', (string) $request->request->get('last_name')));
            $input = [
                // The schedule name is taken from the first name and surname.
                'name' => '' === $firstName ? '' : $this->scheduleName->for($firstName, $family, $person),
                'first_name' => $firstName,
                'last_name' => $family,
                'alias' => trim((string) $request->request->get('alias')),
                'phone' => trim((string) $request->request->get('phone')),
                ...\App\Map\Locator::input($request),
                'latitude' => trim((string) $request->request->get('latitude')),
                'longitude' => trim((string) $request->request->get('longitude')),
                'whatsapp_consent' => $request->request->getBoolean('whatsapp_consent'),
                'roles' => array_values(array_map(static fn (mixed $id) => \is_scalar($id) ? (int) $id : 0, $request->request->all('roles'))),
                'venue' => (int) $request->request->get('venue'),
                // One enters the admin group through an invitation and leaves it through "Demote": the record does not touch it.
                'admin' => $person?->isAdmin() ?? false,
                'department' => (int) $request->request->get('department'),
                'email' => mb_strtolower(trim((string) $request->request->get('email'))),
                'language' => (string) $request->request->get('language'),
                'channel' => (string) $request->request->get('channel', Person::CHANNEL_WHATSAPP),
                'invite' => $request->request->getBoolean('invite'),
            ];
            $alias = array_values(array_filter(array_map([Text::class, 'name'], preg_split('/[,\n]/', $input['alias']) ?: [])));
            $phone = Phone::normalize($input['phone']);
            $error = match (true) {
                '' === $firstName => 'Enter the first name.',
                '' === $family => 'Enter the last name.',
                mb_strlen($firstName) > 100 || mb_strlen($family) > 100 => 'First name and last name are at most 100 characters.',
                default => $this->error($person, $input['name'], $alias),
            };
            if (null === $error && '' !== $input['phone'] && null === $phone) {
                $error = 'This phone number is not valid. Examples: 06 39 98 00 01, or +44 7700 900123 abroad.';
            }
            $error ??= $input['invite'] && '' === $input['email'] ? 'Enter their e-mail address to send them the invitation.' : null;
            $error ??= Person::CHANNEL_EMAIL === $input['channel'] && '' === $input['email'] ? 'Enter an e-mail address so that this person receives the messages by e-mail.' : null;
            $error ??= $this->loginError($person, $input['admin'], $input['email']);
            $error ??= $this->departmentError($input['department']);
            // Safeguard: a super admin does not put themselves in a department (they would lose management of the tool).
            $error ??= \App\Security\AdminUser::isSelf($this->getUser(), $person) && $input['department'] !== ($person?->getDepartment()?->getId() ?? 0)
                ? 'You cannot change your own department: ask another super admin.' : null;
            [$gps, $gpsError] = self::coordinates($input['latitude'], $input['longitude']);
            $error ??= $gpsError;
            $address = ['street' => $input['street'], 'postcode' => $input['postcode'], 'town' => $input['town']];
            $problem = null === $error ? $this->locator->complete($address) : null;
            $input = [...$input, ...$address];
            $error ??= $problem['message'] ?? \App\Map\Locator::error($input);
            if (null === $error) {
                return $this->save($person, $input['name'], $alias, $input['roles'], $input['venue'], $phone, $input['whatsapp_consent'], $input['admin'], $input['email'], $input['channel'], $input['invite'], $input['department'], $address, $gps, $firstName, $family, $input['language']);
            }
        }

        return $this->render('people/form.html.twig', [
            'person' => $person,
            'input' => $input,
            'error' => $error,
            'address_problem' => $problem ?? null,
            'roles' => $this->roles->inOrder(),
            'duties' => $this->duties->inOrder(),
            'venues' => $this->venues->inOrder(),
            'channels' => Person::CHANNELS,
            'telegram_configured' => $this->telegram->isConfigured(),
            'history' => null === $person ? [] : $this->history->latest($person),
            // The pending invitation to this record, or to its address.
            'invitation' => null === $person ? null : (array_values(array_filter($this->pendingInvitations->pending(), fn ($i) => $i->getPerson() === $person || (null !== $person->getEmail() && $i->getEmail() === $person->getEmail())))[0] ?? null),
            'departments' => $this->departments->inOrder(),
            'calendar' => null === $person?->getId() ? null : $this->calendar->url($person),
        ], new Response(status: null === $error ? 200 : 422));
    }

    /** @param list<string> $alias */
    private function error(?Person $person, string $name, array $alias): string|TranslatableMessage|null
    {
        foreach ([$name, ...$alias] as $n) {
            if (null !== $refusal = $this->people->nameRefusalFor($n, $person)) {
                return $refusal;
            }
        }

        return null;
    }

    /**
     * The coordinates entered: both, or neither. The decimal comma is accepted.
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

    private function loginError(?Person $person, bool $admin, string $email): string|TranslatableMessage|null
    {
        if ('' !== $email && false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
            return 'This e-mail address is not valid.';
        }
        if ('' !== $email && null !== ($other = $this->people->findOneBy(['email' => $email])) && $other !== $person) {
            return t('This e-mail address already belongs to %name%.', ['%name%' => $other->getFullName()]);
        }
        if (!$admin) {
            return null;
        }
        if ('' === $email) {
            return 'A member of the admin group needs an e-mail address to log in.';
        }

        return null;
    }

    /**
     * @param list<string>                                          $alias
     * @param list<int>                                             $roleIds
     * @param array{street: string, postcode: string, town: string} $address
     * @param array{float, float}|null                              $gps
     */
    private function save(?Person $person, string $name, array $alias, array $roleIds, int $venueId, ?string $phone, bool $whatsappConsent, bool $admin, string $email, string $channel = Person::CHANNEL_WHATSAPP, bool $invite = false, int $departmentId = 0, array $address = ['street' => '', 'postcode' => '', 'town' => ''], ?array $gps = null, string $firstName = '', string $lastName = '', string $language = ''): Response
    {
        if (null === $person) {
            $person = new Person($name);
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
        // The department only counts for an admin; without a department, an admin is a super admin.
        $person->setDepartment($admin && 0 !== $departmentId ? $this->departments->find($departmentId) : null);
        // The schedule names that have stayed unknown until now.
        foreach ($this->assignments->findBy(['person' => null, 'note' => false]) as $assignment) {
            if ($person->answersTo($assignment->getNameInSheet())) {
                $assignment->recognize($person);
            }
        }
        $this->em->flush();
        $this->addFlash('success', t('%name% is saved (“%schedule_name%” in the schedule).', ['%name%' => $person->getFullName(), '%schedule_name%' => $person->getName()]));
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
