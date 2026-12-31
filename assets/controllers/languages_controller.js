import { Controller } from '@hotwired/stimulus';

/*
 * Sous-menu « Langue » d'ALPS : ALPS l'ouvre au survol ; ce contrôleur l'ouvre aussi au clic et au clavier
 * (classe this-is-active d'ALPS), et le ferme avec Échap ou un clic ailleurs.
 */
export default class extends Controller {
    static targets = ['entry', 'button'];

    toggle() {
        this.open(!this.entryTarget.classList.contains('this-is-active'));
    }

    close() {
        if (this.entryTarget.classList.contains('this-is-active')) {
            this.open(false);
            this.buttonTarget.focus();
        }
    }

    outside(evenement) {
        if (!this.element.contains(evenement.target)) {
            this.open(false);
        }
    }

    open(ouvert) {
        this.entryTarget.classList.toggle('this-is-active', ouvert);
        this.buttonTarget.setAttribute('aria-expanded', ouvert ? 'true' : 'false');
    }
}
