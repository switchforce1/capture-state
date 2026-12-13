// Capture schedules: the frequency form with its preview of the next runs, and
// the detail page's history, refreshed while a run is waiting or in progress.
// The list refreshes itself, see datatable.js.
const PREVIEW_DELAY = 300;
const REFRESH_DELAY = 4000;

const initFrequency = (root) => {
    const preview = root.querySelector('[data-cs-frequency-preview]');
    const form = root.closest('form');
    const timezone = form?.querySelector('[name$="[timezone]"]');
    const inputs = {};
    root.querySelectorAll('[data-frequency-field]').forEach((field) => {
        inputs[field.dataset.frequencyField] = field.querySelector('select, input');
    });
    let timer;
    let pending;

    const showFields = () => {
        root.querySelectorAll('[data-modes]').forEach((field) => {
            field.hidden = field.dataset.modes.split(' ').indexOf(inputs.mode.value) === -1;
        });
    };
    const loadPreview = async () => {
        pending?.abort();
        const controller = new AbortController();
        pending = controller;
        const url = new URL(root.dataset.previewUrl, window.location.href);
        Object.entries(inputs).forEach(([name, input]) => url.searchParams.set(name, input.value));
        url.searchParams.set('timezone', timezone?.value ?? '');
        try {
            const response = await fetch(url, { signal: controller.signal, credentials: 'same-origin' });
            const html = response.ok && !response.redirected ? await response.text() : '';
            if (!controller.signal.aborted) {
                preview.innerHTML = html;
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                preview.replaceChildren();
            }
        }
    };
    const update = () => {
        showFields();
        window.clearTimeout(timer);
        timer = window.setTimeout(loadPreview, PREVIEW_DELAY);
    };

    root.addEventListener('input', update);
    root.addEventListener('change', update);
    timezone?.addEventListener('change', update);
    showFields();
    loadPreview();
};

const initRuns = (runs) => {
    const refresh = async () => {
        if (!runs.querySelector('[data-cs-live]')) {
            return;
        }
        if (!document.hidden) {
            try {
                const response = await fetch(window.location.href, { credentials: 'same-origin' });
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const updated = page.querySelector('[data-cs-runs]');
                if (response.ok && updated) {
                    if (!updated.querySelector('[data-cs-live]')) {
                        // Over: the last run, status and report above changed too.
                        window.location.reload();

                        return;
                    }
                    runs.replaceChildren(...updated.childNodes);
                }
            } catch {
                // The network may come back: try again later.
            }
        }
        window.setTimeout(refresh, REFRESH_DELAY);
    };
    window.setTimeout(refresh, REFRESH_DELAY);
};

export const initSchedule = () => {
    document.querySelectorAll('[data-cs-frequency]').forEach(initFrequency);
    document.querySelectorAll('[data-cs-runs]').forEach(initRuns);
};
