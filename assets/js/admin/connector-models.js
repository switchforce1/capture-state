// AI connectors: the models suggested for the chosen provider, one click to fill the
// field, which still takes any other one. By delegation: the search replaces the list.

const markChosen = (form) => {
    const model = form.elements.model.value.trim();
    form.querySelectorAll('[data-cs-model]').forEach((button) => {
        button.setAttribute('aria-pressed', button.dataset.csModel === model ? 'true' : 'false');
    });
};

const showProvider = (form) => {
    const provider = form.elements.provider.value;
    form.querySelectorAll('[data-cs-models]').forEach((group) => {
        group.hidden = group.dataset.csModels !== provider;
    });
};

const changeProvider = (form) => {
    showProvider(form);
    // A model suggested for another provider means nothing to this one; a typed one stays.
    if (form.querySelector('[data-cs-models][hidden] [aria-pressed="true"]')) {
        form.elements.model.value = '';
    }
    markChosen(form);
};

export const initConnectorModels = () => {
    const formOf = (element) => element.closest('.ai-connector-form');

    // The browser may bring back the fields as they were left.
    window.addEventListener('pageshow', () => document.querySelectorAll('.ai-connector-form').forEach((form) => {
        markChosen(form);
        showProvider(form);
    }));
    document.addEventListener('change', (event) => {
        if (event.target.matches('.ai-connector-form [name="provider"]')) {
            changeProvider(formOf(event.target));
        }
    });
    document.addEventListener('input', (event) => {
        if (event.target.matches('.ai-connector-form [name="model"]')) {
            markChosen(formOf(event.target));
        }
    });
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-cs-model]');
        if (button) {
            const form = formOf(button);
            form.elements.model.value = button.dataset.csModel;
            markChosen(form);
        }
    });
};
