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
        // Not known to be valid until the new preview comes.
        preview.querySelector('[data-frequency-text], [data-frequency-error]')?.remove();
        window.clearTimeout(timer);
        timer = window.setTimeout(loadPreview, PREVIEW_DELAY);
    };

    root.addEventListener('input', update);
    root.addEventListener('change', update);
    timezone?.addEventListener('change', update);
    showFields();
    loadPreview();
};

// Shows the fields of the chosen target and comparison, and loads the captures
// that can serve as a reference.
const initTarget = (form) => {
    const rows = [...form.querySelectorAll('[data-schedule-for]')];
    const checked = (name) => form.querySelector(`[name$="[${name}]"]:checked`)?.value;

    const loadReferences = async (row, targetId) => {
        const select = row.querySelector('[data-cs-reference]');
        if (row.dataset.loadedFor === targetId) {
            return;
        }
        row.dataset.loadedFor = targetId;
        const current = select.selectedOptions[0];
        const keep = row.dataset.ready === undefined && current?.value ? current : null;
        row.dataset.ready = 'true';
        const placeholder = new Option(targetId ? select.dataset.loading : select.dataset.placeholder, '');
        select.replaceChildren(placeholder, ...(keep ? [keep] : []));
        if (!targetId) {
            return;
        }
        try {
            const url = new URL(row.dataset.scheduleReference, window.location.href);
            url.searchParams.set('id', targetId);
            const response = await fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } });
            if (!response.ok) {
                throw new Error('References unavailable');
            }
            const options = await response.json();
            if (row.dataset.loadedFor !== targetId) {
                return;
            }
            select.append(...options
                .filter(({ value }) => value !== keep?.value)
                .map(({ value, label }) => new Option(label, value)));
            placeholder.textContent = options.length > 0 || keep ? select.dataset.placeholder : select.dataset.empty;
        } catch {
            if (row.dataset.loadedFor === targetId) {
                placeholder.textContent = select.dataset.placeholder;
                // Asked again at the next change.
                delete row.dataset.loadedFor;
            }
        }
    };

    const update = () => {
        const target = checked('targetType');
        // Only a source can be compared with another source.
        const otherSource = form.querySelector('[name$="[comparisonMode]"][value="source"]');
        if (otherSource) {
            otherSource.closest('.form-check').hidden = target !== 'source';
            if (otherSource.checked && target !== 'source') {
                form.querySelector('[name$="[comparisonMode]"][value="previous"]').checked = true;
            }
        }
        // Environments are those of a collection, captured alone or through one of its sources.
        const captured = target === 'source' || target === 'collection';
        const otherEnvironment = form.querySelector('[name$="[comparisonMode]"][value="environment"]');
        if (otherEnvironment) {
            otherEnvironment.closest('.form-check').hidden = !captured;
            if (otherEnvironment.checked && !captured) {
                form.querySelector('[name$="[comparisonMode]"][value="previous"]').checked = true;
            }
        }
        const mode = checked('comparisonMode');
        const withReference = mode === 'reference';
        rows.forEach((row) => {
            const isReference = row.dataset.scheduleReference !== undefined;
            const isCompared = row.dataset.scheduleCompared !== undefined;
            if (row.dataset.scheduleFor === 'captured') {
                row.hidden = !captured || (row.dataset.scheduleComparedEnvironment !== undefined && mode !== 'environment');

                return;
            }
            row.hidden = row.dataset.scheduleFor !== target || (isReference && !withReference) || (isCompared && mode !== 'source');
            if (isReference && !row.hidden) {
                const input = form.querySelector(`select[name$="[${target === 'source' ? 'source' : 'sourceGroup'}]"]`);
                loadReferences(row, input?.value ?? '');
            }
        });
    };
    form.addEventListener('change', update);
    update();
};

