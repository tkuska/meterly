import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['file', 'gallery', 'crop', 'hint', 'preview', 'image', 'stage', 'overlay', 'status'];

    connect() {
        this.reset();
        this.element.closest('[data-reading-error]')?.scrollIntoView({ block: 'center' });
    }

    disconnect() {
        this.release();
    }

    release() {
        if (this.url) URL.revokeObjectURL(this.url);
        this.url = null;
    }

    restore(event) {
        if (event.persisted && this.sending) {
            // A submitted photo may already be awaiting review.
            window.location.reload();
        }
    }

    async select(event) {
        const file = event.target.files[0];
        if (!file || this.sending) return;

        this.release();
        this.reset();
        this.previewTarget.hidden = true;
        this.hintTarget.hidden = true;
        this.statusTarget.textContent = 'Przygotowuję zdjęcie…';
        const url = this.url = URL.createObjectURL(file);
        this.imageTarget.src = url;
        try {
            await this.imageTarget.decode();
            if (url !== this.url) return;
            // Drawing the decoded photo applies phone orientation before GD crops it.
            const image = this.imageTarget;
            const ratio = Math.min(1, 2000 / Math.max(image.naturalWidth, image.naturalHeight));
            const canvas = document.createElement('canvas');
            canvas.width = Math.round(image.naturalWidth * ratio);
            canvas.height = Math.round(image.naturalHeight * ratio);
            const context = canvas.getContext('2d', { alpha: false });
            context.fillStyle = '#fff';
            context.fillRect(0, 0, canvas.width, canvas.height);
            context.drawImage(image, 0, 0, canvas.width, canvas.height);
            const blob = await this.encode(canvas);
            if (url !== this.url) return;
            const upload = new DataTransfer();
            const extension = blob.type === 'image/png' ? 'png' : 'jpg';
            upload.items.add(new File([blob], 'licznik.' + extension, { type: blob.type }));
            this.fileTarget.files = upload.files;
            this.galleryTarget.value = '';
            this.statusTarget.textContent = '';
            if (this.cropTarget.checked || event.target === this.galleryTarget) {
                this.previewTarget.hidden = false;
                this.previewTarget.scrollIntoView({ block: 'nearest', behavior: 'instant' });
            } else {
                this.element.requestSubmit();
            }
        } catch {
            if (url !== this.url) return;
            this.release();
            this.fileTarget.value = '';
            this.galleryTarget.value = '';
            this.statusTarget.textContent = 'Nie udało się przygotować zdjęcia. Spróbuj pliku JPG lub wpisz stan ręcznie.';
        }
    }

    async encode(canvas) {
        // GD encodes the final crop as JPEG. Preserve small digits losslessly
        // when possible and stay below PHP's default 2 MiB upload limit.
        const encode = (type, quality) => new Promise(resolve => canvas.toBlob(resolve, type, quality));
        const limit = 2 * 1024 * 1024;
        if (canvas.width * canvas.height <= 1000000) {
            const png = await encode('image/png');
            if (png && png.size < limit) return png;
        }
        for (const quality of [0.92, 0.8, 0.65]) {
            const jpeg = await encode('image/jpeg', quality);
            if (jpeg && jpeg.size < limit) return jpeg;
        }
        throw new Error('Image encoding failed');
    }

    send(event) {
        if (this.sending) {
            event.preventDefault();
            return;
        }
        this.sending = true;
        this.element.setAttribute('aria-busy', 'true');
        this.statusTarget.textContent = 'Rozpoznaję odczyt…';
        this.statusTarget.scrollIntoView({ block: 'nearest', behavior: 'instant' });
    }

    point(event) {
        const bounds = this.imageTarget.getBoundingClientRect();
        const coord = fraction => Math.min(10000, Math.max(0, Math.round(fraction * 10000)));
        return [coord((event.clientX - bounds.left) / bounds.width), coord((event.clientY - bounds.top) / bounds.height)];
    }

    start(event) {
        if (!event.isPrimary || event.button !== 0) return;
        this.stageTarget.setPointerCapture(event.pointerId);
        this.anchor = this.point(event);
    }

    move(event) {
        if (!this.anchor || !event.isPrimary) return;
        const [x, y] = this.point(event);
        const [ax, ay] = this.anchor;
        const width = Math.abs(x - ax);
        const height = Math.abs(y - ay);
        if (width < 100 || height < 100) return;
        this.setRect(Math.min(x, ax), Math.min(y, ay), width, height);
    }

    end(event) {
        this.move(event);
        this.anchor = null;
    }

    reset() {
        this.anchor = null;
        this.setRect(0, 0, 10000, 10000);
    }

    setRect(left, top, width, height) {
        const rect = { left, top, width, height };
        for (const field of this.element.querySelectorAll('[data-photo-crop-input]')) {
            const key = field.dataset.photoCropInput;
            field.value = rect[key];
            this.overlayTarget.style[key] = rect[key] / 100 + '%';
        }
        this.overlayTarget.classList.toggle('is-visible', width !== 10000 || height !== 10000);
    }
}
