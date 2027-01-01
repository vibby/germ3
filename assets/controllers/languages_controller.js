import { Controller } from '@hotwired/stimulus';

/*
 * ALPS's "Language" submenu: ALPS opens it on hover; this controller also opens it on click and with the keyboard
 * (ALPS's this-is-active class), and closes it with Escape or a click elsewhere.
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
