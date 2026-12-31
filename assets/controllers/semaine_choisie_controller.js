import { Controller } from '@hotwired/stimulus';

/*
 * Planning sur grand écran : la liste des semaines à gauche, le détail du samedi choisi dans le panneau de droite.
 * Sur un écran étroit (ou sans JavaScript), chaque semaine reste un <details> qui se déplie sur place.
 */
const LARGE = '(min-width: 1100px)';

export default class extends Controller {
    static targets = ['semaine', 'panneau', 'titre', 'compte', 'contenu'];

    connect() {
        this.large = window.matchMedia(LARGE);
        this.changer = () => this.appliquer();
        this.large.addEventListener('change', this.changer);
        const ouverte = this.semaineTargets.find((d) => d.open);
        this.choisie = ouverte ?? this.semaineTargets[0] ?? null;
        this.appliquer();
    }

    disconnect() {
        this.large.removeEventListener('change', this.changer);
    }

    appliquer() {
        const panneau = this.large.matches && this.choisie !== null;
        this.element.classList.toggle('est-panneau', panneau);
        this.panneauTarget.hidden = !panneau;
        if (panneau) {
            this.semaineTargets.forEach((d) => { d.open = false; });
            this.afficher(this.choisie);
        } else {
            this.semaineTargets.forEach((d) => d.querySelector('summary').removeAttribute('aria-current'));
            if (this.choisie) this.choisie.open = true;
        }
    }

    choisir(event) {
        if (!this.element.classList.contains('est-panneau')) return;
        event.preventDefault();
        this.afficher(event.currentTarget.closest('details'));
    }

    afficher(semaine) {
        this.choisie = semaine;
        this.semaineTargets.forEach((d) => {
            const resume = d.querySelector('summary');
            if (d === semaine) resume.setAttribute('aria-current', 'true'); else resume.removeAttribute('aria-current');
        });
        this.titreTarget.textContent = semaine.querySelector('.g-semaine__date').textContent;
        this.compteTarget.innerHTML = semaine.querySelector('.g-semaine__compte').innerHTML;
        const detail = semaine.querySelector('.g-semaine__detail').cloneNode(true);
        detail.querySelectorAll('[id]').forEach((n) => n.removeAttribute('id'));
        this.contenuTarget.replaceChildren(detail);
    }
}
