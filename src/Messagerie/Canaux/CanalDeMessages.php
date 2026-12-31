<?php

namespace App\Messagerie\Canaux;

use App\Messagerie\Modeles\EtatDuCanal;
use App\Messagerie\Modeles\ModeleDeMessage;
use App\Whatsapp\EnvoiRefuse;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Un moyen d'envoyer les messages du planning (WhatsApp, e-mail, Telegram…).
 *
 * Pour en ajouter un : une classe qui implémente cette interface (elle est
 * reconnue toute seule), son aperçu dans templates/parametres/messages/apercu/<code>.html.twig,
 * le canal dans Personne::CANAUX et l'envoi dans Messagerie.
 */
#[AutoconfigureTag(self::ETIQUETTE)]
interface CanalDeMessages
{
    public const ETIQUETTE = 'app.canal_de_messages';

    /** Le même code que dans Personne::CANAUX. */
    public function code(): string;

    public function libelle(): string;

    public function estConfigure(): bool;

    /** Ce que ce canal refuserait dans ce texte, ou null. Vérifié même s'il n'est pas configuré. */
    public function erreurDeTexte(ModeleDeMessage $modele, string $texte): string|TranslatableInterface|null;

    /**
     * Après l'enregistrement du texte : le rend utilisable sur ce canal.
     *
     * @return string|TranslatableInterface ce qui s'est passé, en une phrase, traduite à l'affichage
     *
     * @throws EnvoiRefuse le texte est enregistré, mais ce canal n'a pas pu le prendre
     */
    public function publier(ModeleDeMessage $modele, string $texte): string|TranslatableInterface;

    /** L'état interroge un service lent (Meta) : il est alors chargé après la page. */
    public function etatEstLent(ModeleDeMessage $modele): bool;

    public function etat(ModeleDeMessage $modele, string $texte): EtatDuCanal;
}
