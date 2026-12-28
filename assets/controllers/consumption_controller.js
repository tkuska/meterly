import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['point', 'controls', 'older', 'newer', 'summary', 'value', 'range', 'warning', 'hint', 'peak'];

    connect() {
        this.narrow = window.matchMedia('(max-width: 575.98px)');
        this.resize = () => this.render(this.pointTargets.length);
        this.narrow.addEventListener('change', this.resize);
        this.element.classList.add('is-chart');
        this.summaryTarget.hidden = this.hintTarget.hidden = false;
        this.resize();
    }

    disconnect() {
        this.narrow.removeEventListener('change', this.resize);
    }

    older() {
        this.render(this.start);
    }

    newer() {
        this.render(this.end + this.size);
    }

    render(end) {
        const points = this.pointTargets;
        this.size = this.narrow.matches ? 6 : 12;
        this.end = Math.min(points.length, end);
        this.start = Math.max(0, this.end - this.size);
        this.controlsTarget.hidden = points.length <= this.size;
        this.olderTarget.disabled = this.start === 0;
        this.newerTarget.disabled = this.end === points.length;

        points.forEach((point, index) => {
            point.hidden = index < this.start || index >= this.end;
            point.setAttribute('aria-pressed', 'false');
        });

        const visible = points.slice(this.start, this.end);
        // All periods of this register have the same decimal scale.
        const amounts = visible.map(point => BigInt(point.dataset.value.replace('.', '') || '0'));
        const peak = amounts.reduce((max, value) => value > max ? value : max, 0n);
        this.peakTarget.hidden = peak === 0n;
        if (peak > 0n) {
            const highest = visible[amounts.indexOf(peak)];
            this.peakTarget.textContent = 'Maks. w widoku ' + highest.querySelector('.chart-amount').textContent;
        }
        visible.forEach((point, index) => {
            const amount = amounts[index];
            const height = peak === 0n ? 0n : amount * 10000n / peak;
            point.style.setProperty('--bar-height', `calc(${height}% / 100)`);
            point.classList.toggle('is-zero', amount === 0n && point.dataset.value !== '');
        });
        this.activate(visible.at(-1));
    }

    select(event) {
        this.activate(event.currentTarget);
    }

    activate(point) {
        this.active?.setAttribute('aria-pressed', 'false');
        this.active = point;
        point.setAttribute('aria-pressed', 'true');
        this.valueTarget.textContent = point.querySelector('.chart-amount').textContent;
        this.rangeTarget.textContent = point.querySelector('.chart-dates').textContent;
        this.warningTarget.textContent = point.dataset.warning;
    }
}
