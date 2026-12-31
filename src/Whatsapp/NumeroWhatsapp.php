<?php

namespace App\Whatsapp;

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
            'APPROVED' => 'approuvé',
            'AVAILABLE_WITHOUT_REVIEW' => 'utilisable sans examen',
            'PENDING_REVIEW' => 'en cours d’examen par Meta',
            'DECLINED' => 'refusé par Meta',
            'EXPIRED' => 'expiré : à soumettre de nouveau',
            'NON_EXISTS' => 'aucun nom encore approuvé pour ce numéro',
            'NONE', null, '' => 'jamais soumis à Meta',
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

    /** Une phrase pour le responsable. */
    public function resume(): string
    {
        if ($this->nomApprouveEnAttente()) {
            return sprintf(
                'Numéro %s : Meta a approuvé le nom « %s », mais ne l’a pas encore appliqué au numéro. En attendant, WhatsApp peut encore refuser les messages (code 131037). Revérifiez plus tard ; si rien ne change, voyez l’état du numéro dans WhatsApp Manager › Numéros de téléphone.',
                $this->numero,
                $this->nom,
            );
        }
        $phrase = sprintf('Numéro %s, nom affiché « %s » : %s.', $this->numero, $this->nom, self::lisible($this->statutNom));
        if (null !== $this->statutNouveauNom && !\in_array(strtoupper($this->statutNouveauNom), ['NONE', 'NON_EXISTS'], true)) {
            $phrase .= sprintf(' Changement de nom demandé : %s.', self::lisible($this->statutNouveauNom));
        }
        if (!$this->peutEnvoyer()) {
            $phrase .= ' Tant que le nom n’est pas approuvé, WhatsApp refuse les messages (code 131037).';
        }

        return $phrase;
    }
}
