<?php

namespace App\Controller\Api;

use App\Api\InvalidInput;
use App\Api\Output;
use App\Entity\Role;
use App\Language\Translatable;
use App\Map\Locator;
use App\People\ScheduleName;
use App\Planning\Phone;
use App\Support\Values;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/** People: the token holder (me), and the records, for super admins (read, and edit with a write token). */
#[Route('/api/v1')]
final class PersonController extends ApiController
{
    private const PER_PAGE = 50;

    public function __construct(
        private readonly \App\Repository\PersonRepository $people,
        private readonly ScheduleName $scheduleName,
        private readonly Locator $locator,
    ) {
    }

    #[Route('/me', name: 'api_me', methods: ['GET'])]
    public function me(): JsonResponse
    {
        $person = $this->owner();

        return self::data([
            'id' => $person->getId(),
            'full_name' => $person->getFullName(),
            'super_admin' => $this->scope->isSuperAdmin(),
            'department' => Output::department($person->getDepartment()),
        ]);
    }

    /**
     * Super admins only. Filters: name, role; page (50 per page).
     * Phone, e-mail and address only on request: fields=contact,address.
     */
    #[Route('/people', name: 'api_people', methods: ['GET'])]
    public function people(Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_SUPER_ADMIN');
        $page = $this->integer($request, 'page') ?? 1;
        if ($page < 1) {
            throw new BadRequestHttpException('"page" starts at 1.');
        }
        $result = $this->people->search((string) $request->query->get('name', ''), $this->integer($request, 'role'), $page, self::PER_PAGE);
        $fields = $this->fields($request);

        return new JsonResponse([
            'data' => array_map(fn (\App\Entity\Person $p) => Output::person($p, $fields), $result['people']),
            'pagination' => ['page' => $page, 'per_page' => self::PER_PAGE, 'total' => $result['total'], 'pages' => max(1, (int) ceil($result['total'] / self::PER_PAGE))],
        ]);
    }

    #[Route('/people/{id}', name: 'api_person', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function person(int $id, Request $request): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_SUPER_ADMIN');

        return self::data(Output::person($this->find(\App\Entity\Person::class, $id), $this->fields($request)));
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
            $channel = Values::string($body, 'channel');
            if (!isset(\App\Entity\Person::CHANNELS[$channel])) {
                $errors['channel'] = 'Unknown channel: '.implode(', ', array_keys(\App\Entity\Person::CHANNELS)).'.';
            }
        }
        if (\App\Entity\Person::CHANNEL_EMAIL === $channel && null === $email) {
            $errors['channel'] = 'An e-mail address is needed to receive messages by e-mail.';
        }
        $consent = $body['whatsapp_consent'] ?? null;
        if (null !== $consent && !\is_bool($consent)) {
            $errors['whatsapp_consent'] = 'true or false.';
        }
        $roles = null;
        if (\array_key_exists('roles', $body)) {
            $ids = $body['roles'];
            if (!\is_array($ids) || [] !== array_filter($ids, fn ($i) => !\is_int($i))) {
                $errors['roles'] = 'A list of role ids is expected.';
            } else {
                $ids = Values::strings($ids);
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
                $address = ['street' => trim(Values::string($input, 'street')), 'postcode' => trim(Values::string($input, 'postcode')), 'town' => trim(Values::string($input, 'town'))];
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
        } elseif (\is_bool($consent)) {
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
}
