import { Controller } from '@hotwired/stimulus';

/*
 * Bascule clair / sombre. Le cookie germ_theme ne garde qu'un choix contraire à la préférence
 * du navigateur : revenir au mode que préfère le navigateur efface le cookie, et la page suit
 * de nouveau le système.
 */
export default class extends Controller {
    static targets = ['bouton'];

    connect() {
        this.media = window.matchMedia('(prefers-color-scheme: dark)');
        this.suivre = () => this.afficher();
        this.media.addEventListener('change', this.suivre);
        this.afficher();
    }

    disconnect() {
        this.media.removeEventListener('change', this.suivre);
    }

    basculer() {
        const sombre = !document.body.classList.contains('u-theme--dark');
        if (sombre === this.media.matches) {
            document.cookie = 'germ_theme=; path=/; max-age=0; SameSite=Lax';
        } else {
            document.cookie = `germ_theme=${sombre ? 'dark' : 'light'}; path=/; max-age=31536000; SameSite=Lax`;
        }
        document.body.classList.toggle('u-theme--dark', sombre);
        this.afficher();
    }

    afficher() {
        const sombre = document.body.classList.contains('u-theme--dark');
        this.boutonTarget.setAttribute('aria-pressed', sombre ? 'true' : 'false');
    }
}
