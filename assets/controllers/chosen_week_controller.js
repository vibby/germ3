import { Controller } from '@hotwired/stimulus';

/*
 * Planning sur grand écran : la liste des semaines à gauche, le détail du samedi choisi dans le panneau de droite.
 * Sur un écran étroit (ou sans JavaScript), chaque semaine reste un <details> qui se déplie sur place.
 */
const LARGE = '(min-width: 1100px)';

export default class extends Controller {
    static targets = ['week', 'panel', 'title', 'count', 'content'];

    connect() {
        this.large = window.matchMedia(LARGE);
        this.changer = () => this.apply();
        this.large.addEventListener('change', this.changer);
        const ouverte = this.weekTargets.find((d) => d.open);
        this.choisie = ouverte ?? this.weekTargets[0] ?? null;
        this.apply();
    }

    disconnect() {
        this.large.removeEventListener('change', this.changer);
    }

    apply() {
        const panneau = this.large.matches && this.choisie !== null;
        this.element.classList.toggle('est-panneau', panneau);
        this.panelTarget.hidden = !panneau;
        if (panneau) {
            this.weekTargets.forEach((d) => { d.open = false; });
            this.show(this.choisie);
        } else {
            this.weekTargets.forEach((d) => d.querySelector('summary').removeAttribute('aria-current'));
            if (this.choisie) this.choisie.open = true;
        }
    }

    choose(event) {
        if (!this.element.classList.contains('est-panneau')) return;
        event.preventDefault();
        this.show(event.currentTarget.closest('details'));
    }

    show(semaine) {
        this.choisie = semaine;
        this.weekTargets.forEach((d) => {
            const resume = d.querySelector('summary');
            if (d === semaine) resume.setAttribute('aria-current', 'true'); else resume.removeAttribute('aria-current');
        });
        this.titleTarget.textContent = semaine.querySelector('.g-week__date').textContent;
        this.countTarget.innerHTML = semaine.querySelector('.g-week__count').innerHTML;
        const detail = semaine.querySelector('.g-week__detail').cloneNode(true);
        detail.querySelectorAll('[id]').forEach((n) => n.removeAttribute('id'));
        this.contentTarget.replaceChildren(detail);
    }
}