// Step-by-step form: one fieldset at a time, each checked before the next one,
// then a summary. The server validates everything again when saving.
const initWizard = (wizard) => {
    const steps = [...document.querySelectorAll('.cs-wizard-step')];
    const form = steps[0]?.closest('form');
    const save = document.querySelector('.page-actions .action-saveAndReturn');
    if (!form || !save) {
        return;
    }
    const messages = JSON.parse(wizard.dataset.messages);
    initChecks(form, messages);
    const nav = wizard.querySelector('[data-cs-wizard-steps]');
    const summary = wizard.querySelector('[data-cs-wizard-summary]');
    const footer = wizard.querySelector('[data-cs-wizard-footer]');
    const error = footer.querySelector('[data-cs-wizard-error]');
    const last = steps.length - 1;
    let current = 0;
    let moving = false;

    const field = (name) => form.querySelector(`[name$="[${name}]"]`);
    const checked = (name) => form.querySelector(`[name$="[${name}]"]:checked`);
    const choiceText = (input) => input?.labels?.[0]?.textContent.trim() ?? '';
    const selectText = (select) => select?.selectedOptions[0]?.textContent.trim() ?? '';
    const targetField = () => ({ source: 'source', journey: 'webJourney', scenario: 'scenario' }[checked('targetType')?.value] ?? 'sourceGroup');
    // A journey or a scenario is run, not captured: comparison, verifications and analysis do not apply.
    const testTarget = () => ['journey', 'scenario'].indexOf(checked('targetType')?.value) !== -1;
    const skipped = (index) => testTarget() && /\bcs-wizard-step-(comparison|checks|ai)\b/.test(steps[index]?.className ?? '');
    const following = (index, direction) => {
        let step = index + direction;
        while (step > 0 && step < last && skipped(step)) {
            step += direction;
        }

        return step;
    };
    const referenceField = () => field(targetField() === 'source' ? 'referenceSnapshot' : 'referenceGroupSnapshot');

    const checks = [
        () => {
            if (field('name').value.trim() === '') {
                return messages.name;
            }

            return field(targetField()).value === '' ? messages[targetField()] : '';
        },
        // The text only comes with a valid and not too frequent expression. The
        // preview may still be on its way: wait a little for its verdict.
        async () => {
            for (let wait = 0; wait < 30 && !form.querySelector('[data-frequency-text], [data-frequency-error]'); wait += 1) {
                await new Promise((resolve) => { window.setTimeout(resolve, 100); });
            }

            return form.querySelector('[data-frequency-text]') ? '' : messages.frequency;
        },
        () => {
            const mode = checked('comparisonMode')?.value;
            if (mode === 'environment') {
                const compared = field('comparedEnvironment').value;
                if (compared === '') {
                    return messages.comparedEnvironment;
                }

                return compared === field('environment').value ? messages.comparedEnvironmentSame : '';
            }
            if (mode === 'source') {
                const compared = field('comparedSource').value;
                if (compared === '') {
                    return messages.comparedSource;
                }

                return compared === field('source').value ? messages.comparedSourceSame : '';
            }

            return mode === 'reference' && referenceField().value === '' ? messages.reference : '';
        },
        () => {
            for (const rule of checkItems(form).map(ruleOf)) {
                if (rule.kind === 'ai' && rule.value === '') {
                    return messages.checkAi;
                }
                if (rule.kind === 'js' && rule.value === '') {
                    return messages.checkJs;
                }
                if (rule.kind === 'schema' && rule.value !== '' && !isJson(rule.value)) {
                    return messages.checkSchema;
                }
                if (rule.kind === 'js' || rule.kind === 'schema') {
                    continue;
                }
                if (rule.kind === 'path' && rule.target === 'content' && rule.path === '') {
                    return messages.checkPath;
                }
                if (rule.kind === 'path' && rule.target === 'header' && rule.path === '') {
                    return messages.checkHeader;
                }
                if (rule.kind === 'path' && !unary(rule.operator) && rule.value === '') {
                    return messages.checkValue;
                }
                if ((rule.operator === 'gte' || rule.operator === 'lte') && rule.kind === 'path' && Number.isNaN(Number(rule.value))) {
                    return messages.checkNumber;
                }
            }

            return '';
        },
        () => (needsScheduleConnector(form) && field('aiConnectorId')?.value === '' ? messages.connector : ''),
    ];

    const fillSummary = () => {
        const target = field(targetField());
        const preview = form.querySelector('[data-cs-frequency-preview] ol');
        const comparison = checked('comparisonMode');
        const comparedWith = { reference: referenceField(), source: field('comparedSource'), environment: field('comparedEnvironment') }[comparison?.value];
        const values = {
            name: field('name').value.trim(),
            target: `${choiceText(checked('targetType'))} : ${selectText(target)}${field('environment')?.value ? ` · ${selectText(field('environment'))}` : ''}`,
            frequency: form.querySelector('[data-frequency-text]')?.textContent.trim() ?? '',
            timezone: selectText(field('timezone')),
            comparison: comparedWith
                ? `${choiceText(comparison)} : ${selectText(comparedWith)}`
                : choiceText(comparison),
        };
        const analysis = field('aiAnalysis');
        // The connector is kept only when the analysis or an AI rule without its own connector uses it.
        const connector = needsScheduleConnector(form) && field('aiConnectorId')?.value ? selectText(field('aiConnectorId')) : '';
        values.ai = analysis?.checked
            ? [choiceText(checked('aiMode')), connector].filter(Boolean).join(' · ')
            : [messages.aiOff, connector].filter(Boolean).join(' · ');
        Object.entries(values).forEach(([name, value]) => {
            summary.querySelector(`[data-summary="${name}"]`).textContent = value;
        });
        const rules = checkItems(form).map(ruleOf).filter((rule) => rule.path || rule.value || rule.kind === 'schema' || (rule.kind === 'path' && rule.target !== 'content'));
        const list = document.createElement('ol');
        list.append(...rules.map((rule) => {
            const item = document.createElement('li');
            if (rule.kind === 'ai') {
                item.textContent = `${messages.aiRule} : ${rule.value}${rule.connector ? ` (${rule.connectorText})` : ''}`;
            } else if (rule.kind === 'schema') {
                item.textContent = `${messages.schemaRule} : ${rule.value === '' ? messages.schemaOfSource : messages.schemaTyped}`;
            } else if (rule.kind === 'js') {
                const code = document.createElement('code');
                code.textContent = rule.value.length > 100 ? `${rule.value.slice(0, 99)}…` : rule.value;
                item.append(`${messages.jsRule} : `, code);
            } else {
                const subject = {
                    status: messages.statusText,
                    duration: messages.durationText,
                    size: messages.sizeText,
                    header: `${messages.headerText} ${rule.path}`,
                }[rule.target] ?? rule.path;
                item.textContent = [subject, rule.operatorText, unary(rule.operator) ? '' : `« ${rule.value} »`].filter(Boolean).join(' ');
            }

            return item;
        }));
        summary.querySelector('[data-summary="checks"]').replaceChildren(rules.length > 0 ? list : messages.checksNone);
        summary.querySelector('[data-summary="runs"]').replaceChildren(...(preview ? [preview.cloneNode(true)] : []));
        ['comparison', 'checks', 'ai'].forEach((name) => {
            summary.querySelector(`[data-summary="${name}"]`).parentElement.hidden = testTarget();
        });
    };

    const show = (index, message = '', focus = true) => {
        current = index;
        steps.forEach((step, position) => {
            step.hidden = position !== index;
        });
        nav.querySelectorAll('button').forEach((button, position) => {
            button.closest('li').hidden = skipped(position);
            button.classList.toggle('is-done', position < index);
            if (position === index) {
                button.setAttribute('aria-current', 'step');
            } else {
                button.removeAttribute('aria-current');
            }
        });
        footer.querySelector('[data-cs-wizard-previous]').hidden = index === 0;
        footer.querySelector('[data-cs-wizard-next]').hidden = index === last;
        footer.querySelector('[data-cs-wizard-save]').hidden = index !== last;
        error.textContent = message;
        if (index === last) {
            fillSummary();
        }
        if (focus) {
            nav.querySelector('[aria-current]').focus();
        }
    };
    // Goes back freely; going forward stops at the first incomplete step.
    const goTo = async (index) => {
        if (moving) {
            return;
        }
        moving = true;
        let target = index;
        let message = '';
        for (let step = current; step < index && !message; step += 1) {
            message = skipped(step) ? '' : await checks[step]();
            target = message ? step : index;
        }
        moving = false;
        show(target, message, target !== current);
    };

    form.prepend(nav);
    (steps[last].querySelector('.form-fieldset-body') ?? steps[last]).prepend(summary);
    form.append(footer);
    document.body.classList.add('cs-wizard-active');

    [nav, summary].forEach((element) => element.addEventListener('click', (event) => {
        const step = event.target.closest('[data-step]')?.dataset.step;
        if (step !== undefined) {
            goTo(Number(step));
        }
    }));
    footer.querySelector('[data-cs-wizard-previous]').addEventListener('click', () => show(following(current, -1)));
    footer.querySelector('[data-cs-wizard-next]').addEventListener('click', () => goTo(following(current, 1)));
    // The steps listed depend on the target.
    form.addEventListener('change', (event) => {
        if (event.target.matches('[name$="[targetType]"]')) {
            nav.querySelectorAll('button').forEach((button, position) => {
                button.closest('li').hidden = skipped(position);
            });
        }
    });
    footer.querySelector('[data-cs-wizard-save]').addEventListener('click', () => save.click());
    // Enter in a field moves on instead of saving an unfinished schedule.
    form.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && event.target.matches('input') && current !== last) {
            event.preventDefault();
            goTo(following(current, 1));
        }
    });
    form.addEventListener('input', () => {
        error.textContent = '';
    });

    // After a refused save, open the first step with an error.
    const invalid = steps.findIndex((step, index) => !skipped(index) && step.querySelector('.invalid-feedback, .has-error'));
    show(Math.max(invalid, 0), '', false);
};

