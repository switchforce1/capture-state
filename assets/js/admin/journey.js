// Web journeys (WebJourneyCrudController).
// - Form: the AI connector for a description in plain language, or for code
//   whose self-repair is on (offered in JavaScript only), and the field's
//   example follows the mode.
// - Detail page: while a test waits or runs, its steps and screenshots appear
//   as they come; the block is fetched again until no badge is live. Each
//   screenshot opens enlarged in a viewer that goes through the test's others,
//   and a test that waits or runs can be stopped after a confirmation.
// - Visual regression: a step's "before / after" opens both screenshots in a
//   modal, the new one uncovered by a slider, the highlight of the changes on demand.

const REFRESH_DELAY = 1500;

const initForm = (form) => {
    const script = form.querySelector('[data-cs-journey-script]');
    const connector = form.querySelector('[data-cs-journey-ai]');
    const selfHealRow = form.querySelector('[data-cs-journey-script-only]');
    const selfHeal = form.querySelector('[data-cs-journey-self-heal]');
    const update = () => {
        const mode = form.querySelector('[data-cs-journey-mode] input:checked, input[name$="[mode]"]:checked')?.value;
        const ai = mode === 'ai';
        if (selfHealRow) {
            selfHealRow.hidden = ai;
        }
        if (connector) {
            connector.hidden = !ai && !(selfHeal && selfHeal.checked);
        }
        if (script) {
            script.placeholder = (ai ? script.dataset.placeholderAi : script.dataset.placeholderScript) ?? '';
            // A description reads as prose, code in a monospace font.
            script.classList.toggle('cs-journey-prose', ai);
        }
    };
    form.addEventListener('change', (event) => {
        if (event.target.matches('input[name$="[mode]"], [data-cs-journey-self-heal]')) {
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

// Screenshot viewer (templates/admin/journey/_screenshot_viewer.html.twig): a click on
// a step's thumbnail shows it enlarged with its step, then the buttons and the arrow
// keys go through the other screenshots of the same test. Bound by delegation, since
// the refresh replaces the steps; without Bootstrap, the link opens the image.
const initViewer = (viewer) => {
    const image = viewer.querySelector('[data-cs-journey-viewer-image]');
    const caption = viewer.querySelector('[data-cs-journey-viewer-caption]');
    const position = viewer.querySelector('[data-cs-journey-viewer-position]');
    const open = viewer.querySelector('[data-cs-journey-viewer-open]');
    const buttons = viewer.querySelectorAll('[data-cs-journey-viewer-step]');
    let shots = [];
    let current = 0;
    // Above the admin's layout, like the AI chat panel.
    document.body.append(viewer);

    const show = (index) => {
        current = (index + shots.length) % shots.length;
        const shot = shots[current];
        const thumbnail = shot.querySelector('img');
        image.src = shot.href;
        image.alt = thumbnail?.alt ?? '';
        open.href = shot.href;
        const text = shot.closest('.cs-journey-step')?.querySelector('.cs-journey-step-text');
        caption.replaceChildren(...(text ? [text.cloneNode(true)] : []));
        position.textContent = viewer.dataset.position.replace('__position__', String(current + 1)).replace('__count__', String(shots.length));
        buttons.forEach((button) => { button.hidden = shots.length < 2; });
    };

    document.addEventListener('click', (event) => {
        const shot = event.target.closest('[data-cs-journey-shot]');
        if (!shot || !window.bootstrap?.Modal || event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) {
            return;
        }
        event.preventDefault();
        shots = [...document.querySelectorAll(`[data-cs-journey-shot][data-run="${CSS.escape(shot.dataset.run)}"]`)];
        show(shots.indexOf(shot));
        window.bootstrap.Modal.getOrCreateInstance(viewer).show();
    });
    buttons.forEach((button) => button.addEventListener('click', () => show(current + Number(button.dataset.csJourneyViewerStep))));
    viewer.addEventListener('keydown', (event) => {
        if (shots.length > 1 && (event.key === 'ArrowLeft' || event.key === 'ArrowRight')) {
            event.preventDefault();
            show(current + (event.key === 'ArrowLeft' ? -1 : 1));
        }
    });
    viewer.addEventListener('hidden.bs.modal', () => {
        image.src = 'data:,';
        caption.replaceChildren();
        shots = [];
    });
};

// Stop of a test (templates/admin/journey/_stop_modal.html.twig): the stop form waits for
// the confirmation, then is submitted as it is in the refreshed block by then; a test
// over meanwhile has no form left, and the modal just closes.
const initStop = (modal) => {
    let action = null;
    document.body.append(modal);
    document.addEventListener('submit', (event) => {
        const form = event.target.closest('[data-cs-journey-stop]');
        if (!form || form.dataset.confirmed || !window.bootstrap?.Modal) {
            return;
        }
        event.preventDefault();
        action = form.getAttribute('action');
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
    });
    modal.querySelector('[data-cs-journey-stop-confirm]')?.addEventListener('click', () => {
        const form = [...document.querySelectorAll('[data-cs-journey-stop]')].find((candidate) => candidate.getAttribute('action') === action);
        window.bootstrap.Modal.getOrCreateInstance(modal).hide();
        if (form) {
            form.dataset.confirmed = '1';
            form.requestSubmit();
        }
    });
};

// Before / after of a step (templates/admin/journey/_visual_compare.html.twig), opened by the
// links of the refreshed block, hence bound by delegation; without Bootstrap, the link opens the
// earlier screenshot.
const initCompare = (modal) => {
    const frame = modal.querySelector('.cs-journey-compare-frame');
    const before = modal.querySelector('[data-cs-journey-compare-before]');
    const after = modal.querySelector('[data-cs-journey-compare-after]');
    const title = modal.querySelector('[data-cs-journey-compare-title]');
    const slider = modal.querySelector('[data-cs-journey-compare-slider]');
    const highlight = modal.querySelector('[data-cs-journey-compare-highlight]');
    let link = null;
    document.body.append(modal);

    const place = () => frame.style.setProperty('--cs-compare', `${slider.value}%`);
    const showAfter = () => {
        after.src = highlight.checked && link?.dataset.diff ? link.dataset.diff : (link?.dataset.after ?? 'data:,');
    };

    document.addEventListener('click', (event) => {
        const target = event.target.closest('[data-cs-journey-compare]');
        if (!target || !window.bootstrap?.Modal || event.ctrlKey || event.metaKey || event.shiftKey || event.button !== 0) {
            return;
        }
        event.preventDefault();
        link = target;
        title.textContent = target.dataset.title ?? '';
        before.src = target.dataset.before;
        highlight.checked = false;
        highlight.disabled = !target.dataset.diff;
        slider.value = '50';
        place();
        showAfter();
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
    });
    slider.addEventListener('input', place);
    highlight.addEventListener('change', showAfter);
    modal.addEventListener('hidden.bs.modal', () => {
        before.src = 'data:,';
        after.src = 'data:,';
        link = null;
    });
};

export const initJourney = () => {
    document.querySelectorAll('[data-cs-journey-compare-modal]').forEach(initCompare);
    document.querySelectorAll('[data-cs-journey-viewer]').forEach(initViewer);
    document.querySelectorAll('[data-cs-journey-stop-modal]').forEach(initStop);
    document.querySelectorAll('[data-cs-journey-script]').forEach((script) => {
        if (script.form) {
            initForm(script.form);
        }
    });
    document.querySelectorAll('[data-cs-journey-runs]').forEach(initRuns);
};
