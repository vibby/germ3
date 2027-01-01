import { Controller } from '@hotwired/stimulus';

/*
 * Light / dark switch. The germ_theme cookie only keeps a choice contrary to the browser's
 * preference: going back to the mode the browser prefers erases the cookie, and the page
 * follows the system again.
 */
export default class extends Controller {
    static targets = ['button'];

    connect() {
        this.media = window.matchMedia('(prefers-color-scheme: dark)');
        this.follow = () => this.show();
        this.media.addEventListener('change', this.follow);
        this.show();
    }

    disconnect() {
        this.media.removeEventListener('change', this.follow);
    }

    toggle() {
        const dark = !document.body.classList.contains('u-theme--dark');
        if (dark === this.media.matches) {
            document.cookie = 'germ_theme=; path=/; max-age=0; SameSite=Lax';
        } else {
            document.cookie = `germ_theme=${dark ? 'dark' : 'light'}; path=/; max-age=31536000; SameSite=Lax`;
        }
        document.body.classList.toggle('u-theme--dark', dark);
        this.show();
    }

    show() {
        const dark = document.body.classList.contains('u-theme--dark');
        this.buttonTarget.setAttribute('aria-pressed', dark ? 'true' : 'false');
    }
}
