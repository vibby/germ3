import { Controller } from '@hotwired/stimulus';

/*
 * Sous-menu « Langue » d'ALPS : ALPS l'ouvre au survol ; ce contrôleur l'ouvre aussi au clic et au clavier
 * (classe this-is-active d'ALPS), et le ferme avec Échap ou un clic ailleurs.
 */
export default class extends Controller {
    static targets = ['entree', 'bouton'];

    basculer() {
        this.ouvrir(!this.entreeTarget.classList.contains('this-is-active'));
    }

    fermer() {
        if (this.entreeTarget.classList.contains('this-is-active')) {
            this.ouvrir(false);
            this.boutonTarget.focus();
        }
    }

    dehors(evenement) {
        if (!this.element.contains(evenement.target)) {
            this.ouvrir(false);
        }
    }

    ouvrir(ouvert) {
        this.entreeTarget.classList.toggle('this-is-active', ouvert);
        this.boutonTarget.setAttribute('aria-expanded', ouvert ? 'true' : 'false');
    }
}
