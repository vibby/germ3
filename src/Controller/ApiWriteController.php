<?php

namespace App\Controller;

use App\Api\TokenAuthenticator;
use App\Api\Conflict;
use App\Api\InvalidInput;
use App\Api\Output;
use App\Language\Translatable;
use App\Map\Locator;
use App\Entity\Assignment;
use App\Entity\Venue;
use App\Entity\Person;
use App\Entity\Duty;
use App\Entity\Role;
use App\Entity\Quarter;
use App\People\ScheduleName;
use App\Planning\Status;
use App\Planning\Sync\Synchronizer;
use App\Planning\Phone;
use App\Repository\ReplacementRequestRepository;
use App\Repository\PersonRepository;
use App\Security\Scope;
use App\Whatsapp\Replacements;
use App\Whatsapp\Replies;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API v1, writing: it takes a token with the write right. Each route goes
 * through the same code as germ's pages: the Google Sheet is written the same
 * way, with the same safeguards (a cell edited in the Sheet meanwhile is not
 * overwritten: 409). Request bodies are JSON.
 */
#[Route('/api/v1')]
final class ApiWriteController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Scope $perimetre,
        private readonly Synchronizer $synchroniseur,
        private readonly Replies $reponses,
        private readonly Replacements $remplacements,
        private readonly \App\Repository\ReplacementRequestRepository $demandes,
        private readonly \App\Repository\PersonRepository $personnes,
        private readonly ScheduleName $nomDuPlanning,
        private readonly Locator $localisation,
    ) {
    }

    /**
     * Puts a person on a free slot of a duty, on a date:
     * {"date": "2027-01-09", "duty_id": 3, "person_id": 12}. 201 with the
     * assignment; 409 if no slot is free any more, if the person is already
     * there, or if the cell was edited in the Sheet.
     */
    #[Route('/schedule/assignments', name: 'api_assign', methods: ['POST'])]
    public function assign(Request $request): JsonResponse
    {
        $corps = $this->body($request);
        $poste = $this->duty($corps);
        $personne = $this->personFromBody($corps, 'person_id');
        $date = $this->date($corps, 'date');
        $samedi = $poste->saturdayOf($date);
        $trimestre = null;
        foreach ($this->em->getRepository(\App\Entity\Quarter::class)->findAll() as $t) {
            if (\in_array($samedi, $t->getSaturdays(), true)) {
                $trimestre = $t;
            }
        }
        // The day of the duty's event: its Saturday is indeed a Saturday, of a known quarter.
        if (null === $trimestre || '6' !== (new \DateTimeImmutable($samedi))->format('N')) {
            throw InvalidInput::field('date', sprintf('The duty “%s” does not take place on %s in a quarter of germ.', $poste->getLabel(), $date));
        }
        if (!$personne->canHold($poste)) {
            throw InvalidInput::field('person_id', sprintf('%s does not have the role “%s” at this venue.', $personne->getFullName(), $poste->getLabel()));
        }
        $resultat = $this->synchroniseur->fill($trimestre, [$date => [$poste->getId() => [$personne]]]);
        if (0 === $resultat['ecrites']) {
            throw new Conflict('Nothing is written: no free slot left, the person is already there, or the cell was edited in the Google Sheet meanwhile.');
        }
        $affectation = $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy(['quarter' => $trimestre, 'date' => new \DateTimeImmutable($date), 'duty' => $poste, 'person' => $personne], ['id' => 'DESC']);

        return new JsonResponse(['data' => Output::assignment($affectation)], Response::HTTP_CREATED);
    }

    /**
     * Replaces the person of a slot with another: {"person_id": 12}.
     * The status goes back to "planned", unless {"status": "confirmed"}.
     */
    #[Route('/schedule/assignments/{id}/person', name: 'api_replace', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function replace(int $id, Request $request): JsonResponse
    {
        $place = $this->slot($id);
        $corps = $this->body($request);
        $personne = $this->personFromBody($corps, 'person_id');
        $statut = $this->statusFromBody($corps, Status::Planned);
        if (Status::Refused === $statut) {
            throw InvalidInput::field('status', 'A person being placed has not withdrawn: "planned" or "confirmed".');
        }
        if (!$this->synchroniseur->replace($place, $personne, $statut)) {
            throw new Conflict('The cell was edited in the Google Sheet meanwhile: nothing is written, the Sheet’s edit is kept (an alert reports it in germ).');
        }

        return new JsonResponse(['data' => Output::assignment($place)]);
    }

    /**
     * Confirms or withdraws the person of a slot: {"status": "confirmed"},
     * "refused" or "planned". Like their own reply: a withdrawal frees the
     * slot, tells the coordinators (alert) and offers the slot to available
     * people through their channel.
     */
    #[Route('/schedule/assignments/{id}/status', name: 'api_status', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function status(int $id, Request $request): JsonResponse
    {
        $place = $this->slot($id);
        $statut = $this->statusFromBody($this->body($request));
        if (null === $statut) {
            throw InvalidInput::field('status', 'Give "status": planned, confirmed or refused.');
        }
        if (null === $place->getPerson()) {
            throw new Conflict('Nobody is placed here: nothing to confirm or withdraw.');
        }
        if (Status::Planned === $statut) {
            $place->setStatus($statut);
        } else {
            $this->reponses->apply([$place], $statut);
        }
        $this->em->flush();

        return new JsonResponse(['data' => Output::assignment($place)]);
    }

    /**
     * Offers the slot to available people (WhatsApp, e-mail, Telegram).
     * 202 with the number of people reached; 409 if a request is already
     * under way, if the date has passed or if nobody is available.
     */
    #[Route('/schedule/assignments/{id}/replacement', name: 'api_request_replacement', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function requestReplacement(int $id, Request $request): JsonResponse
    {
        $this->requireWrite($request);
        $place = $this->slot($id);
        if (null !== $this->demandes->enCoursPour($place)) {
            throw new Conflict('A replacement request is already under way for this slot.');
        }
        $joints = $this->remplacements->request($place);
        if (0 === $joints) {
            throw new Conflict('No request sent: the date has passed, or nobody available could be reached.');
        }

        return new JsonResponse(['data' => ['people_reached' => $joints, 'assignment' => Output::assignment($place)]], Response::HTTP_ACCEPTED);
    }

    /**
     * Edits a record (super admins): only the fields sent change.
     * first_name, last_name, phone, whatsapp_consent, email, channel,
     * roles (ids), venue_id (null: default venue), address
     * {street, postcode, town}. The admin group is not changed here.
     */
    #[Route('/people/{id}', name: 'api_update_person', requirements: ['id' => '\d+'], methods: ['PATCH'])]
    public function updatePerson(int $id, Request $request): JsonResponse
    {
        $this->requireWrite($request);
        $this->denyAccessUnlessGranted('ROLE_SUPER_ADMIN');
        $personne = $this->em->find(\App\Entity\Person::class, $id) ?? throw new NotFoundHttpException('Not found.');
        $corps = $this->body($request);
        $connus = ['first_name', 'last_name', 'phone', 'whatsapp_consent', 'email', 'channel', 'roles', 'venue_id', 'address'];
        if ([] !== $inconnus = array_diff(array_keys($corps), $connus)) {
            throw new InvalidInput(array_fill_keys($inconnus, 'Unknown field, or one the API cannot change.'));
        }
        $erreurs = [];
        $texte = function (string $champ, int $max) use ($corps, &$erreurs): ?string {
            if (!\array_key_exists($champ, $corps)) {
                return null;
            }
            if (!\is_string($corps[$champ]) && null !== $corps[$champ]) {
                $erreurs[$champ] = 'A text is expected.';

                return null;
            }
            $valeur = trim((string) preg_replace('/\s+/u', ' ', (string) $corps[$champ]));
            if (mb_strlen($valeur) > $max) {
                $erreurs[$champ] = sprintf('At most %d characters.', $max);
            }

            return $valeur;
        };

        $prenom = $texte('first_name', 100) ?? $personne->getEnteredFirstName();
        $famille = $texte('last_name', 100) ?? $personne->getLastName();
        if (\array_key_exists('first_name', $corps) || \array_key_exists('last_name', $corps)) {
            if ('' === (string) $prenom) {
                $erreurs['first_name'] = 'The first name is required.';
            }
            if ('' === (string) $famille) {
                $erreurs['last_name'] = 'The last name is required.';
            }
        }
        $telephone = $personne->getPhone();
        if (null !== $saisi = $texte('phone', 30)) {
            $telephone = '' === $saisi ? null : Phone::normalize($saisi);
            if ('' !== $saisi && null === $telephone) {
                $erreurs['phone'] = 'This phone number is not valid.';
            }
        }
        $email = $personne->getEmail();
        if (null !== $saisi = $texte('email', 180)) {
            $email = '' === $saisi ? null : mb_strtolower($saisi);
            if (null !== $email && false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
                $erreurs['email'] = 'This e-mail address is not valid.';
            } elseif (null !== $email && null !== ($autre = $this->personnes->findOneBy(['email' => $email])) && $autre !== $personne) {
                $erreurs['email'] = sprintf('This e-mail address already belongs to %s.', $autre->getFullName());
            } elseif (null === $email && $personne->isAdmin()) {
                $erreurs['email'] = 'A coordinator keeps their e-mail address: it is used to log in.';
            }
        }
        $canal = $personne->getChannel();
        if (\array_key_exists('channel', $corps)) {
            $canal = (string) $corps['channel'];
            if (!isset(\App\Entity\Person::CHANNELS[$canal])) {
                $erreurs['channel'] = 'Unknown channel: '.implode(', ', array_keys(\App\Entity\Person::CHANNELS)).'.';
            }
        }
        if (\App\Entity\Person::CHANNEL_EMAIL === $canal && null === $email) {
            $erreurs['channel'] = 'An e-mail address is needed to receive messages by e-mail.';
        }
        $accord = \array_key_exists('whatsapp_consent', $corps) ? $corps['whatsapp_consent'] : null;
        if (null !== $accord && !\is_bool($accord)) {
            $erreurs['whatsapp_consent'] = 'true or false.';
        }
        $roles = null;
        if (\array_key_exists('roles', $corps)) {
            $ids = $corps['roles'];
            if (!\is_array($ids) || [] !== array_filter($ids, fn ($i) => !\is_int($i))) {
                $erreurs['roles'] = 'A list of role ids is expected.';
            } else {
                $roles = [] === $ids ? [] : $this->em->getRepository(Role::class)->findBy(['id' => $ids]);
                if (\count($roles) !== \count(array_unique($ids))) {
                    $erreurs['roles'] = 'One of these roles does not exist.';
                }
            }
        }
        $lieu = $personne->getVenue();
        if (\array_key_exists('venue_id', $corps)) {
            $lieu = null === $corps['venue_id'] ? null : (\is_int($corps['venue_id']) ? $this->em->find(\App\Entity\Venue::class, $corps['venue_id']) : null);
            if (null !== $corps['venue_id'] && null === $lieu) {
                $erreurs['venue_id'] = 'This venue does not exist.';
            }
        }
        $adresse = null;
        if (\array_key_exists('address', $corps)) {
            $saisie = \is_array($corps['address']) ? $corps['address'] : null;
            if (null === $saisie || [] !== array_diff(array_keys($saisie), ['street', 'postcode', 'town'])) {
                $erreurs['address'] = 'An object {street, postcode, town} is expected.';
            } else {
                // Locator reads the page form's keys.
                $saisie += ['street' => '', 'postcode' => '', 'town' => ''];
                $adresse = array_map(fn ($v) => trim((string) $v), ['rue' => $saisie['street'], 'code_postal' => $saisie['postcode'], 'commune' => $saisie['town']]);
                $probleme = $this->localisation->complete($adresse);
                if (null !== $message = $probleme['message'] ?? Locator::error($adresse)) {
                    $erreurs['address'] = Translatable::inEnglish($message);
                }
            }
        }
        $nom = $personne->getName();
        if ([] === $erreurs && null !== $prenom && null !== $famille && '' !== $prenom && '' !== $famille) {
            $nom = $this->nomDuPlanning->for($prenom, $famille, $personne);
            if (null !== $refus = $this->personnes->refusDuNom($nom, $personne)) {
                $erreurs['first_name'] = $refus;
            }
        }
        if ([] !== $erreurs) {
            throw new InvalidInput($erreurs);
        }

        if ($nom !== $personne->getName()) {
            $personne->rename($nom);
        }
        if (null !== $prenom && null !== $famille && '' !== $prenom && '' !== $famille) {
            $personne->identify($prenom, $famille);
        }
        if ($telephone !== $personne->getPhone()) {
            // A new number needs a new consent, unless it is given with it.
            $personne->setPhone($telephone);
            $personne->giveWhatsappConsent(true === $accord);
        } elseif (null !== $accord) {
            $personne->giveWhatsappConsent($accord);
        }
        $personne->setEmail($email);
        $personne->chooseChannel($canal);
        if (null !== $roles) {
            $personne->setRoles($roles);
        }
        $personne->setVenue(null === $lieu || $lieu->isDefault() ? null : $lieu);
        if (null !== $adresse) {
            $this->localisation->locate($personne, $adresse);
        }
        $this->em->flush();

        return new JsonResponse(['data' => Output::person($personne, ['contact', 'address'])]);
    }

    private function requireWrite(Request $request): void
    {
        if (true !== $request->attributes->get(TokenAuthenticator::WRITE)) {
            throw new AccessDeniedHttpException('This token is read only: create a token with the write right.');
        }
    }

    /** The JSON body, and the write right (checked first). @return array<string, mixed> */
    private function body(Request $request): array
    {
        $this->requireWrite($request);
        if ('' === $request->getContent()) {
            return [];
        }
        try {
            $corps = json_decode($request->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('The request body is not valid JSON.');
        }
        if (!\is_array($corps) || array_is_list($corps) && [] !== $corps) {
            throw new BadRequestHttpException('The request body is a JSON object.');
        }

        return $corps;
    }

    /** A slot of the schedule, within the token's scope, that is not a note. */
    private function slot(int $id): \App\Entity\Assignment
    {
        $place = $this->em->find(\App\Entity\Assignment::class, $id) ?? throw new NotFoundHttpException('Not found.');
        if (!$this->perimetre->covers($place->getDuty())) {
            throw $this->createAccessDeniedException();
        }
        if ($place->isNote()) {
            throw new Conflict('This cell holds a note from the Google Sheet, not a person: correct it in the Sheet.');
        }

        return $place;
    }

    /** @param array<string, mixed> $corps */
    private function duty(array $corps): \App\Entity\Duty
    {
        if (!\is_int($corps['duty_id'] ?? null)) {
            throw InvalidInput::field('duty_id', 'The duty’s id (a number) is required.');
        }
        $poste = $this->em->find(\App\Entity\Duty::class, $corps['duty_id']) ?? throw InvalidInput::field('duty_id', 'This duty does not exist.');
        if (!$this->perimetre->covers($poste)) {
            throw $this->createAccessDeniedException();
        }

        return $poste;
    }

    /** @param array<string, mixed> $corps */
    private function personFromBody(array $corps, string $champ): \App\Entity\Person
    {
        if (!\is_int($corps[$champ] ?? null)) {
            throw InvalidInput::field($champ, 'The person’s id (a number) is required.');
        }

        return $this->em->find(\App\Entity\Person::class, $corps[$champ]) ?? throw InvalidInput::field($champ, 'This person does not exist.');
    }

    /** @param array<string, mixed> $corps */
    private function date(array $corps, string $champ): string
    {
        $valeur = $corps[$champ] ?? null;
        $date = \is_string($valeur) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $valeur) : false;
        if (false === $date || $date->format('Y-m-d') !== $valeur) {
            throw InvalidInput::field($champ, 'A YYYY-MM-DD date is expected.');
        }

        return $valeur;
    }

    /** @param array<string, mixed> $corps */
    private function statusFromBody(array $corps, ?Status $parDefaut = null): ?Status
    {
        if (!\array_key_exists('status', $corps)) {
            return $parDefaut;
        }

        return Output::STATUSES[(string) $corps['status']] ?? throw InvalidInput::field('status', 'planned, confirmed or refused.');
    }
}
