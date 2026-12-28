import { Controller } from '@hotwired/stimulus';

/* Copie le texte d'un champ (lien personnel affiché une seule fois). */
export default class extends Controller {
    static targets = ['source', 'bouton'];

    async copier() {
        const texte = this.sourceTarget.value ?? this.sourceTarget.textContent;
        try {
            await navigator.clipboard.writeText(texte);
        } catch {
            this.sourceTarget.select?.();
            document.execCommand('copy');
        }
        this.boutonTarget.textContent = 'Copié';
        setTimeout(() => { this.boutonTarget.textContent = 'Copier'; }, 2000);
    }
}
