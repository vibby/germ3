import { Controller } from '@hotwired/stimulus';
import { trans } from '../translations.js';

/* An "Expand all / Collapse all" button for a list of <details>. */
export default class extends Controller {
    static targets = ['button', 'item'];

    connect() {
        this.buttonTarget.hidden = false;
        this.itemTargets.forEach((d) => d.addEventListener('toggle', () => this.update()));
        this.update();
    }

    toggle() {
        const openAll = !this.allOpen();
        this.itemTargets.forEach((d) => { d.open = openAll; });
        this.update();
    }

    allOpen() {
        return this.itemTargets.every((d) => d.open);
    }

    update() {
        this.buttonTarget.textContent = this.allOpen() ? trans('Collapse all') : trans('Expand all');
    }
}
