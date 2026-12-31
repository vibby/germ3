import { Controller } from '@hotwired/stimulus';

/*
 * Tiroir de navigation d'ALPS (c-drawer) : le bouton « Menu » l'ouvre, la croix ou Échap le ferment.
 * Ouvert, il prend le focus et le rend au bouton à la fermeture ; la page derrière ne défile plus (menu-is-active d'ALPS).
 * Sans JavaScript, le tiroir reste fermé et le menu de l'en-tête reste affiché (classe g-js absente).
 */
export default class extends Controller {
    static targets = ['bouton', 'tiroir'];

    connect() {
        this.element.classList.add('g-js');
    }

    ouvrir() {
        if (!this.hasTiroirTarget) {
            return;
        }
        this.basculer(true);
        const premier = this.tiroirTarget.querySelector('.c-drawer__nav a');
        if (premier) {
            setTimeout(() => premier.focus(), 50);
        }
    }

    fermer() {
        if (!this.hasTiroirTarget || !this.tiroirTarget.classList.contains('this-is-active')) {
            return;
        }
        this.basculer(false);
        if (this.hasBoutonTarget) {
            this.boutonTarget.focus();
        }
    }

    basculer(ouvert) {
        this.tiroirTarget.classList.toggle('this-is-active', ouvert);
        this.tiroirTarget.toggleAttribute('inert', !ouvert);
        this.tiroirTarget.setAttribute('aria-hidden', ouvert ? 'false' : 'true');
        this.element.classList.toggle('menu-is-active', ouvert);
        if (this.hasBoutonTarget) {
            this.boutonTarget.setAttribute('aria-expanded', ouvert ? 'true' : 'false');
        }
    }
}
