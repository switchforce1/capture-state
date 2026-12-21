// Scenarios (ScenarioCrudController).
// - Form: each step shows the field of its kind, a journey or a source, and
//   examples of the values it may hand on; the warning of the shared session
//   stands out while the box is ticked.
// - Detail page: while a run waits or runs, its steps appear as they end; the
//   block is fetched again until no badge is live.

const REFRESH_DELAY = 2000;

const initForm = (form) => {
    const shared = form.querySelector('[data-cs-scenario-shared]');
    const update = () => {
        form.querySelectorAll('.cs-scenario-step').forEach((step) => {
            const kind = step.querySelector('input[name$="[kind]"]:checked')
                ?? step.querySelector('input[name$="[kind]"][value="journey"]');
            if (kind && !kind.checked) {
                kind.checked = true;
            }
            step.querySelectorAll('[data-scenario-for]').forEach((row) => {
                row.hidden = row.dataset.scenarioFor !== kind?.value;
            });
            // What a step hands on is read differently from a capture and from a journey.
            const extractions = step.querySelector('[data-cs-extractions]');
            if (extractions) {
                extractions.placeholder = kind?.value === 'capture' ? extractions.dataset.placeholderCapture : extractions.dataset.placeholderJourney;
            }
        });
        if (shared) {
            shared.classList.toggle('is-on', shared.querySelector('input[type="checkbox"]')?.checked === true);
        }
    };
    form.addEventListener('change', update);
    // Steps are added by EasyAdmin's collection script.
    new MutationObserver(update).observe(form, { childList: true, subtree: true });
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
                const updated = page.querySelector('[data-cs-scenario-runs]');
                if (response.ok && updated) {
                    // Keep the runs the user opened or closed as they are.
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

export const initScenario = () => {
    const step = document.querySelector('[data-cs-scenario-shared]');
    if (step?.closest('form')) {
        initForm(step.closest('form'));
    }
    document.querySelectorAll('[data-cs-scenario-runs]').forEach(initRuns);
};
