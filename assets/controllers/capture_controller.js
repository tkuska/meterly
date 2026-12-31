import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['file', 'gallery', 'status'];

    connect() {
        this.element.closest('[data-reading-error]')?.scrollIntoView({ block: 'center' });
    }

    disconnect() {
        this.release();
    }

    release() {
        if (this.url) URL.revokeObjectURL(this.url);
        this.url = null;
    }

    clear() {
        this.release();
        this.fileTarget.value = '';
        this.galleryTarget.value = '';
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
        this.dispatch('preparing');
        this.statusTarget.textContent = 'Przygotowuję zdjęcie…';
        const url = this.url = URL.createObjectURL(file);
        const image = new Image();
        image.src = url;
        try {
            await image.decode();
            if (url !== this.url) return;
            // Drawing the decoded photo applies the phone's EXIF orientation.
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
            this.release();
            this.dispatch('prepared', { detail: { image: canvas } });
        } catch {
            if (url !== this.url) return;
            this.clear();
            this.statusTarget.textContent = 'Nie udało się przygotować zdjęcia. Spróbuj pliku JPG lub wpisz stan ręcznie.';
        }
    }

    async encode(canvas) {
        // Preserve small digits losslessly when possible within PHP's default 2 MiB limit.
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
        if (this.sending || this.url) {
            event.preventDefault();
            return;
        }
        this.sending = true;
        this.element.setAttribute('aria-busy', 'true');
        this.statusTarget.textContent = 'Rozpoznaję odczyt…';
        this.statusTarget.scrollIntoView({ block: 'nearest', behavior: 'instant' });
    }
}
