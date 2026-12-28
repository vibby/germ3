import { Controller } from '@hotwired/stimulus';

/*
 * Téléphone : le menu principal s'ouvre par le bouton « Menu ».
 * Sans JavaScript, il reste affiché (classe g-js absente).
 */
export default class extends Controller {
    static targets = ['bouton'];

    connect() {
        this.element.classList.add('g-js');
    }

    basculer() {
        const ouvert = this.element.classList.toggle('is-menu-ouvert');
        this.boutonTarget.setAttribute('aria-expanded', ouvert ? 'true' : 'false');
        this.boutonTarget.textContent = ouvert ? 'Fermer' : 'Menu';
    }
}
