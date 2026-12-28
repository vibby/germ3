import { Controller } from '@hotwired/stimulus';

/*
 * Charge un morceau de page après coup (par exemple l'état d'un modèle chez
 * Meta, lent à répondre) : <p data-controller="charger" data-charger-url-value="…">.
 */
export default class extends Controller {
    static values = { url: String };

    async connect() {
        try {
            const reponse = await fetch(this.urlValue, { credentials: 'same-origin' });
            if (!reponse.ok) throw new Error();
            this.element.innerHTML = await reponse.text();
        } catch {
            this.element.textContent = 'État chez Meta inconnu : rechargez la page.';
        }
    }
}
