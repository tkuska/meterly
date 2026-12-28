import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['help', 'apple', 'other'];

    connect() {
        this.isApple = 'standalone' in navigator || /iPhone|iPad|iPod/.test(navigator.userAgent);
        this.isMobile = this.isApple || /Android/.test(navigator.userAgent);
        this.element.hidden = this.standalone || !window.isSecureContext
            || !(this.isMobile || typeof navigator.install === 'function');
    }

    get standalone() {
        return navigator.standalone || window.matchMedia('(display-mode: standalone)').matches;
    }

    available(event) {
        if (this.standalone || !window.isSecureContext) return;
        event.preventDefault();
        this.promptEvent = event;
        this.element.hidden = false;
    }

    installed() {
        this.promptEvent = null;
        this.element.hidden = true;
    }

    async install() {
        try {
            if (typeof navigator.install === 'function') {
                await navigator.install();
                this.installed();
                return;
            }
            if (this.promptEvent) {
                const prompt = this.promptEvent;
                this.promptEvent = null;
                await prompt.prompt();
                const { outcome } = await prompt.userChoice;
                if (outcome === 'accepted' || !this.isMobile) this.installed();
                return;
            }
        } catch (error) {
            if (error.name === 'AbortError') return;
        }

        this.appleTarget.hidden = !this.isApple;
        this.otherTarget.hidden = this.isApple;
        this.helpTarget.showModal();
    }
}
