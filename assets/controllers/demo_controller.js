import { Controller } from '@hotwired/stimulus';

/*
 * Demo of the journey on a fake phone: the conversation with the assistant,
 * the buttons tapped, and the application's pages that open from the links.
 * The script comes from HomeController.
 *
 * Plays automatically when the phone is visible, unless the person asked for
 * fewer animations; "Pause" stops it, each step can be replayed.
 */
const SCREENSHOT_WIDTH = 360;
/* Reading time for a received message: enough to read it calmly (about 15 characters per second). */
const readingTime = (text) => Math.min(14000, 3000 + text.length * 65);

export default class extends Controller {
    static targets = ['screen', 'chat', 'thread', 'input', 'page', 'address', 'loading', 'view', 'image', 'finger', 'step', 'pause'];
    static values = { steps: Array, images: String, playLabel: { type: String, default: 'Play' }, pauseLabel: { type: String, default: 'Pause' } };

    connect() {
        this.generation = 0;
        this.paused = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        this.current = 0;
        this.started = false;
        this.updatePause();
        this.observer = new IntersectionObserver(([entry]) => {
            this.visible = entry.isIntersecting;
            if (this.visible && !this.started) {
                this.started = true;
                // The screenshots are loaded when the phone appears: no empty image in the middle of a gesture.
                this.stepsValue.flatMap((e) => e.actions).filter((a) => a.image).forEach((a) => { new Image().src = this.url(a.image); });
                this.goTo(0, !this.paused);
            }
        }, { threshold: 0.3 });
        this.observer.observe(this.screenTarget);
    }

    disconnect() {
        this.observer?.disconnect();
        this.generation++;
    }

    url(image) {
        return `${this.imagesValue}/${image}.webp`;
    }

    choose(event) {
        this.paused = false;
        this.updatePause();
        this.goTo(Number(event.currentTarget.dataset.index), true);
    }

    toggle() {
        this.paused = !this.paused;
        this.updatePause();
        if (!this.paused && this.finished) {
            this.goTo(0, true);
        }
    }

    updatePause() {
        if (this.hasPauseTarget) {
            this.pauseTarget.textContent = this.paused ? this.playLabelValue : this.pauseLabelValue;
            this.pauseTarget.setAttribute('aria-pressed', String(this.paused));
        }
    }

