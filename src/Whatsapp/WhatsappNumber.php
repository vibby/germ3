<?php

namespace App\Whatsapp;

use App\Language\Phrases;

use function Symfony\Component\Translation\t;

/** Le numéro d'envoi tel que Meta le connaît, avec l'état de son nom affiché. */
final class WhatsappNumber
{
    public function __construct(
        public readonly string $number,
        public readonly string $name,
        /** APPROVED, PENDING_REVIEW, DECLINED, EXPIRED, AVAILABLE_WITHOUT_REVIEW, NON_EXISTS, NONE (Meta l'écrit parfois en minuscules) */
        public readonly string $nameStatus,
        /** L'état d'un changement de nom demandé, ou null s'il n'y en a pas. */
        public readonly ?string $newNameStatus = null,
        public readonly ?string $quality = null,
    ) {
    }

    /** Meta laisse envoyer des messages depuis ce numéro. */
    public function canSend(): bool
    {
        return \in_array(strtoupper($this->nameStatus), ['APPROVED', 'AVAILABLE_WITHOUT_REVIEW'], true);
    }

    public static function readable(?string $status): string
    {
        return match (null === $status ? null : strtoupper($status)) {
            'APPROVED' => 'approved',
            'AVAILABLE_WITHOUT_REVIEW' => 'usable without review',
            'PENDING_REVIEW' => 'under review by Meta',
            'DECLINED' => 'refused by Meta',
            'EXPIRED' => 'expired: submit again',
            'NON_EXISTS' => 'no name approved yet for this number',
            'NONE', null, '' => 'never submitted to Meta',
            default => mb_strtolower($status),
        };
    }

    /**
     * Le nouveau nom est approuvé, mais Meta ne l'a pas encore appliqué au
     * numéro (name_status reste NON_EXISTS, new_name_status vaut APPROVED).
     */
    public function approvedNamePending(): bool
    {
        return !$this->canSend() && null !== $this->newNameStatus && 'APPROVED' === strtoupper($this->newNameStatus);
    }

    /** Une phrase pour le responsable, traduite à l'affichage (enFrancais() pour la lire en PHP). */
    public function summary(): Phrases
    {
        if ($this->approvedNamePending()) {
            return new Phrases(t(
                'Number %phone_number%: Meta has approved the name “%name%”, but has not applied it to the number yet. Meanwhile, WhatsApp may still refuse messages (code 131037). Check again later; if nothing changes, see the number’s status in WhatsApp Manager › Phone numbers.',
                ['%phone_number%' => $this->number, '%name%' => $this->name],
            ));
        }

        return new Phrases(
            t('Number %phone_number%, display name “%name%”: %state%.', ['%phone_number%' => $this->number, '%name%' => $this->name, '%state%' => t(self::readable($this->nameStatus))]),
            null !== $this->newNameStatus && !\in_array(strtoupper($this->newNameStatus), ['NONE', 'NON_EXISTS'], true)
                ? t('Name change requested: %state%.', ['%state%' => t(self::readable($this->newNameStatus))]) : null,
            $this->canSend() ? null : 'Until the name is approved, WhatsApp refuses messages (code 131037).',
        );
    }
}
