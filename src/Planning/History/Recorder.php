<?php

namespace App\Planning\History;

use App\Entity\Assignment;
use App\Entity\ScheduleChange;
use App\Planning\Status;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Writes a ScheduleChange for each slot whose person or answer changes, in
 * the same flush. Not recorded: the slots read at the first import of a
 * quarter or a position (the Sheet as it was), and notes ("Baptême").
 */
#[AsDoctrineListener(event: Events::onFlush)]
final class Recorder
{
    public function __construct(private readonly ChangeContext $context)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $em = $args->getObjectManager();
        $unit = $em->getUnitOfWork();
        $changes = [];
        foreach ($unit->getScheduledEntityInsertions() as $slot) {
            if ($slot instanceof Assignment && !$slot->wasImported() && !$slot->isNote() && '' !== trim($slot->getNameInSheet())) {
                $changes[] = $this->change($slot, '', null, $slot->getNameInSheet(), $slot->getStatus());
            }
        }
        foreach ($unit->getScheduledEntityUpdates() as $slot) {
            if (!$slot instanceof Assignment || $slot->wasImported() || $slot->isNote()) {
                continue;
            }
            $set = $unit->getEntityChangeSet($slot);
            $name = isset($set['nameInSheet']) ? $set['nameInSheet'][0] : $slot->getNameInSheet();
            $status = isset($set['status']) ? $set['status'][0] : $slot->getStatus();
            // The value read from the database can still be its text.
            $status = \is_string($status) ? Status::from($status) : $status;
            $wasNote = isset($set['note']) && true === $set['note'][0];
            \assert(\is_string($name) && $status instanceof Status);
            if ($name !== $slot->getNameInSheet() || $status !== $slot->getStatus()) {
                $changes[] = $wasNote
                    ? $this->change($slot, '', null, $slot->getNameInSheet(), $slot->getStatus())
                    : $this->change($slot, $name, $status, $slot->getNameInSheet(), $slot->getStatus());
            }
        }
        // A slot is removed when its name is erased from the Sheet.
        foreach ($unit->getScheduledEntityDeletions() as $slot) {
            if ($slot instanceof Assignment && !$slot->isNote() && '' !== trim($slot->getNameInSheet())) {
                $changes[] = new ScheduleChange($slot, $slot->getNameInSheet(), $slot->getStatus(), '', Status::Planned, Channel::Sheet, null);
            }
        }
        if ([] === $changes) {
            return;
        }
        $metadata = $em->getClassMetadata(ScheduleChange::class);
        foreach ($changes as $change) {
            $em->persist($change);
            $unit->computeChangeSet($metadata, $change);
        }
    }

    private function change(Assignment $slot, string $before, ?Status $statusBefore, string $after, Status $statusAfter): ScheduleChange
    {
        [$channel, $actor] = match (true) {
            // A new name read from the Sheet, even during a replacement that found the cell changed
            // (a sync changes names only: an answer is never the Sheet's).
            $before !== $after && Assignment::BY_SHEET === $slot->getModifiedBy() => [Channel::Sheet, null],
            null !== ($declared = $this->context->declared()) => $declared,
            null !== ($coordinator = $this->context->coordinator()) => $coordinator,
            // Without anyone logged in, only the answer changed: the volunteer replied.
            $before === $after => [Channel::Reply, $slot->getPerson()?->getName() ?? $after],
            default => [Channel::Automatic, null],
        };

        return new ScheduleChange($slot, $before, $statusBefore, $after, $statusAfter, $channel, $actor);
    }
}
