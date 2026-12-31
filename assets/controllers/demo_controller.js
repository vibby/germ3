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
    static targets = ['ecran', 'chat', 'fil', 'saisie', 'page', 'adresse', 'chargement', 'vue', 'image', 'doigt', 'etape', 'pause'];
    static values = { etapes: Array, images: String, lecture: { type: String, default: 'Lecture' }, pause: { type: String, default: 'Pause' } };

    connect() {
        this.generation = 0;
        this.enPause = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        this.courante = 0;
        this.lancee = false;
        this.majPause();
        this.observateur = new IntersectionObserver(([entree]) => {
            this.visible = entree.isIntersecting;
            if (this.visible && !this.lancee) {
                this.lancee = true;
                // Les captures sont chargées quand le téléphone apparaît : pas d'image vide au milieu d'un geste.
                this.etapesValue.flatMap((e) => e.actions).filter((a) => a.image).forEach((a) => { new Image().src = this.url(a.image); });
                this.allerA(0, !this.enPause);
            }
        }, { threshold: 0.3 });
        this.observateur.observe(this.ecranTarget);
    }

    disconnect() {
        this.observateur?.disconnect();
        this.generation++;
    }

    url(image) {
        return `${this.imagesValue}/${image}.webp`;
    }

    choisir(event) {
        this.enPause = false;
        this.majPause();
        this.allerA(Number(event.currentTarget.dataset.index), true);
    }

    basculer() {
        this.enPause = !this.enPause;
        this.majPause();
        if (!this.enPause && this.fini) {
            this.allerA(0, true);
        }
    }

    majPause() {
        if (this.hasPauseTarget) {
            this.pauseTarget.textContent = this.enPause ? this.lectureValue : this.pauseValue;
            this.pauseTarget.setAttribute('aria-pressed', String(this.enPause));
        }
    }

    /* Montre l'étape i : les messages des étapes d'avant sont déjà là, celle-ci se joue. */
    async allerA(index, jouer) {
        const generation = ++this.generation;
        this.fini = false;
        this.filTarget.replaceChildren();
        this.saisieTarget.textContent = '';
        this.montrerChat();
        for (const etape of this.etapesValue.slice(0, index)) {
            for (const action of etape.actions) {
                this.appliquerSansAnimation(action);
            }
        }
        this.montrerChat();
        this.defiler(false);
        this.marquer(index);
        if (!jouer) {
            return;
        }
        try {
            for (let i = index; i < this.etapesValue.length; i++) {
                this.marquer(i);
                for (const action of this.etapesValue[i].actions) {
                    await this.jouer(action, generation);
                }
                await this.attendre(3500, generation);
            }
            this.fini = true;
            await this.attendre(4000, generation);
            this.allerA(0, true);
        } catch (arret) {
            if (arret !== 'arret') {
                throw arret;
            }
        }
    }

    marquer(index) {
        this.courante = index;
        this.etapeTargets.forEach((e, i) => {
            if (i === index) {
                e.setAttribute('aria-current', 'step');
            } else {
                e.removeAttribute('aria-current');
            }
        });
    }

    /* Attend, en tenant compte de la pause ; s'arrête si une autre étape a été choisie. */
    async attendre(ms, generation) {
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

    appliquerSansAnimation(action) {
        switch (action.type) {
            case 'chat': this.montrerChat(); break;
            case 'jour': this.ajouterJour(action.texte); break;
            case 'recu': this.ajouterRecu(action); break;
            case 'ecrit': this.ajouterEnvoye(action.texte); break;
            case 'toucher': {
                const bouton = this.boutonDuDernier(action.bouton);
                bouton?.classList.add('g-tel__bouton--touche');
                if (bouton && !bouton.dataset.lien) {
                    this.ajouterEnvoye(action.bouton);
                }
                break;
            }
            default: break;
        }
    }

    async jouer(action, g) {
        switch (action.type) {
            case 'chat':
                if (!this.pageTarget.hidden) {
                    await this.attendre(600, g);
                    this.montrerChat();
                    this.defiler(false);
                }
                break;
            case 'jour':
                this.ajouterJour(action.texte);
                this.defiler(true);
                await this.attendre(500, g);
                break;
            case 'recu': {
                const ecrit = this.ajouterBulle('g-tel__bulle g-tel__bulle--recue g-tel__ecrit', '');
                ecrit.innerHTML = '<span></span><span></span><span></span>';
                this.defiler(true);
                await this.attendre(1100, g);
                ecrit.remove();
                this.ajouterRecu(action);
                this.defiler(true);
                await this.attendre(lecture(action.texte), g);
                break;
            }
            case 'toucher': {
                const bouton = this.boutonDuDernier(action.bouton);
                await this.toucherElement(bouton, g);
                bouton.classList.add('g-tel__bouton--touche');
                if (!bouton.dataset.lien) {
                    await this.attendre(300, g);
                    this.ajouterEnvoye(action.bouton);
                    this.defiler(true);
                    await this.attendre(2200, g);
                }
                break;
            }
            case 'toucherLien': {
                const liens = this.filTarget.lastElementChild.querySelectorAll('.g-tel__lien');
                await this.toucherElement(liens[action.lien], g);
                break;
            }
            case 'ecrit':
                for (const lettre of action.texte) {
                    this.saisieTarget.textContent += lettre;
                    await this.attendre(70, g);
                }
                await this.attendre(400, g);
                await this.toucherElement(this.saisieTarget.nextElementSibling, g);
                this.saisieTarget.textContent = '';
                this.ajouterEnvoye(action.texte);
                this.defiler(true);
                await this.attendre(2000, g);
                break;
            case 'page':
                this.pageTarget.hidden = false;
                this.chatTarget.hidden = true;
                this.adresseTarget.textContent = action.adresse;
                this.hauteurPage = action.hauteur;
                await this.charger(action.image, g);
                await this.attendre(2500, g);
                break;
            case 'toucherPage':
                await this.defilerPage(action.y, g);
                await this.toucherPoint(action.x * this.echelle(), action.y * this.echelle() - this.decalage + this.barre(), g);
                await this.attendre(700, g);
                break;
            case 'image':
                this.imageTarget.src = this.url(action.image);
                await this.attendre(300, g);
                break;
            case 'charger':
                this.hauteurPage = action.hauteur;
                await this.charger(action.image, g);
                await this.attendre(4000, g);
                break;
            default: break;
        }
    }

    montrerChat() {
        this.pageTarget.hidden = true;
        this.chatTarget.hidden = false;
    }

    echelle() {
        return this.vueTarget.clientWidth / LARGEUR_CAPTURE;
    }

    barre() {
        return this.vueTarget.offsetTop;
    }

    /* La barre de chargement du navigateur, puis la nouvelle page en haut. */
    async charger(image, g) {
        this.chargementTarget.classList.remove('g-tel__chargement--fin');
        void this.chargementTarget.offsetWidth;
        this.chargementTarget.classList.add('g-tel__chargement--actif');
        this.imageTarget.style.opacity = '0.35';
        await this.attendre(800, g);
        this.imageTarget.src = this.url(image);
        this.decalage = 0;
        this.imageTarget.style.transition = 'none';
        this.imageTarget.style.transform = 'translateY(0)';
        this.imageTarget.style.opacity = '1';
        this.chargementTarget.classList.add('g-tel__chargement--fin');
        await this.attendre(300, g);
        this.chargementTarget.classList.remove('g-tel__chargement--actif', 'g-tel__chargement--fin');
    }

    /* Fait défiler la page pour que le point y (pixels de la capture) soit vers le milieu. */
    async defilerPage(y, g) {
        const hauteurVue = this.vueTarget.clientHeight;
        const max = Math.max(0, this.hauteurPage * this.echelle() - hauteurVue);
        const cible = Math.round(Math.min(max, Math.max(0, y * this.echelle() - hauteurVue * 0.55)));
        if (Math.abs(cible - (this.decalage || 0)) < 40 && y * this.echelle() - (this.decalage || 0) < hauteurVue - 40) {
            return;
        }
        // Le doigt pose et glisse vers le haut, comme un vrai défilement.
        const x = this.vueTarget.clientWidth * 0.7;
        const depart = this.barre() + hauteurVue * 0.75;
        const doigt = this.doigtTarget;
        doigt.style.transition = 'opacity .2s';
        doigt.style.left = `${x}px`;
        doigt.style.top = `${depart}px`;
        doigt.classList.add('g-tel__doigt--visible');
        await this.attendre(250, g);
        const duree = 900;
        doigt.style.transition = `top ${duree}ms cubic-bezier(.3,.6,.3,1)`;
        doigt.style.top = `${depart - Math.min(hauteurVue * 0.5, Math.abs(cible - (this.decalage || 0)))}px`;
        this.imageTarget.style.transition = `transform ${duree}ms cubic-bezier(.3,.6,.3,1)`;
        this.imageTarget.style.transform = `translateY(${-cible}px)`;
        this.decalage = cible;
        await this.attendre(duree, g);
        doigt.classList.remove('g-tel__doigt--visible');
        await this.attendre(250, g);
    }

    async toucherElement(element, g) {
        const ecran = this.ecranTarget.getBoundingClientRect();
        const r = element.getBoundingClientRect();
        await this.toucherPoint(r.left - ecran.left + r.width / 2, r.top - ecran.top + r.height / 2, g);
    }

    async toucherPoint(x, y, g) {
        const doigt = this.doigtTarget;
        if (!doigt.classList.contains('g-tel__doigt--visible')) {
            doigt.style.transition = 'none';
            doigt.style.left = `${x + 40}px`;
            doigt.style.top = `${y + 60}px`;
            void doigt.offsetWidth;
            doigt.classList.add('g-tel__doigt--visible');
        }
        doigt.style.transition = 'left .5s ease, top .5s ease, opacity .2s';
        doigt.style.left = `${x}px`;
        doigt.style.top = `${y}px`;
        await this.attendre(550, g);
        doigt.classList.remove('g-tel__doigt--tape');
        void doigt.offsetWidth;
        doigt.classList.add('g-tel__doigt--tape');
        await this.attendre(450, g);
        doigt.classList.remove('g-tel__doigt--visible', 'g-tel__doigt--tape');
    }

    defiler(doux) {
        this.filTarget.scrollTo({ top: this.filTarget.scrollHeight, behavior: doux ? 'smooth' : 'auto' });
    }

    boutonDuDernier(texte) {
        const bulles = [...this.filTarget.querySelectorAll('.g-tel__bulle--recue')];
        for (const bulle of bulles.reverse()) {
            const bouton = [...bulle.querySelectorAll('.g-tel__bouton')].find((b) => b.textContent.trim() === texte);
            if (bouton) {
                return bouton;
            }
        }
        return null;
    }

    ajouterBulle(classe, texte) {
        const bulle = document.createElement('div');
        bulle.className = classe;
        const p = document.createElement('p');
        p.textContent = texte;
        bulle.append(p);
        this.filTarget.append(bulle);
        return bulle;
    }

    ajouterJour(texte) {
        const jour = document.createElement('p');
        jour.className = 'g-tel__jour';
        jour.textContent = texte;
        this.filTarget.append(jour);
    }

    ajouterRecu(action) {
        const bulle = this.ajouterBulle('g-tel__bulle g-tel__bulle--recue', action.texte);
        for (const lien of action.liens || []) {
            const p = document.createElement('p');
            const [libelle, adresse] = lien.split(' : ');
            p.append(`${libelle} : `);
            const a = document.createElement('span');
            a.className = 'g-tel__lien';
            a.textContent = adresse;
            p.append(a);
            bulle.append(p);
        }
        if (action.boutons?.length) {
            const boutons = document.createElement('div');
            boutons.className = 'g-tel__boutons';
            for (const b of action.boutons) {
                const bouton = document.createElement('span');
                bouton.className = 'g-tel__bouton';
                bouton.textContent = b.texte;
                if (b.lien) {
                    bouton.dataset.lien = '1';
                }
                boutons.append(bouton);
            }
            bulle.append(boutons);
        }
    }

    ajouterEnvoye(texte) {
        this.ajouterBulle('g-tel__bulle g-tel__bulle--envoyee', texte);
    }
}
