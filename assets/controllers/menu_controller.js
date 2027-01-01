import { Controller } from '@hotwired/stimulus';

/*
 * ALPS's navigation drawer (c-drawer): the "Menu" button opens it, the cross or Escape closes it.
 * When open, it takes the focus and gives it back to the button on closing; the page behind no longer scrolls (ALPS's menu-is-active).
 * Without JavaScript, the drawer stays closed and the header's menu stays shown (g-js class missing).
 */
export default class extends Controller {
    static targets = ['button', 'drawer'];

    connect() {
        this.element.classList.add('g-js');
    }

    open() {
        if (!this.hasDrawerTarget) {
            return;
        }
        this.toggle(true);
        const firstLink = this.drawerTarget.querySelector('.c-drawer__nav a');
        if (firstLink) {
            setTimeout(() => firstLink.focus(), 50);
        }
    }

    close() {
        if (!this.hasDrawerTarget || !this.drawerTarget.classList.contains('this-is-active')) {
            return;
        }
        this.toggle(false);
        if (this.hasButtonTarget) {
            this.buttonTarget.focus();
        }
    }

    toggle(ouvert) {
        this.drawerTarget.classList.toggle('this-is-active', ouvert);
        this.drawerTarget.toggleAttribute('inert', !ouvert);
        this.drawerTarget.setAttribute('aria-hidden', ouvert ? 'false' : 'true');
        this.element.classList.toggle('menu-is-active', ouvert);
        if (this.hasButtonTarget) {
            this.buttonTarget.setAttribute('aria-expanded', ouvert ? 'true' : 'false');
        }
    }
}
