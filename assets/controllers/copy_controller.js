import { Controller } from '@hotwired/stimulus';
import { trans } from '../translations.js';

/* Copies a field's text (personal link shown only once). */
export default class extends Controller {
    static targets = ['source', 'button'];

    async copy() {
        const value = this.sourceTarget.value ?? this.sourceTarget.textContent;
        try {
            await navigator.clipboard.writeText(value);
        } catch {
            this.sourceTarget.select?.();
            document.execCommand('copy');
        }
        this.buttonTarget.textContent = trans('Copied');
        setTimeout(() => { this.buttonTarget.textContent = trans('Copy'); }, 2000);
    }
}
