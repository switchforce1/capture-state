// Web journeys (WebJourneyCrudController).
// - Form: the AI connector only for a description in plain language, and the
//   field's example follows the mode.
// - Detail page: while a test waits or runs, its steps and screenshots appear
//   as they come; the block is fetched again until no badge is live.

const REFRESH_DELAY = 1500;

const initForm = (form) => {
    const script = form.querySelector('[data-cs-journey-script]');
    const connector = form.querySelector('[data-cs-journey-ai]');
    const update = () => {
        const mode = form.querySelector('[data-cs-journey-mode] input:checked, input[name$="[mode]"]:checked')?.value;
        const ai = mode === 'ai';
        if (connector) {
            connector.hidden = !ai;
        }
        if (script) {
            script.placeholder = (ai ? script.dataset.placeholderAi : script.dataset.placeholderScript) ?? '';
            // A description reads as prose, code in a monospace font.
            script.classList.toggle('cs-journey-prose', ai);
        }
    };
    form.addEventListener('change', (event) => {
        if (event.target.matches('input[name$="[mode]"]')) {
            update();
        }
    });
    update();
};

const initRuns = (runs) => {
    const refresh = async () => {
        if (!runs.querySelector('[data-cs-live]')) {
            return;
        }
        if (!document.hidden) {
            try {
                const response = await fetch(window.location.href, { credentials: 'same-origin', headers: { Accept: 'text/html' } });
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const updated = page.querySelector('[data-cs-journey-runs]');
                if (response.ok && updated) {
                    // Keep the tests the user opened or closed as they are.
                    const open = new Map([...runs.querySelectorAll('li[id^="run-"] > details')].map((details) => [details.parentElement.id, details.open]));
                    updated.querySelectorAll('li[id^="run-"] > details').forEach((details) => {
                        if (open.has(details.parentElement.id)) {
                            details.open = open.get(details.parentElement.id);
                        }
                    });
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

export const initJourney = () => {
    document.querySelectorAll('[data-cs-journey-script]').forEach((script) => {
        if (script.form) {
            initForm(script.form);
        }
    });
    document.querySelectorAll('[data-cs-journey-runs]').forEach(initRuns);
};
