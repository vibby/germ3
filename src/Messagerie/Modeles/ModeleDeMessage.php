<?php

namespace App\Messagerie\Modeles;

/**
 * Un message que l'assistant envoie : un seul texte, le même sur tous les
 * canaux. {{1}}, {{2}}… y sont remplacés au moment de l'envoi.
 */
final class ModeleDeMessage
{
    /**
     * @param list<string>  $variables ce que contient {{1}}, {{2}}…, dans l'ordre
     * @param list<string>  $exemple   une valeur d'exemple pour chacune
     * @param list<string>  $boutons   les réponses proposées ; germ les comprend, elles ne se changent pas ici
     * @param bool          $lien      un bouton ouvre la page des disponibilités
     * @param ?string       $nomWhatsapp le modèle chez Meta ; null : texte libre, sans approbation
     * @param ?list<string> $canaux    les canaux qui l'envoient ; null : tous
     * @param list<string>  $suite     lignes ajoutées après le texte (liens personnels), pour l'aperçu
     */
    public function __construct(
        public readonly string $code,
        public readonly string $titre,
        public readonly string $quand,
        public readonly string $explication,
        public readonly string $defaut,
        public readonly array $variables,
        public readonly array $exemple,
        public readonly array $boutons,
        public readonly bool $lien,
        public readonly ?string $nomWhatsapp,
        public readonly string $objet,
        public readonly ?array $canaux = null,
        public readonly array $suite = [],
    ) {
    }

    public function estEnvoyePar(string $canal): bool
    {
        return null === $this->canaux || \in_array($canal, $this->canaux, true);
    }

    /** @param list<string> $valeurs */
    public function remplir(string $texte, array $valeurs): string
    {
        $remplacements = [];
        foreach (array_values($valeurs) as $i => $valeur) {
            $remplacements['{{'.($i + 1).'}}'] = $valeur;
        }

        return strtr($texte, $remplacements);
    }

    /** « {{1}} le prénom, {{2}} la date » */
    public function aideDesVariables(): string
    {
        $morceaux = [];
        foreach ($this->variables as $i => $libelle) {
            $morceaux[] = sprintf('{{%d}} %s', $i + 1, $libelle);
        }

        return implode(', ', $morceaux);
    }
}
