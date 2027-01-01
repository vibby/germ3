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
        private readonly Scope $scope,
        private readonly Synchronizer $synchronizer,
        private readonly Replies $replies,
        private readonly Replacements $replacements,
        private readonly \App\Repository\ReplacementRequestRepository $requests,
        private readonly \App\Repository\PersonRepository $people,
        private readonly ScheduleName $scheduleName,
        private readonly Locator $locator,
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
        $body = $this->body($request);
        $duty = $this->duty($body);
        $person = $this->personFromBody($body, 'person_id');
        $date = $this->date($body, 'date');
        $saturday = $duty->saturdayOf($date);
        $quarter = null;
        foreach ($this->em->getRepository(\App\Entity\Quarter::class)->findAll() as $t) {
            if (\in_array($saturday, $t->getSaturdays(), true)) {
                $quarter = $t;
            }
        }
        // The day of the duty's event: its Saturday is indeed a Saturday, of a known quarter.
        if (null === $quarter || '6' !== (new \DateTimeImmutable($saturday))->format('N')) {
            throw InvalidInput::field('date', sprintf('The duty “%s” does not take place on %s in a quarter of germ.', $duty->getLabel(), $date));
        }
        if (!$person->canHold($duty)) {
            throw InvalidInput::field('person_id', sprintf('%s does not have the role “%s” at this venue.', $person->getFullName(), $duty->getLabel()));
        }
        $result = $this->synchronizer->fill($quarter, [$date => [$duty->getId() => [$person]]]);
        if (0 === $result['ecrites']) {
            throw new Conflict('Nothing is written: no free slot left, the person is already there, or the cell was edited in the Google Sheet meanwhile.');
        }
        $assignment = $this->em->getRepository(\App\Entity\Assignment::class)->findOneBy(['quarter' => $quarter, 'date' => new \DateTimeImmutable($date), 'duty' => $duty, 'person' => $person], ['id' => 'DESC']);

        return new JsonResponse(['data' => Output::assignment($assignment)], Response::HTTP_CREATED);
    }

    /**
     * Replaces the person of a slot with another: {"person_id": 12}.
     * The status goes back to "planned", unless {"status": "confirmed"}.
     */
    #[Route('/schedule/assignments/{id}/person', name: 'api_replace', requirements: ['id' => '\d+'], methods: ['PUT'])]
    public function replace(int $id, Request $request): JsonResponse
    {
        $slot = $this->slot($id);
        $body = $this->body($request);
        $person = $this->personFromBody($body, 'person_id');
        $status = $this->statusFromBody($body, Status::Planned);
        if (Status::Refused === $status) {
            throw InvalidInput::field('status', 'A person being placed has not withdrawn: "planned" or "confirmed".');
        }
        if (!$this->synchronizer->replace($slot, $person, $status)) {
            throw new Conflict('The cell was edited in the Google Sheet meanwhile: nothing is written, the Sheet’s edit is kept (an alert reports it in germ).');
        }

        return new JsonResponse(['data' => Output::assignment($slot)]);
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
        $slot = $this->slot($id);
        $status = $this->statusFromBody($this->body($request));
        if (null === $status) {
            throw InvalidInput::field('status', 'Give "status": planned, confirmed or refused.');
        }
        if (null === $slot->getPerson()) {
            throw new Conflict('Nobody is placed here: nothing to confirm or withdraw.');
        }
        if (Status::Planned === $status) {
            $slot->setStatus($status);
        } else {
            $this->replies->apply([$slot], $status);
        }
        $this->em->flush();

        return new JsonResponse(['data' => Output::assignment($slot)]);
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
        $slot = $this->slot($id);
        if (null !== $this->requests->pendingFor($slot)) {
            throw new Conflict('A replacement request is already under way for this slot.');
        }
        $reached = $this->replacements->request($slot);
        if (0 === $reached) {
            throw new Conflict('No request sent: the date has passed, or nobody available could be reached.');
        }

        return new JsonResponse(['data' => ['people_reached' => $reached, 'assignment' => Output::assignment($slot)]], Response::HTTP_ACCEPTED);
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
        $person = $this->em->find(\App\Entity\Person::class, $id) ?? throw new NotFoundHttpException('Not found.');
        $body = $this->body($request);
        $known = ['first_name', 'last_name', 'phone', 'whatsapp_consent', 'email', 'channel', 'roles', 'venue_id', 'address'];
        if ([] !== $unknown = array_diff(array_keys($body), $known)) {
            throw new InvalidInput(array_fill_keys($unknown, 'Unknown field, or one the API cannot change.'));
        }
        $errors = [];
        $text = function (string $field, int $max) use ($body, &$errors): ?string {
            if (!\array_key_exists($field, $body)) {
                return null;
            }
            if (!\is_string($body[$field]) && null !== $body[$field]) {
                $errors[$field] = 'A text is expected.';

                return null;
            }
            $value = trim((string) preg_replace('/\s+/u', ' ', (string) $body[$field]));
            if (mb_strlen($value) > $max) {
                $errors[$field] = sprintf('At most %d characters.', $max);
            }

            return $value;
        };

        $firstName = $text('first_name', 100) ?? $person->getEnteredFirstName();
        $family = $text('last_name', 100) ?? $person->getLastName();
        if (\array_key_exists('first_name', $body) || \array_key_exists('last_name', $body)) {
            if ('' === (string) $firstName) {
                $errors['first_name'] = 'The first name is required.';
            }
            if ('' === (string) $family) {
                $errors['last_name'] = 'The last name is required.';
            }
        }
        $phone = $person->getPhone();
        if (null !== $entered = $text('phone', 30)) {
            $phone = '' === $entered ? null : Phone::normalize($entered);
            if ('' !== $entered && null === $phone) {
                $errors['phone'] = 'This phone number is not valid.';
            }
        }
        $email = $person->getEmail();
        if (null !== $entered = $text('email', 180)) {
            $email = '' === $entered ? null : mb_strtolower($entered);
            if (null !== $email && false === filter_var($email, \FILTER_VALIDATE_EMAIL)) {
                $errors['email'] = 'This e-mail address is not valid.';
            } elseif (null !== $email && null !== ($other = $this->people->findOneBy(['email' => $email])) && $other !== $person) {
                $errors['email'] = sprintf('This e-mail address already belongs to %s.', $other->getFullName());
            } elseif (null === $email && $person->isAdmin()) {
                $errors['email'] = 'A coordinator keeps their e-mail address: it is used to log in.';
            }
        }
        $channel = $person->getChannel();
        if (\array_key_exists('channel', $body)) {
            $channel = (string) $body['channel'];
            if (!isset(\App\Entity\Person::CHANNELS[$channel])) {
                $errors['channel'] = 'Unknown channel: '.implode(', ', array_keys(\App\Entity\Person::CHANNELS)).'.';
            }
        }
        if (\App\Entity\Person::CHANNEL_EMAIL === $channel && null === $email) {
            $errors['channel'] = 'An e-mail address is needed to receive messages by e-mail.';
        }
        $consent = \array_key_exists('whatsapp_consent', $body) ? $body['whatsapp_consent'] : null;
        if (null !== $consent && !\is_bool($consent)) {
            $errors['whatsapp_consent'] = 'true or false.';
        }
        $roles = null;
        if (\array_key_exists('roles', $body)) {
            $ids = $body['roles'];
            if (!\is_array($ids) || [] !== array_filter($ids, fn ($i) => !\is_int($i))) {
                $errors['roles'] = 'A list of role ids is expected.';
            } else {
                $roles = [] === $ids ? [] : $this->em->getRepository(Role::class)->findBy(['id' => $ids]);
                if (\count($roles) !== \count(array_unique($ids))) {
                    $errors['roles'] = 'One of these roles does not exist.';
                }
            }
        }
        $venue = $person->getVenue();
        if (\array_key_exists('venue_id', $body)) {
            $venue = null === $body['venue_id'] ? null : (\is_int($body['venue_id']) ? $this->em->find(\App\Entity\Venue::class, $body['venue_id']) : null);
            if (null !== $body['venue_id'] && null === $venue) {
                $errors['venue_id'] = 'This venue does not exist.';
            }
        }
        $address = null;
        if (\array_key_exists('address', $body)) {
            $input = \is_array($body['address']) ? $body['address'] : null;
            if (null === $input || [] !== array_diff(array_keys($input), ['street', 'postcode', 'town'])) {
                $errors['address'] = 'An object {street, postcode, town} is expected.';
            } else {
                // Locator reads the page form's keys.
                $input += ['street' => '', 'postcode' => '', 'town' => ''];
                $address = array_map(fn ($v) => trim((string) $v), ['rue' => $input['street'], 'code_postal' => $input['postcode'], 'commune' => $input['town']]);
                $problem = $this->locator->complete($address);
                if (null !== $message = $problem['message'] ?? Locator::error($address)) {
                    $errors['address'] = Translatable::inEnglish($message);
                }
            }
        }
        $name = $person->getName();
        if ([] === $errors && null !== $firstName && null !== $family && '' !== $firstName && '' !== $family) {
            $name = $this->scheduleName->for($firstName, $family, $person);
            if (null !== $refusal = $this->people->nameRefusalFor($name, $person)) {
                $errors['first_name'] = $refusal;
            }
        }
        if ([] !== $errors) {
            throw new InvalidInput($errors);
        }

        if ($name !== $person->getName()) {
            $person->rename($name);
        }
        if (null !== $firstName && null !== $family && '' !== $firstName && '' !== $family) {
            $person->identify($firstName, $family);
        }
        if ($phone !== $person->getPhone()) {
            // A new number needs a new consent, unless it is given with it.
            $person->setPhone($phone);
            $person->giveWhatsappConsent(true === $consent);
        } elseif (null !== $consent) {
            $person->giveWhatsappConsent($consent);
        }
        $person->setEmail($email);
        $person->chooseChannel($channel);
        if (null !== $roles) {
            $person->setRoles($roles);
        }
        $person->setVenue(null === $venue || $venue->isDefault() ? null : $venue);
        if (null !== $address) {
            $this->locator->locate($person, $address);
        }
        $this->em->flush();

        return new JsonResponse(['data' => Output::person($person, ['contact', 'address'])]);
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
            $body = json_decode($request->getContent(), true, 16, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BadRequestHttpException('The request body is not valid JSON.');
        }
        if (!\is_array($body) || array_is_list($body) && [] !== $body) {
            throw new BadRequestHttpException('The request body is a JSON object.');
        }

        return $body;
    }

    /** A slot of the schedule, within the token's scope, that is not a note. */
    private function slot(int $id): \App\Entity\Assignment
    {
        $slot = $this->em->find(\App\Entity\Assignment::class, $id) ?? throw new NotFoundHttpException('Not found.');
        if (!$this->scope->covers($slot->getDuty())) {
            throw $this->createAccessDeniedException();
        }
        if ($slot->isNote()) {
            throw new Conflict('This cell holds a note from the Google Sheet, not a person: correct it in the Sheet.');
        }

        return $slot;
    }

    /** @param array<string, mixed> $body */
    private function duty(array $body): \App\Entity\Duty
    {
        if (!\is_int($body['duty_id'] ?? null)) {
            throw InvalidInput::field('duty_id', 'The duty’s id (a number) is required.');
        }
        $duty = $this->em->find(\App\Entity\Duty::class, $body['duty_id']) ?? throw InvalidInput::field('duty_id', 'This duty does not exist.');
        if (!$this->scope->covers($duty)) {
            throw $this->createAccessDeniedException();
        }

        return $duty;
    }

    /** @param array<string, mixed> $body */
    private function personFromBody(array $body, string $field): \App\Entity\Person
    {
        if (!\is_int($body[$field] ?? null)) {
            throw InvalidInput::field($field, 'The person’s id (a number) is required.');
        }

        return $this->em->find(\App\Entity\Person::class, $body[$field]) ?? throw InvalidInput::field($field, 'This person does not exist.');
    }

    /** @param array<string, mixed> $body */
    private function date(array $body, string $field): string
    {
        $value = $body[$field] ?? null;
        $date = \is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw InvalidInput::field($field, 'A YYYY-MM-DD date is expected.');
        }

        return $value;
    }

    /** @param array<string, mixed> $body */
    private function statusFromBody(array $body, ?Status $byDefault = null): ?Status
    {
        if (!\array_key_exists('status', $body)) {
            return $byDefault;
        }

        return Output::STATUSES[(string) $body['status']] ?? throw InvalidInput::field('status', 'planned, confirmed or refused.');
    }
}
