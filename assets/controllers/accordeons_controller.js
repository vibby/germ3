import { Controller } from '@hotwired/stimulus';
import { texte } from '../textes.js';

/* Un bouton « Tout déplier / Tout replier » pour une liste de <details>. */
export default class extends Controller {
    static targets = ['bouton', 'partie'];

    connect() {
        this.boutonTarget.hidden = false;
        this.partieTargets.forEach((d) => d.addEventListener('toggle', () => this.maj()));
        this.maj();
    }

    basculer() {
        const ouvrir = !this.toutOuvert();
        this.partieTargets.forEach((d) => { d.open = ouvrir; });
        this.maj();
    }

    toutOuvert() {
        return this.partieTargets.every((d) => d.open);
    }

    maj() {
        this.boutonTarget.textContent = this.toutOuvert() ? texte('Tout replier') : texte('Tout déplier');
    }
}
