<?php

namespace App\Whatsapp;

use App\Langue\Phrases;

use function Symfony\Component\Translation\t;

/** Le numéro d'envoi tel que Meta le connaît, avec l'état de son nom affiché. */
final class NumeroWhatsapp
{
    public function __construct(
        public readonly string $numero,
        public readonly string $nom,
        /** APPROVED, PENDING_REVIEW, DECLINED, EXPIRED, AVAILABLE_WITHOUT_REVIEW, NON_EXISTS, NONE (Meta l'écrit parfois en minuscules) */
        public readonly string $statutNom,
        /** L'état d'un changement de nom demandé, ou null s'il n'y en a pas. */
        public readonly ?string $statutNouveauNom = null,
        public readonly ?string $qualite = null,
    ) {
    }

    /** Meta laisse envoyer des messages depuis ce numéro. */
    public function peutEnvoyer(): bool
    {
        return \in_array(strtoupper($this->statutNom), ['APPROVED', 'AVAILABLE_WITHOUT_REVIEW'], true);
    }

    public static function lisible(?string $statut): string
    {
        return match (null === $statut ? null : strtoupper($statut)) {
            'APPROVED' => 'approved',
            'AVAILABLE_WITHOUT_REVIEW' => 'usable without review',
            'PENDING_REVIEW' => 'under review by Meta',
            'DECLINED' => 'refused by Meta',
            'EXPIRED' => 'expired: submit again',
            'NON_EXISTS' => 'no name approved yet for this number',
            'NONE', null, '' => 'never submitted to Meta',
            default => mb_strtolower($statut),
        };
    }

    /**
     * Le nouveau nom est approuvé, mais Meta ne l'a pas encore appliqué au
     * numéro (name_status reste NON_EXISTS, new_name_status vaut APPROVED).
     */
    public function nomApprouveEnAttente(): bool
    {
        return !$this->peutEnvoyer() && null !== $this->statutNouveauNom && 'APPROVED' === strtoupper($this->statutNouveauNom);
    }

    /** Une phrase pour le responsable, traduite à l'affichage (enFrancais() pour la lire en PHP). */
    public function resume(): Phrases
    {
        if ($this->nomApprouveEnAttente()) {
            return new Phrases(t(
                'Number %numero%: Meta has approved the name “%nom%”, but has not applied it to the number yet. Meanwhile, WhatsApp may still refuse messages (code 131037). Check again later; if nothing changes, see the number’s status in WhatsApp Manager › Phone numbers.',
                ['%numero%' => $this->numero, '%nom%' => $this->nom],
            ));
        }

        return new Phrases(
            t('Number %numero%, display name “%nom%”: %etat%.', ['%numero%' => $this->numero, '%nom%' => $this->nom, '%etat%' => t(self::lisible($this->statutNom))]),
            null !== $this->statutNouveauNom && !\in_array(strtoupper($this->statutNouveauNom), ['NONE', 'NON_EXISTS'], true)
                ? t('Name change requested: %etat%.', ['%etat%' => t(self::lisible($this->statutNouveauNom))]) : null,
            $this->peutEnvoyer() ? null : 'Until the name is approved, WhatsApp refuses messages (code 131037).',
        );
    }
}
