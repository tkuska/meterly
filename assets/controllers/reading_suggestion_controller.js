import { Controller } from '@hotwired/stimulus';

// Compare decimal strings without converting meter readings to floating point.
function comparable(value) {
    return value.trim().replace(',', '.').replace(/^0+(?=\d)/, '')
        .replace(/(\.\d*?)0+$/, '$1').replace(/\.$/, '');
}

export default class extends Controller {
    static targets = ['update'];

    connect() {
        this.refresh();
    }

    refresh() {
        if (!this.hasUpdateTarget) return;
        const current = this.element.elements.confirmedValue.value;
        this.updateTarget.hidden = comparable(current) === comparable(this.updateTarget.dataset.ocrValue);
    }

    apply() {
        const field = this.element.elements.confirmedValue;
        field.value = this.updateTarget.dataset.ocrValue;
        field.dispatchEvent(new Event('input', { bubbles: true }));
        field.focus();
    }
}
