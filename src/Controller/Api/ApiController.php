<?php

namespace App\Controller\Api;

use App\Api\Conflict;
use App\Api\InvalidInput;
use App\Api\Output;
use App\Api\TokenAuthenticator;
use App\Planning\Status;
use App\Security\AdminUser;
use App\Security\Scope;
use App\Support\Values;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * API v1: each entity has its controller. Each response is {"data": …}, with {"pagination": …} for a
 * paged list. The rights are those of the token's holder: a department coordinator reads only their
 * department's duties and their assignments; people's records are for super admins. Writing takes a
 * token with the write right; request bodies are JSON.
 */
abstract class ApiController extends AbstractController
{
    protected EntityManagerInterface $em;
    protected Scope $scope;

    #[Required]
    public function useApiServices(EntityManagerInterface $em, Scope $scope): void
    {
        $this->em = $em;
        $this->scope = $scope;
    }

    protected static function data(mixed $data): JsonResponse
    {
        return new JsonResponse(['data' => $data]);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $className
     *
     * @return T
     */
    protected function find(string $className, int $id): object
    {
        return $this->em->find($className, $id) ?? throw new NotFoundHttpException('Not found.');
    }

    protected function owner(): \App\Entity\Person
    {
        $user = $this->getUser();

        return $user instanceof AdminUser ? $this->find(\App\Entity\Person::class, $user->getId()) : throw $this->createAccessDeniedException();
    }

    protected function integer(Request $request, string $name): ?int
    {
        $value = (string) $request->query->get($name, '');
        if ('' === $value) {
            return null;
        }
        if (!ctype_digit($value)) {
            throw new BadRequestHttpException(sprintf('"%s" must be a whole number.', $name));
        }

        return (int) $value;
    }

    protected function queryDate(Request $request, string $name): ?\DateTimeImmutable
    {
        $value = (string) $request->query->get($name, '');
        if ('' === $value) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw new BadRequestHttpException(sprintf('"%s" is a YYYY-MM-DD date.', $name));
        }

        return $date;
    }

    /** @return list<string> */
    protected function fields(Request $request): array
    {
        $fields = array_values(array_filter(array_map('trim', explode(',', (string) $request->query->get('fields', '')))));
        if ([] !== $unknown = array_diff($fields, ['contact', 'address'])) {
            throw new BadRequestHttpException(sprintf('Unknown fields: %s. Possible: contact, address.', implode(', ', $unknown)));
        }

        return $fields;
    }

    protected function requireWrite(Request $request): void
    {
        if (true !== $request->attributes->get(TokenAuthenticator::WRITE)) {
            throw new AccessDeniedHttpException('This token is read only: create a token with the write right.');
        }
    }

    /**
     * The JSON body, and the write right (checked first).
     *
     * @return array<string, mixed>
     */
    protected function body(Request $request): array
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

        return Values::map($body);
    }

    /** A slot of the schedule, within the token's scope, that is not a note. */
    protected function slot(int $id): \App\Entity\Assignment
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
    protected function dutyFromBody(array $body): \App\Entity\Duty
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
    protected function personFromBody(array $body, string $field): \App\Entity\Person
    {
        if (!\is_int($body[$field] ?? null)) {
            throw InvalidInput::field($field, 'The person’s id (a number) is required.');
        }

        return $this->em->find(\App\Entity\Person::class, $body[$field]) ?? throw InvalidInput::field($field, 'This person does not exist.');
    }

    /** @param array<string, mixed> $body */
    protected function bodyDate(array $body, string $field): string
    {
        $value = $body[$field] ?? null;
        $date = \is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw InvalidInput::field($field, 'A YYYY-MM-DD date is expected.');
        }

        return $value;
    }

    /** @param array<string, mixed> $body */
    protected function statusFromBody(array $body, ?Status $byDefault = null): ?Status
    {
        if (!\array_key_exists('status', $body)) {
            return $byDefault;
        }

        return Output::STATUSES[Values::string($body, 'status')] ?? throw InvalidInput::field('status', 'planned, confirmed or refused.');
    }
}
