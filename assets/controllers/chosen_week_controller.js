import { Controller } from '@hotwired/stimulus';

/*
 * Schedule on a large screen: the list of weeks on the left, the chosen Saturday's detail in the right-hand panel.
 * On a narrow screen (or without JavaScript), each week stays a <details> that unfolds in place.
 */
const LARGE = '(min-width: 1100px)';

export default class extends Controller {
    static targets = ['week', 'panel', 'title', 'count', 'content'];

    connect() {
        this.large = window.matchMedia(LARGE);
        this.onChange = () => this.apply();
        this.large.addEventListener('change', this.onChange);
        const openOne = this.weekTargets.find((d) => d.open);
        this.chosen = openOne ?? this.weekTargets[0] ?? null;
        this.apply();
    }

    disconnect() {
        this.large.removeEventListener('change', this.onChange);
    }

    apply() {
        const panel = this.large.matches && this.chosen !== null;
        this.element.classList.toggle('has-panel', panel);
        this.panelTarget.hidden = !panel;
        if (panel) {
            this.weekTargets.forEach((d) => { d.open = false; });
            this.show(this.chosen);
        } else {
            this.weekTargets.forEach((d) => d.querySelector('summary').removeAttribute('aria-current'));
            if (this.chosen) this.chosen.open = true;
        }
    }

    choose(event) {
        if (!this.element.classList.contains('has-panel')) return;
        event.preventDefault();
        this.show(event.currentTarget.closest('details'));
    }

    show(week) {
        this.chosen = week;
        this.weekTargets.forEach((d) => {
            const summary = d.querySelector('summary');
            if (d === week) summary.setAttribute('aria-current', 'true'); else summary.removeAttribute('aria-current');
        });
        this.titleTarget.textContent = week.querySelector('.g-week__date').textContent;
        this.countTarget.innerHTML = week.querySelector('.g-week__count').innerHTML;
        const detail = week.querySelector('.g-week__detail').cloneNode(true);
        detail.querySelectorAll('[id]').forEach((n) => n.removeAttribute('id'));
        this.contentTarget.replaceChildren(detail);
    }
}