// Verifications and AI step: shows the fields each rule and option uses.
// Rules are added by EasyAdmin's collection script, so everything is delegated.
const checkItems = (form) => [...form.querySelectorAll('.cs-wizard-step-checks .field-collection-item, [data-check-for]')]
    .map((element) => element.closest('.field-collection-item') ?? element.parentElement)
    .filter((item, index, items) => items.indexOf(item) === index && item.querySelector('[name$="[kind]"]'));

const ruleOf = (item) => ({
    kind: item.querySelector('[name$="[kind]"]:checked')?.value ?? 'path',
    target: item.querySelector('[name$="[target]"]')?.value || 'content',
    path: item.querySelector('[name$="[path]"]')?.value.trim() ?? '',
    connector: item.querySelector('[name$="[connector]"]')?.value ?? '',
    connectorText: item.querySelector('[name$="[connector]"]')?.selectedOptions[0]?.textContent.trim() ?? '',
    operator: item.querySelector('[name$="[operator]"]')?.value ?? '',
    operatorText: item.querySelector('[name$="[operator]"]')?.selectedOptions[0]?.textContent.trim() ?? '',
    value: item.querySelector('[name$="[value]"]')?.value.trim() ?? '',
});
const unary = (operator) => operator === 'exists' || operator === 'missing';
const isJson = (text) => {
    try {
        JSON.parse(text);

        return true;
    } catch {
        return false;
    }
};
// The analysis and the AI rules without a connector of their own use the schedule's.
const needsScheduleConnector = (form) => form.querySelector('[name$="[aiAnalysis]"]')?.checked
    || checkItems(form).map(ruleOf).some((rule) => rule.kind === 'ai' && rule.connector === '');
