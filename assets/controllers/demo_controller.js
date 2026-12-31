import { Controller } from '@hotwired/stimulus';

/*
 * Démonstration du parcours sur un faux téléphone : la conversation avec
 * l'assistant, les boutons touchés, et les pages de l'application qui
 * s'ouvrent depuis les liens. Le scénario vient de PresentationController.
 *
 * Lecture automatique quand le téléphone est visible, sauf si la personne a
 * demandé moins d'animations ; « Pause » l'arrête, chaque étape se rejoue.
 */
const LARGEUR_CAPTURE = 360;
/* Temps de lecture d'un message reçu : de quoi le lire posément (environ 15 caractères par seconde). */
const lecture = (texte) => Math.min(14000, 3000 + texte.length * 65);

export default class extends Controller {
    static targets = ['screen', 'chat', 'thread', 'input', 'page', 'address', 'loading', 'view', 'image', 'finger', 'step', 'pause'];
    static values = { steps: Array, images: String, playLabel: { type: String, default: 'Play' }, pauseLabel: { type: String, default: 'Pause' } };

    connect() {
        this.generation = 0;
        this.enPause = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        this.courante = 0;
        this.lancee = false;
        this.updatePause();
        this.observateur = new IntersectionObserver(([entree]) => {
            this.visible = entree.isIntersecting;
            if (this.visible && !this.lancee) {
                this.lancee = true;
                // Les captures sont chargées quand le téléphone apparaît : pas d'image vide au milieu d'un geste.
                this.stepsValue.flatMap((e) => e.actions).filter((a) => a.image).forEach((a) => { new Image().src = this.url(a.image); });
                this.goTo(0, !this.enPause);
            }
        }, { threshold: 0.3 });
        this.observateur.observe(this.screenTarget);
    }

    disconnect() {
        this.observateur?.disconnect();
        this.generation++;
    }

    url(image) {
        return `${this.imagesValue}/${image}.webp`;
    }

    choose(event) {
        this.enPause = false;
        this.updatePause();
        this.goTo(Number(event.currentTarget.dataset.index), true);
    }

    toggle() {
        this.enPause = !this.enPause;
        this.updatePause();
        if (!this.enPause && this.fini) {
            this.goTo(0, true);
        }
    }

    updatePause() {
        if (this.hasPauseTarget) {
            this.pauseTarget.textContent = this.enPause ? this.playLabelValue : this.pauseLabelValue;
            this.pauseTarget.setAttribute('aria-pressed', String(this.enPause));
        }
    }

    /* Montre l'étape i : les messages des étapes d'avant sont déjà là, celle-ci se joue. */
    async goTo(index, jouer) {
        const generation = ++this.generation;
        this.fini = false;
        this.threadTarget.replaceChildren();
        this.inputTarget.textContent = '';
        this.showChat();
        for (const etape of this.stepsValue.slice(0, index)) {
            for (const action of etape.actions) {
                this.applyWithoutAnimation(action);
            }
        }
        this.showChat();
        this.scroll(false);
        this.mark(index);
        if (!jouer) {
            return;
        }
        try {
            for (let i = index; i < this.stepsValue.length; i++) {
                this.mark(i);
                for (const action of this.stepsValue[i].actions) {
                    await this.play(action, generation);
                }
                await this.wait(3500, generation);
            }
            this.fini = true;
            await this.wait(4000, generation);
            this.goTo(0, true);
        } catch (arret) {
            if (arret !== 'arret') {
                throw arret;
            }
        }
    }

    mark(index) {
        this.courante = index;
        this.stepTargets.forEach((e, i) => {
            if (i === index) {
                e.setAttribute('aria-current', 'step');
            } else {
                e.removeAttribute('aria-current');
            }
        });
    }

    /* Attend, en tenant compte de la pause ; s'arrête si une autre étape a été choisie. */
    async wait(ms, generation) {
        let reste = ms;
        while (reste > 0) {
            if (generation !== this.generation) {
                throw 'arret';
            }
            await new Promise((r) => setTimeout(r, 50));
            if (!this.enPause && this.visible !== false) {
                reste -= 50;
            }
        }
        if (generation !== this.generation) {
            throw 'arret';
        }
    }

