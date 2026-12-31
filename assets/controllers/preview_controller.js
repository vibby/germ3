import { Controller } from '@hotwired/stimulus';

/* Aperçus du message pendant la saisie, un par canal : {{1}}, {{2}}… remplacés par l'exemple. */
export default class extends Controller {
    static targets = ['text', 'preview'];
    static values = { example: Array };

    update() {
        const texte = this.textTarget.value.replace(/\{\{(\d+)\}\}/g, (tout, n) => this.exampleValue[n - 1] ?? tout);
        this.previewTargets.forEach((apercu) => { apercu.textContent = texte; });
    }
}