// Only when it changes: the observer of initChecks would otherwise call update forever.
const setText = (element, text) => {
    if (element && element.textContent !== text) {
        element.textContent = text;
    }
};

const initChecks = (form, messages) => {
    const update = () => {
        checkItems(form).forEach((item) => {
            const kind = item.querySelector('[name$="[kind]"]:checked') ?? item.querySelector('[name$="[kind]"][value="path"]');
            if (kind && !kind.checked) {
                kind.checked = true;
            }
            const rule = ruleOf(item);
            item.querySelectorAll('[data-check-for]').forEach((row) => {
                row.hidden = row.dataset.checkFor !== rule.kind;
            });
            // The status, the response time and the size have no path; a header is named in the path field.
            const pathRow = item.querySelector('[data-check-path]');
            if (pathRow) {
                pathRow.hidden = rule.kind !== 'path' || ['status', 'duration', 'size'].indexOf(rule.target) !== -1;
                const header = rule.target === 'header';
                setText(pathRow.querySelector('label'), header ? messages.headerLabel : messages.pathLabel);
                const help = pathRow.querySelector('.form-help, .form-text');
                if (help) {
                    help.hidden = header;
                }
                const input = pathRow.querySelector('input');
                const placeholder = header ? messages.headerPlaceholder : 'data.items[0].status';
                if (input && input.placeholder !== placeholder) {
                    input.placeholder = placeholder;
                }
            }
            const valueRow = item.querySelector('[data-check-value]');
            if (valueRow) {
                valueRow.hidden = rule.kind === 'path' && unary(rule.operator);
                const labels = { ai: messages.ruleLabel, js: messages.codeLabel, schema: messages.schemaLabel };
                setText(valueRow.querySelector('label'), labels[rule.kind] ?? messages.valueLabel);
                const input = valueRow.querySelector('textarea');
                const placeholders = { ai: messages.rulePlaceholder, js: messages.codePlaceholder, schema: messages.schemaPlaceholder };
                const placeholder = placeholders[rule.kind] ?? '';
                if (input.placeholder !== placeholder) {
                    input.placeholder = placeholder;
                }
                const rows = { ai: 2, js: 8, schema: 8 }[rule.kind] ?? 1;
                if (input.rows !== rows) {
                    input.rows = rows;
                }
                const maxLength = Number({ js: input.dataset.codeMaxlength, schema: input.dataset.schemaMaxlength }[rule.kind] ?? input.dataset.maxlength);
                if (maxLength > 0 && input.maxLength !== maxLength) {
                    input.maxLength = maxLength;
                }
                input.classList.toggle('cs-check-code-input', rule.kind === 'js' || rule.kind === 'schema');
                const help = valueRow.querySelector('.form-help, .form-text');
                if (help) {
                    help.hidden = rule.kind !== 'js' && rule.kind !== 'schema';
                    if (!help.hidden) {
                        setText(help, rule.kind === 'js' ? messages.codeHelp : messages.schemaHelp);
                    }
                }
            }
        });

        const compare = form.querySelector('[name$="[comparisonMode]"]:checked')?.value;
        const analysis = form.querySelector('[name$="[aiAnalysis]"]');
        if (analysis) {
            analysis.disabled = compare === 'none';
            if (analysis.disabled) {
                analysis.checked = false;
            }
            const mode = form.querySelector('[data-ai-mode]');
            if (mode) {
                mode.hidden = !analysis.checked;
            }
        }
    };
    form.addEventListener('change', update);
    form.addEventListener('input', (event) => {
        if (event.target.matches('[name$="[operator]"]')) {
            update();
        }
    });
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
    const target = document.querySelector('[data-schedule-for]');
    if (target) {
        initTarget(target.closest('form'));
    }
    document.querySelectorAll('[data-cs-wizard]').forEach(initWizard);
    document.querySelectorAll('[data-cs-runs]').forEach(initRuns);
};
