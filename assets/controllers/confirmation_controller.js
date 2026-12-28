import { Controller } from '@hotwired/stimulus';

/* Demande confirmation avant d'envoyer le formulaire d'un bouton (suppression…). */
export default class extends Controller {
    static values = { question: String };

    demander(evenement) {
        if (!window.confirm(this.questionValue)) {
            evenement.preventDefault();
        }
    }
}