    /* Shows step i: the messages of the earlier steps are already there, this one plays. */
    async goTo(index, jouer) {
        const generation = ++this.generation;
        this.finished = false;
        this.threadTarget.replaceChildren();
        this.inputTarget.textContent = '';
        this.showChat();
        for (const step of this.stepsValue.slice(0, index)) {
            for (const action of step.actions) {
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
            this.finished = true;
            await this.wait(4000, generation);
            this.goTo(0, true);
        } catch (arret) {
            if (arret !== 'arret') {
                throw arret;
            }
        }
    }

    mark(index) {
        this.current = index;
        this.stepTargets.forEach((e, i) => {
            if (i === index) {
                e.setAttribute('aria-current', 'step');
            } else {
                e.removeAttribute('aria-current');
            }
        });
    }

    /* Waits, taking the pause into account; stops if another step has been chosen. */
    async wait(ms, generation) {
        let remaining = ms;
        while (remaining > 0) {
            if (generation !== this.generation) {
                throw 'arret';
            }
            await new Promise((r) => setTimeout(r, 50));
            if (!this.paused && this.visible !== false) {
                remaining -= 50;
            }
        }
        if (generation !== this.generation) {
            throw 'arret';
        }
    }

    applyWithoutAnimation(action) {
        switch (action.type) {
            case 'chat': this.showChat(); break;
            case 'jour': this.addDay(action.text); break;
            case 'recu': this.addReceived(action); break;
            case 'ecrit': this.addSent(action.text); break;
            case 'toucher': {
                const button = this.buttonOfLast(action.button);
                button?.classList.add('g-phone__button--tapped');
                if (button && !button.dataset.link) {
                    this.addSent(action.button);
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
                this.addDay(action.text);
                this.scroll(true);
                await this.wait(500, g);
                break;
            case 'recu': {
                const typing = this.addBubble('g-phone__bubble g-phone__bubble--received g-phone__typing', '');
                typing.innerHTML = '<span></span><span></span><span></span>';
                this.scroll(true);
                await this.wait(1100, g);
                typing.remove();
                this.addReceived(action);
                this.scroll(true);
                await this.wait(readingTime(action.text), g);
                break;
            }
            case 'toucher': {
                const button = this.buttonOfLast(action.button);
                await this.tapElement(button, g);
                button.classList.add('g-phone__button--tapped');
                if (!button.dataset.link) {
                    await this.wait(300, g);
                    this.addSent(action.button);
                    this.scroll(true);
                    await this.wait(2200, g);
                }
                break;
            }
            case 'toucherLien': {
                const links = this.threadTarget.lastElementChild.querySelectorAll('.g-phone__link');
                await this.tapElement(links[action.link], g);
                break;
            }
            case 'ecrit':
                for (const letter of action.text) {
                    this.inputTarget.textContent += letter;
                    await this.wait(70, g);
                }
                await this.wait(400, g);
                await this.tapElement(this.inputTarget.nextElementSibling, g);
                this.inputTarget.textContent = '';
                this.addSent(action.text);
                this.scroll(true);
                await this.wait(2000, g);
                break;
            case 'page':
                this.pageTarget.hidden = false;
                this.chatTarget.hidden = true;
                this.addressTarget.textContent = action.address;
                this.pageHeight = action.height;
                await this.load(action.image, g);
                await this.wait(2500, g);
                break;
            case 'toucherPage':
                await this.scrollPage(action.y, g);
                await this.tapPoint(action.x * this.scale(), action.y * this.scale() - this.offset + this.bar(), g);
                await this.wait(700, g);
                break;
            case 'image':
                this.imageTarget.src = this.url(action.image);
                await this.wait(300, g);
                break;
            case 'charger':
                this.pageHeight = action.height;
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
        return this.viewTarget.clientWidth / SCREENSHOT_WIDTH;
    }

    bar() {
        return this.viewTarget.offsetTop;
    }

    /* The browser's loading bar, then the new page at the top. */
    async load(image, g) {
        this.loadingTarget.classList.remove('g-phone__loading--end');
        void this.loadingTarget.offsetWidth;
        this.loadingTarget.classList.add('g-phone__loading--active');
        this.imageTarget.style.opacity = '0.35';
        await this.wait(800, g);
        this.imageTarget.src = this.url(image);
        this.offset = 0;
        this.imageTarget.style.transition = 'none';
        this.imageTarget.style.transform = 'translateY(0)';
        this.imageTarget.style.opacity = '1';
        this.loadingTarget.classList.add('g-phone__loading--end');
        await this.wait(300, g);
        this.loadingTarget.classList.remove('g-phone__loading--active', 'g-phone__loading--end');
    }

    /* Scrolls the page so that point y (pixels of the screenshot) is towards the middle. */
    async scrollPage(y, g) {
        const viewHeight = this.viewTarget.clientHeight;
        const max = Math.max(0, this.pageHeight * this.scale() - viewHeight);
        const target = Math.round(Math.min(max, Math.max(0, y * this.scale() - viewHeight * 0.55)));
        if (Math.abs(target - (this.offset || 0)) < 40 && y * this.scale() - (this.offset || 0) < viewHeight - 40) {
            return;
        }
        // The finger lands and slides upwards, like a real scroll.
        const x = this.viewTarget.clientWidth * 0.7;
        const start = this.bar() + viewHeight * 0.75;
        const finger = this.fingerTarget;
        finger.style.transition = 'opacity .2s';
        finger.style.left = `${x}px`;
        finger.style.top = `${start}px`;
        finger.classList.add('g-phone__finger--visible');
        await this.wait(250, g);
        const duration = 900;
        finger.style.transition = `top ${duration}ms cubic-bezier(.3,.6,.3,1)`;
        finger.style.top = `${start - Math.min(viewHeight * 0.5, Math.abs(target - (this.offset || 0)))}px`;
        this.imageTarget.style.transition = `transform ${duration}ms cubic-bezier(.3,.6,.3,1)`;
        this.imageTarget.style.transform = `translateY(${-target}px)`;
        this.offset = target;
        await this.wait(duration, g);
        finger.classList.remove('g-phone__finger--visible');
        await this.wait(250, g);
    }

    async tapElement(element, g) {
        const screen = this.screenTarget.getBoundingClientRect();
        const r = element.getBoundingClientRect();
        await this.tapPoint(r.left - screen.left + r.width / 2, r.top - screen.top + r.height / 2, g);
    }

    async tapPoint(x, y, g) {
        const finger = this.fingerTarget;
        if (!finger.classList.contains('g-phone__finger--visible')) {
            finger.style.transition = 'none';
            finger.style.left = `${x + 40}px`;
            finger.style.top = `${y + 60}px`;
            void finger.offsetWidth;
            finger.classList.add('g-phone__finger--visible');
        }
        finger.style.transition = 'left .5s ease, top .5s ease, opacity .2s';
        finger.style.left = `${x}px`;
        finger.style.top = `${y}px`;
        await this.wait(550, g);
        finger.classList.remove('g-phone__finger--tap');
        void finger.offsetWidth;
        finger.classList.add('g-phone__finger--tap');
        await this.wait(450, g);
        finger.classList.remove('g-phone__finger--visible', 'g-phone__finger--tap');
    }

    scroll(doux) {
        this.threadTarget.scrollTo({ top: this.threadTarget.scrollHeight, behavior: doux ? 'smooth' : 'auto' });
    }

    buttonOfLast(text) {
        const bubbles = [...this.threadTarget.querySelectorAll('.g-phone__bubble--received')];
        for (const bubble of bubbles.reverse()) {
            const button = [...bubble.querySelectorAll('.g-phone__button')].find((b) => b.textContent.trim() === text);
            if (button) {
                return button;
            }
        }
        return null;
    }

    addBubble(className, text) {
        const bubble = document.createElement('div');
        bubble.className = className;
        const p = document.createElement('p');
        p.textContent = text;
        bubble.append(p);
        this.threadTarget.append(bubble);
        return bubble;
    }

    addDay(text) {
        const day = document.createElement('p');
        day.className = 'g-phone__day';
        day.textContent = text;
        this.threadTarget.append(day);
    }

    addReceived(action) {
        const bubble = this.addBubble('g-phone__bubble g-phone__bubble--received', action.text);
        for (const link of action.links || []) {
            const p = document.createElement('p');
            const [label, address] = link.split(' : ');
            p.append(`${label} : `);
            const a = document.createElement('span');
            a.className = 'g-phone__link';
            a.textContent = address;
            p.append(a);
            bubble.append(p);
        }
        if (action.buttons?.length) {
            const buttons = document.createElement('div');
            buttons.className = 'g-phone__buttons';
            for (const b of action.buttons) {
                const button = document.createElement('span');
                button.className = 'g-phone__button';
                button.textContent = b.text;
                if (b.link) {
                    button.dataset.link = '1';
                }
                buttons.append(button);
            }
            bubble.append(buttons);
        }
    }

    addSent(text) {
        this.addBubble('g-phone__bubble g-phone__bubble--sent', text);
    }
}
