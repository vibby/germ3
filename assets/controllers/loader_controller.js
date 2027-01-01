import { Controller } from '@hotwired/stimulus';

/*
 * Loads a piece of page afterwards (for instance the state of a template at
 * Meta, slow to answer): <p data-controller="loader" data-loader-url-value="…">.
 */
export default class extends Controller {
    static values = { url: String };

    async connect() {
        try {
            const response = await fetch(this.urlValue, { credentials: 'same-origin' });
            if (!response.ok) throw new Error();
            this.element.innerHTML = await response.text();
        } catch {
            this.element.textContent = 'État chez Meta inconnu : rechargez la page.';
        }
    }
}
