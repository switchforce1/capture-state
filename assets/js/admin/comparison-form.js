// Comparison pages. Form: each capture list shows the captures of the source chosen for
// it. The second source is optional and defaults to the first one.
const loadCaptures = async (row, sourceId) => {
    const select = row.querySelector('[data-cs-reference]');
    if (!select || row.dataset.loadedFor === sourceId) {
        return;
    }
    const firstLoad = row.dataset.loadedFor === undefined;
    row.dataset.loadedFor = sourceId;
    // The capture rendered with the page (edit, or a form sent back with errors) stays selected.
    const current = select.selectedOptions[0];
    const keep = firstLoad && current?.value ? current : null;
    const placeholder = new Option(sourceId ? select.dataset.loading : select.dataset.placeholder, '');
    select.replaceChildren(placeholder, ...(keep ? [keep] : []));
    if (keep) {
        keep.selected = true;
    }
    if (!sourceId || select.disabled) {
        placeholder.textContent = select.dataset.placeholder;
        return;
    }
    try {
        const url = new URL(row.dataset.optionsUrl, window.location.href);
        url.searchParams.set('id', sourceId);
        const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
        if (!response.ok) {
            throw new Error('Captures unavailable');
        }
        const options = await response.json();
        if (row.dataset.loadedFor !== sourceId) {
            return;
        }
        select.append(...options
            .filter(({ value }) => value !== keep?.value)
            .map(({ value, label }) => new Option(label, value)));
        placeholder.textContent = options.length > 0 || keep ? select.dataset.placeholder : select.dataset.empty;
    } catch {
        if (row.dataset.loadedFor === sourceId) {
            placeholder.textContent = select.dataset.placeholder;
            // Asked again at the next change.
            delete row.dataset.loadedFor;
        }
    }
};

export const initComparisonForm = () => {
    const sourceSelect = (side) => document.querySelector(`[data-compare-source="${side}"] select`);
    const captureRow = (side) => document.querySelector(`[data-compare-snapshot="${side}"]`);
    const first = sourceSelect('1');
    if (!first || !captureRow('1')) {
        return;
    }
    const second = sourceSelect('2');

    const refresh = () => {
        loadCaptures(captureRow('1'), first.value);
        loadCaptures(captureRow('2'), second?.value || first.value);
    };
    // Tom Select, used by EasyAdmin for these lists, sends "change" on the original select.
    first.addEventListener('change', refresh);
    second?.addEventListener('change', refresh);
    refresh();
};

// Detail page of a comparison not computed yet: offers to compute it right away.
export const showComputePrompt = () => {
    const show = () => {
        const modal = document.querySelector('#comparison-compute[data-cs-autoshow]');
        if (modal && window.bootstrap?.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(modal).show();
        }
    };
    // Bootstrap comes with EasyAdmin's own script, which may run after this one.
    if (document.readyState === 'complete') {
        show();
    } else {
        window.addEventListener('load', show, { once: true });
    }
};
