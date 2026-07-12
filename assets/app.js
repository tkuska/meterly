import './styles/app.css';

document.addEventListener('submit', async (event) => {
    const form = event.target;

    if (!(form instanceof HTMLFormElement) || !form.matches('form[data-swal-confirm]')) {
        return;
    }

    event.preventDefault();

    if (typeof window.Swal === 'undefined') {
        if (window.confirm(form.dataset.swalConfirmText ?? 'Czy na pewno?')) {
            form.submit();
        }

        return;
    }

    const result = await window.Swal.fire({
        title: form.dataset.swalConfirmTitle ?? 'Potwierdz operacje',
        text: form.dataset.swalConfirmText ?? '',
        icon: form.dataset.swalConfirmIcon ?? 'warning',
        showCancelButton: true,
        confirmButtonText: form.dataset.swalConfirmButton ?? 'Tak',
        cancelButtonText: form.dataset.swalCancelButton ?? 'Anuluj',
        reverseButtons: true,
        focusCancel: true,
    });

    if (result.isConfirmed) {
        form.submit();
    }
});

document.addEventListener('DOMContentLoaded', () => {
    if (typeof window.bootstrap === 'undefined' || typeof window.bootstrap.Tooltip === 'undefined') {
        return;
    }

    document.querySelectorAll('[data-bs-toggle="tooltip"], [data-tooltip]').forEach((element) => {
        window.bootstrap.Tooltip.getOrCreateInstance(element);
    });
    document.querySelectorAll('[data-photo-crop-editor]').forEach((form) => {
        setupPhotoCropEditor(form);
    });
});

function setupPhotoCropEditor(form) {
    const stage = form.querySelector('[data-photo-crop-stage]');
    const image = form.querySelector('[data-photo-crop-image]');
    const overlay = form.querySelector('[data-photo-crop-overlay]');
    const placeholder = form.querySelector('[data-photo-crop-placeholder]');
    const fileInput = form.querySelector('[data-photo-crop-file]');
    const inputLeft = form.querySelector('[data-photo-crop-input="left"]');
    const inputTop = form.querySelector('[data-photo-crop-input="top"]');
    const inputWidth = form.querySelector('[data-photo-crop-input="width"]');
    const inputHeight = form.querySelector('[data-photo-crop-input="height"]');

    if (!stage || !image || !overlay || !placeholder || !fileInput || !inputLeft || !inputTop || !inputWidth || !inputHeight) {
        return;
    }

    const state = {
        dragging: false,
        anchor: null,
        rect: readRect(),
        objectUrl: null,
    };

    const syncInputs = () => {
        inputLeft.value = String(state.rect.left);
        inputTop.value = String(state.rect.top);
        inputWidth.value = String(state.rect.width);
        inputHeight.value = String(state.rect.height);
    };

    function readRect() {
        const left = Number.parseInt(inputLeft.value || '0', 10);
        const top = Number.parseInt(inputTop.value || '0', 10);
        const width = Number.parseInt(inputWidth.value || '10000', 10);
        const height = Number.parseInt(inputHeight.value || '10000', 10);

        return clampRect({
            left: Number.isFinite(left) ? left : 0,
            top: Number.isFinite(top) ? top : 0,
            width: Number.isFinite(width) ? width : 10000,
            height: Number.isFinite(height) ? height : 10000,
        });
    }

    function clampRect(rect) {
        const left = clamp(rect.left, 0, 10000);
        const top = clamp(rect.top, 0, 10000);
        const maxWidth = 10000 - left;
        const maxHeight = 10000 - top;
        const width = clamp(rect.width, 1, maxWidth || 1);
        const height = clamp(rect.height, 1, maxHeight || 1);

        return {left, top, width, height};
    }

    function clamp(value, minimum, maximum) {
        return Math.min(maximum, Math.max(minimum, value));
    }

    function render() {
        if (image.classList.contains('d-none')) {
            overlay.classList.remove('is-visible');
            return;
        }

        const rect = state.rect;
        overlay.style.left = `${rect.left / 100}%`;
        overlay.style.top = `${rect.top / 100}%`;
        overlay.style.width = `${rect.width / 100}%`;
        overlay.style.height = `${rect.height / 100}%`;
        overlay.classList.toggle('is-visible', rect.width > 0 && rect.height > 0);
    }

    function pointFromEvent(event) {
        const bounds = image.getBoundingClientRect();
        const x = clamp(((event.clientX - bounds.left) / bounds.width) * 10000, 0, 10000);
        const y = clamp(((event.clientY - bounds.top) / bounds.height) * 10000, 0, 10000);

        return {x, y};
    }

    function beginDrag(event) {
        if (image.classList.contains('d-none')) {
            return;
        }

        if (event.button !== 0) {
            return;
        }

        event.preventDefault();
        state.dragging = true;
        state.anchor = pointFromEvent(event);
        state.rect = {
            left: state.anchor.x,
            top: state.anchor.y,
            width: 1,
            height: 1,
        };
        render();
    }

    function showDefaultRect() {
        state.rect = {
            left: 0,
            top: 0,
            width: 10000,
            height: 10000,
        };
        syncInputs();
        render();
    }

    function updatePreviewFromFile(file) {
        if (state.objectUrl !== null) {
            URL.revokeObjectURL(state.objectUrl);
            state.objectUrl = null;
        }

        if (!file) {
            image.src = '';
            image.classList.add('d-none');
            placeholder.classList.remove('d-none');
            overlay.classList.remove('is-visible');
            showDefaultRect();
            return;
        }

        state.objectUrl = URL.createObjectURL(file);
        image.src = state.objectUrl;
        image.classList.remove('d-none');
        placeholder.classList.add('d-none');
    }

    function updateDrag(event) {
        if (!state.dragging || state.anchor === null) {
            return;
        }

        event.preventDefault();
        const point = pointFromEvent(event);
        const left = Math.min(state.anchor.x, point.x);
        const top = Math.min(state.anchor.y, point.y);
        const right = Math.max(state.anchor.x, point.x);
        const bottom = Math.max(state.anchor.y, point.y);

        state.rect = clampRect({
            left: Math.round(left),
            top: Math.round(top),
            width: Math.max(1, Math.round(right - left)),
            height: Math.max(1, Math.round(bottom - top)),
        });
        syncInputs();
        render();
    }

    function endDrag() {
        if (!state.dragging) {
            return;
        }

        state.dragging = false;
        state.anchor = null;
        syncInputs();
        render();
    }

    stage.addEventListener('pointerdown', beginDrag);
    window.addEventListener('pointermove', updateDrag);
    window.addEventListener('pointerup', endDrag);
    window.addEventListener('pointercancel', endDrag);

    fileInput.addEventListener('change', () => {
        const file = fileInput.files && fileInput.files.length > 0 ? fileInput.files[0] : null;
        updatePreviewFromFile(file);
    });

    image.addEventListener('load', () => {
        state.rect = readRect();
        render();
    });

    syncInputs();
    render();
    updatePreviewFromFile(fileInput.files && fileInput.files.length > 0 ? fileInput.files[0] : null);
}
