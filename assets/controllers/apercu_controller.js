import { Controller } from '@hotwired/stimulus';

/* Aperçus du message pendant la saisie, un par canal : {{1}}, {{2}}… remplacés par l'exemple. */
export default class extends Controller {
    static targets = ['texte', 'apercu'];
    static values = { exemple: Array };

    maj() {
        const texte = this.texteTarget.value.replace(/\{\{(\d+)\}\}/g, (tout, n) => this.exempleValue[n - 1] ?? tout);
        this.apercuTargets.forEach((apercu) => { apercu.textContent = texte; });
    }
}
