<?php

namespace App\Planning\History;

use App\Security\AdminUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Who changes the schedule, and where. What a volunteer does (a replacement,
 * a swap) says so around its change; otherwise it is the coordinator logged
 * in, on the schedule or through the API, and without one, germ itself.
 */
final class ChangeContext
{
    /** @var list<array{Channel, ?string}> */
    private array $stack = [];

    public function __construct(private readonly Security $security, private readonly RequestStack $requests)
    {
    }

    /**
     * @template T
     *
     * @param callable(): T $change
     *
     * @return T
     */
    public function during(Channel $channel, ?string $actor, callable $change): mixed
    {
        $this->stack[] = [$channel, $actor];
        try {
            return $change();
        } finally {
            array_pop($this->stack);
        }
    }

    /** @return array{Channel, ?string}|null what the code around the change said, if it did */
    public function declared(): ?array
    {
        return [] === $this->stack ? null : $this->stack[array_key_last($this->stack)];
    }

    /**
     * The coordinator logged in and where they are, on the pages behind the
     * login and the API only: a volunteer's link or a webhook opened in the
     * same browser is the volunteer's doing.
     *
     * @return array{Channel, ?string}|null
     */
    public function coordinator(): ?array
    {
        $user = $this->security->getUser();
        $controller = $this->requests->getMainRequest()?->attributes->get('_controller');
        if (null === $user || !\is_string($controller)) {
            return null;
        }
        $name = $user instanceof AdminUser ? $user->getName() : $user->getUserIdentifier();

        return match (true) {
            str_starts_with($controller, 'App\\Controller\\Admin\\') => [Channel::Schedule, $name],
            str_starts_with($controller, 'App\\Controller\\Api\\') => [Channel::Api, $name],
            default => null,
        };
    }
}
