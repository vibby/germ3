import { Controller } from '@hotwired/stimulus';

/* Previews of the message while it is typed, one per channel: {{1}}, {{2}}… replaced by the example. */
export default class extends Controller {
    static targets = ['text', 'preview'];
    static values = { example: Array };

    update() {
        const texte = this.textTarget.value.replace(/\{\{(\d+)\}\}/g, (tout, n) => this.exampleValue[n - 1] ?? tout);
        this.previewTargets.forEach((apercu) => { apercu.textContent = texte; });
    }
}
