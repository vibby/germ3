import { Controller } from '@hotwired/stimulus';

/* Aperçu du message pendant la saisie : {{1}}, {{2}}… remplacés par l'exemple. */
export default class extends Controller {
    static targets = ['texte', 'apercu'];
    static values = { exemple: Array };

    maj() {
        this.apercuTarget.textContent = this.texteTarget.value.replace(/\{\{(\d)\}\}/g, (tout, n) => this.exempleValue[n - 1] ?? tout);
    }
}