    applyWithoutAnimation(action) {
        switch (action.type) {
            case 'chat': this.showChat(); break;
            case 'jour': this.addDay(action.texte); break;
            case 'recu': this.addReceived(action); break;
            case 'ecrit': this.addSent(action.texte); break;
            case 'toucher': {
                const bouton = this.buttonOfLast(action.bouton);
                bouton?.classList.add('g-phone__button--tapped');
                if (bouton && !bouton.dataset.lien) {
                    this.addSent(action.bouton);
                }
                break;
            }
            default: break;
        }
    }

    async play(action, g) {
        switch (action.type) {
            case 'chat':
                if (!this.pageTarget.hidden) {
                    await this.wait(600, g);
                    this.showChat();
                    this.scroll(false);
                }
                break;
            case 'jour':
                this.addDay(action.texte);
                this.scroll(true);
                await this.wait(500, g);
                break;
            case 'recu': {
                const ecrit = this.addBubble('g-phone__bubble g-phone__bubble--received g-phone__typing', '');
                ecrit.innerHTML = '<span></span><span></span><span></span>';
                this.scroll(true);
                await this.wait(1100, g);
                ecrit.remove();
                this.addReceived(action);
                this.scroll(true);
                await this.wait(lecture(action.texte), g);
                break;
            }
            case 'toucher': {
                const bouton = this.buttonOfLast(action.bouton);
                await this.tapElement(bouton, g);
                bouton.classList.add('g-phone__button--tapped');
                if (!bouton.dataset.lien) {
                    await this.wait(300, g);
                    this.addSent(action.bouton);
                    this.scroll(true);
                    await this.wait(2200, g);
                }
                break;
            }
            case 'toucherLien': {
                const liens = this.threadTarget.lastElementChild.querySelectorAll('.g-phone__link');
                await this.tapElement(liens[action.lien], g);
                break;
            }
            case 'ecrit':
                for (const lettre of action.texte) {
                    this.inputTarget.textContent += lettre;
                    await this.wait(70, g);
                }
                await this.wait(400, g);
                await this.tapElement(this.inputTarget.nextElementSibling, g);
                this.inputTarget.textContent = '';
                this.addSent(action.texte);
                this.scroll(true);
                await this.wait(2000, g);
                break;
            case 'page':
                this.pageTarget.hidden = false;
                this.chatTarget.hidden = true;
                this.addressTarget.textContent = action.adresse;
                this.hauteurPage = action.hauteur;
                await this.load(action.image, g);
                await this.wait(2500, g);
                break;
            case 'toucherPage':
                await this.scrollPage(action.y, g);
                await this.tapPoint(action.x * this.scale(), action.y * this.scale() - this.decalage + this.bar(), g);
                await this.wait(700, g);
                break;
            case 'image':
                this.imageTarget.src = this.url(action.image);
                await this.wait(300, g);
                break;
            case 'charger':
                this.hauteurPage = action.hauteur;
                await this.load(action.image, g);
                await this.wait(4000, g);
                break;
            default: break;
        }
    }

    showChat() {
        this.pageTarget.hidden = true;
        this.chatTarget.hidden = false;
    }

    scale() {
        return this.viewTarget.clientWidth / LARGEUR_CAPTURE;
    }

    bar() {
        return this.viewTarget.offsetTop;
    }

    /* La barre de chargement du navigateur, puis la nouvelle page en haut. */
    async load(image, g) {
        this.loadingTarget.classList.remove('g-phone__loading--end');
        void this.loadingTarget.offsetWidth;
        this.loadingTarget.classList.add('g-phone__loading--active');
        this.imageTarget.style.opacity = '0.35';
        await this.wait(800, g);
        this.imageTarget.src = this.url(image);
        this.decalage = 0;
        this.imageTarget.style.transition = 'none';
        this.imageTarget.style.transform = 'translateY(0)';
        this.imageTarget.style.opacity = '1';
        this.loadingTarget.classList.add('g-phone__loading--end');
        await this.wait(300, g);
        this.loadingTarget.classList.remove('g-phone__loading--active', 'g-phone__loading--end');
    }

