import './styles/app.css';
import { Application } from '@hotwired/stimulus';
import CaptureController from './controllers/capture_controller.js';

Application.start().register('capture', CaptureController);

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
});
