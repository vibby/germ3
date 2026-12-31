import { Controller } from '@hotwired/stimulus';
import { trans } from '../translations.js';

/* Un bouton « Tout déplier / Tout replier » pour une liste de <details>. */
export default class extends Controller {
    static targets = ['button', 'item'];

    connect() {
        this.buttonTarget.hidden = false;
        this.itemTargets.forEach((d) => d.addEventListener('toggle', () => this.update()));
        this.update();
    }

    toggle() {
        const ouvrir = !this.allOpen();
        this.itemTargets.forEach((d) => { d.open = ouvrir; });
        this.update();
    }

    allOpen() {
        return this.itemTargets.every((d) => d.open);
    }

    update() {
        this.buttonTarget.textContent = this.allOpen() ? trans('Collapse all') : trans('Expand all');
    }
}