    /* Fait défiler la page pour que le point y (pixels de la capture) soit vers le milieu. */
    async scrollPage(y, g) {
        const hauteurVue = this.viewTarget.clientHeight;
        const max = Math.max(0, this.hauteurPage * this.scale() - hauteurVue);
        const cible = Math.round(Math.min(max, Math.max(0, y * this.scale() - hauteurVue * 0.55)));
        if (Math.abs(cible - (this.decalage || 0)) < 40 && y * this.scale() - (this.decalage || 0) < hauteurVue - 40) {
            return;
        }
        // Le doigt pose et glisse vers le haut, comme un vrai défilement.
        const x = this.viewTarget.clientWidth * 0.7;
        const depart = this.bar() + hauteurVue * 0.75;
        const doigt = this.fingerTarget;
        doigt.style.transition = 'opacity .2s';
        doigt.style.left = `${x}px`;
        doigt.style.top = `${depart}px`;
        doigt.classList.add('g-phone__finger--visible');
        await this.wait(250, g);
        const duree = 900;
        doigt.style.transition = `top ${duree}ms cubic-bezier(.3,.6,.3,1)`;
        doigt.style.top = `${depart - Math.min(hauteurVue * 0.5, Math.abs(cible - (this.decalage || 0)))}px`;
        this.imageTarget.style.transition = `transform ${duree}ms cubic-bezier(.3,.6,.3,1)`;
        this.imageTarget.style.transform = `translateY(${-cible}px)`;
        this.decalage = cible;
        await this.wait(duree, g);
        doigt.classList.remove('g-phone__finger--visible');
        await this.wait(250, g);
    }

    async tapElement(element, g) {
        const ecran = this.screenTarget.getBoundingClientRect();
        const r = element.getBoundingClientRect();
        await this.tapPoint(r.left - ecran.left + r.width / 2, r.top - ecran.top + r.height / 2, g);
    }

    async tapPoint(x, y, g) {
        const doigt = this.fingerTarget;
        if (!doigt.classList.contains('g-phone__finger--visible')) {
            doigt.style.transition = 'none';
            doigt.style.left = `${x + 40}px`;
            doigt.style.top = `${y + 60}px`;
            void doigt.offsetWidth;
            doigt.classList.add('g-phone__finger--visible');
        }
        doigt.style.transition = 'left .5s ease, top .5s ease, opacity .2s';
        doigt.style.left = `${x}px`;
        doigt.style.top = `${y}px`;
        await this.wait(550, g);
        doigt.classList.remove('g-phone__finger--tap');
        void doigt.offsetWidth;
        doigt.classList.add('g-phone__finger--tap');
        await this.wait(450, g);
        doigt.classList.remove('g-phone__finger--visible', 'g-phone__finger--tap');
    }

    scroll(doux) {
        this.threadTarget.scrollTo({ top: this.threadTarget.scrollHeight, behavior: doux ? 'smooth' : 'auto' });
    }

    buttonOfLast(texte) {
        const bulles = [...this.threadTarget.querySelectorAll('.g-phone__bubble--received')];
        for (const bulle of bulles.reverse()) {
            const bouton = [...bulle.querySelectorAll('.g-phone__button')].find((b) => b.textContent.trim() === texte);
            if (bouton) {
                return bouton;
            }
        }
        return null;
    }

    addBubble(classe, texte) {
        const bulle = document.createElement('div');
        bulle.className = classe;
        const p = document.createElement('p');
        p.textContent = texte;
        bulle.append(p);
        this.threadTarget.append(bulle);
        return bulle;
    }

    addDay(texte) {
        const jour = document.createElement('p');
        jour.className = 'g-phone__day';
        jour.textContent = texte;
        this.threadTarget.append(jour);
    }

    addReceived(action) {
        const bulle = this.addBubble('g-phone__bubble g-phone__bubble--received', action.texte);
        for (const lien of action.liens || []) {
            const p = document.createElement('p');
            const [libelle, adresse] = lien.split(' : ');
            p.append(`${libelle} : `);
            const a = document.createElement('span');
            a.className = 'g-phone__link';
            a.textContent = adresse;
            p.append(a);
            bulle.append(p);
        }
        if (action.boutons?.length) {
            const boutons = document.createElement('div');
            boutons.className = 'g-phone__buttons';
            for (const b of action.boutons) {
                const bouton = document.createElement('span');
                bouton.className = 'g-phone__button';
                bouton.textContent = b.texte;
                if (b.lien) {
                    bouton.dataset.lien = '1';
                }
                boutons.append(bouton);
            }
            bulle.append(boutons);
        }
    }

    addSent(texte) {
        this.addBubble('g-phone__bubble g-phone__bubble--sent', texte);
    }
}
