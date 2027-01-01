import { Controller } from '@hotwired/stimulus';

/* Asks for confirmation before sending a button's form (deletion…). */
export default class extends Controller {
    static values = { question: String };

    ask(evenement) {
        if (!window.confirm(this.questionValue)) {
            evenement.preventDefault();
        }
    }
}
