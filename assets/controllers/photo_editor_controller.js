import { Controller } from '@hotwired/stimulus';
import { clamp, extent, frameBetween, fullFrame, moveFrame } from '../photo_geometry.js';

export default class extends Controller {
    static targets = ['editor', 'tools', 'canvas', 'image', 'stage', 'overlay', 'actions', 'save', 'status', 'notice'];
    static values = { restore: Boolean };

    connect() {
        this.fields = Array.from(this.element.querySelectorAll('[data-photo-crop-input]'));
        this.initialFrame = Object.fromEntries(this.fields.map(field => [field.dataset.photoCropInput, Number(field.value)]));
        if (this.hasImageTarget && this.imageTarget.complete) this.loaded();
    }

    loaded() {
        const image = this.imageTarget;
        if (!image.naturalWidth) return this.failed();
        this.show(image.naturalWidth, image.naturalHeight, this.initialFrame);
    }

    failed() {
        this.actionsTarget.hidden = true;
        this.statusTarget.textContent = 'Nie udało się wczytać zdjęcia. Odśwież stronę i spróbuj ponownie.';
    }

    hidePreview() {
        this.editorTarget.hidden = true;
        this.canvasTarget.width = 0;
    }

    open({ detail: { image } }) {
        const canvas = this.canvasTarget;
        canvas.width = image.width;
        canvas.height = image.height;
        canvas.getContext('2d').drawImage(image, 0, 0);
        this.show(canvas.width, canvas.height, fullFrame);
        this.editorTarget.scrollIntoView({ block: 'nearest' });
    }

    show(width, height, frame) {
        this.stageTarget.style.setProperty('--photo-ratio', width / height);
        this.setFrame(frame);
        this.statusTarget.textContent = '';
        this.editorTarget.hidden = false;
        this.actionsTarget.hidden = false;
    }

    cancel() {
        this.drag = null;
        if (this.hasImageTarget) {
            this.setFrame(this.initialFrame);
        } else {
            this.hidePreview();
            this.dispatch('cancel');
        }
    }

    setFrame(frame) {
        this.frame = frame;
        for (const field of this.fields) {
            const key = field.dataset.photoCropInput;
            field.value = frame[key];
            this.overlayTarget.style[key] = frame[key] / 100 + '%';
        }
        this.overlayTarget.hidden = frame.width === extent && frame.height === extent;
        const changed = Object.keys(frame).some(key => frame[key] !== this.initialFrame[key]);
        this.saveTarget.disabled = this.hasImageTarget && !changed && !(this.restoreValue && this.overlayTarget.hidden);
        if (this.hasNoticeTarget) this.noticeTarget.hidden = this.saveTarget.disabled;
    }

    full() {
        this.setFrame(fullFrame);
    }

    point(event) {
        const bounds = this.stageTarget.getBoundingClientRect();
        return [
            clamp(Math.round((event.clientX - bounds.left) / bounds.width * extent)),
            clamp(Math.round((event.clientY - bounds.top) / bounds.height * extent)),
        ];
    }

    start(event) {
        if (!this.frame || this.saving || !event.isPrimary || event.button !== 0) return;
        this.stageTarget.setPointerCapture(event.pointerId);
        const [x, y] = this.point(event);
        const corner = event.target.dataset.corner;
        const frame = this.frame;
        this.drag = {
            frame, move: event.target === this.overlayTarget,
            x: corner ? frame.left + (corner.includes('w') ? frame.width : 0) : x,
            y: corner ? frame.top + (corner.includes('n') ? frame.height : 0) : y,
        };
    }

    move(event) {
        if (!this.drag || !event.isPrimary) return;
        const [x, y] = this.point(event);
        const drag = this.drag;
        const next = drag.move
            ? moveFrame(drag.frame, x - drag.x, y - drag.y)
            : frameBetween(drag.x, drag.y, x, y);
        if (next) this.setFrame(next);
    }

    end(event) {
        if (!event.isPrimary) return;
        this.move(event);
        this.drag = null;
    }

    abort() {
        if (this.drag) this.setFrame(this.drag.frame);
        this.drag = null;
    }

    key(event) {
        const step = { ArrowLeft: [-100, 0], ArrowRight: [100, 0], ArrowUp: [0, -100], ArrowDown: [0, 100] }[event.key];
        if (!this.frame || this.saving || !step) return;
        event.preventDefault();
        const [dx, dy] = step;
        const { left, top, width, height } = this.frame;
        if (event.shiftKey) {
            const next = frameBetween(left, top, clamp(left + width + dx), clamp(top + height + dy));
            if (next) this.setFrame(next);
        } else {
            this.setFrame(moveFrame(this.frame, dx, dy));
        }
    }

    async save(event) {
        event.preventDefault();
        if (this.saving || this.saveTarget.disabled) return;
        const body = new FormData(this.element);
        this.saving = true;
        this.toolsTarget.disabled = true;
        this.statusTarget.textContent = 'Zapisuję kadr i rozpoznaję cyfry…';
        try {
            const response = await fetch(this.element.action, { method: 'POST', body });
            if (!response.ok) throw new Error('Photo save failed');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (!page.querySelector('.reading-review')) {
                window.location.assign(response.url);
                return;
            }

            // Read the field after OCR returns, including edits typed during recognition.
            const current = document.getElementById('confirmedValue').value;
            const suggestion = page.querySelector('[data-ocr-value]')?.dataset.ocrValue;
            const updated = page.querySelector('[data-photo-id]')?.dataset.photoId !== this.element.dataset.photoId;
            page.getElementById('confirmedValue').value = updated && current.trim() === '' && suggestion
                ? suggestion : current;
            const time = document.getElementById('measuredAt');
            if (time.value !== time.defaultValue || time.matches('.is-invalid')) {
                page.getElementById('measuredAt').value = time.value;
            }
            document.querySelector('main').replaceWith(page.querySelector('main'));
            document.querySelector('.reading-suggestion, .reading-review [name="confirmedValue"]')?.scrollIntoView({ block: 'nearest' });
        } catch {
            this.statusTarget.textContent = 'Nie udało się zapisać zdjęcia. Sprawdź połączenie i spróbuj ponownie.';
            this.toolsTarget.disabled = false;
            this.saving = false;
        }
    }
}
