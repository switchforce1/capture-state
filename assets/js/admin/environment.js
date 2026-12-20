// Variables of an environment (templates/form/environment.html.twig): a table
// whose rows hold the collection's real fields, hidden here, and a modal that
// adds or edits one row at a time. Removing a row drops its fields; nothing is
// saved before the environment form is. On the edit page, leaving with unsaved
// changes asks first (guardLeave).

const initVariables = (root) => {
    const rows = root.querySelector('[data-cs-variables-rows]');
    const template = root.querySelector('[data-cs-variables-prototype]');
    const modalElement = root.querySelector('[data-cs-variable-modal]');
    if (!rows || !modalElement || !window.bootstrap?.Modal) {
        return;
    }
    root.classList.add('cs-variables-enhanced');

    // Outside the form: its fields have no name, and no stacking context holds it.
    document.body.append(modalElement);
    const modal = window.bootstrap.Modal.getOrCreateInstance(modalElement);
    const title = modalElement.querySelector('[data-cs-variable-title]');
    const error = modalElement.querySelector('[data-cs-variable-error]');
    const input = (name) => modalElement.querySelector(`[data-cs-variable-field="${name}"]`);
    const pattern = new RegExp(`^(?:${root.dataset.pattern})$`, 'u');
    const max = Number(root.dataset.max) || Infinity;
    let editing = null;
    let next = Math.max(-1, ...[...rows.querySelectorAll('[data-cs-variable]')].map((row) => Number(row.dataset.index) || 0)) + 1;

    const field = (row, name) => row.querySelector(`.cs-variable-input [name$="[${name}]"]:not([type="hidden"])`);
    const entries = () => [...rows.querySelectorAll('[data-cs-variable]')];

    // Hidden fields must not block the submission: the modal and the server check them.
    const relax = (row) => row.querySelectorAll('.cs-variable-input input').forEach((element) => {
        element.removeAttribute('pattern');
        element.required = false;
    });

    const refresh = (row) => {
        const name = field(row, 'name').value.trim();
        const secret = field(row, 'secret').checked;
        row.querySelector('[data-cs-variable-show="name"]').textContent = name === '' ? '' : `{{${name}}}`;
        row.querySelector('[data-cs-variable-show="value"]').textContent = secret ? '••••••' : field(row, 'value').value;
        const badge = row.querySelector('[data-cs-variable-show="secret"]');
        badge.replaceChildren();
        if (secret) {
            const label = document.createElement('span');
            label.className = 'badge badge-secondary';
            label.textContent = root.dataset.secretLabel;
            badge.append(label);
        }
    };

    const changed = () => {
        root.querySelector('[data-cs-variables-empty]').hidden = entries().length > 0;
        root.querySelector('[data-cs-variables-pending]').hidden = false;
        root.dispatchEvent(new CustomEvent('cs:variables-changed', { bubbles: true }));
    };

    // A saved secret keeps its value when the field stays empty.
    const updateSecretHint = () => {
        const kept = editing?.dataset.savedSecret === '1' && input('secret').checked;
        input('value').placeholder = kept ? root.dataset.secretKept : 'https://staging.example.com';
        input('value').type = input('secret').checked ? 'password' : 'text';
    };

    const open = (row) => {
        editing = row;
        title.textContent = row ? root.dataset.titleEdit : root.dataset.titleNew;
        error.hidden = true;
        input('name').value = row ? field(row, 'name').value : '';
        input('value').value = row ? field(row, 'value').value : '';
        input('secret').checked = row ? field(row, 'secret').checked : false;
        updateSecretHint();
        modal.show();
    };

    const fail = (message) => {
        error.textContent = message;
        error.hidden = false;
    };

    const apply = () => {
        const name = input('name').value.trim();
        const value = input('value').value;
        const secret = input('secret').checked;
        if (!pattern.test(name)) {
            fail(root.dataset.errorName);
            input('name').focus();
            return;
        }
        if (entries().some((row) => row !== editing && field(row, 'name').value.trim() === name)) {
            fail(root.dataset.errorTwice);
            input('name').focus();
            return;
        }
        const keepsSecret = editing?.dataset.savedSecret === '1' && field(editing, 'name').value.trim() === name;
        if (secret && value === '' && !keepsSecret) {
            fail(root.dataset.errorSecret);
            input('value').focus();
            return;
        }
        let row = editing;
        if (!row) {
            if (entries().length >= max) {
                fail(root.dataset.errorMax);
                return;
            }
            const html = template.innerHTML.replaceAll(root.dataset.prototypeName, String(next));
            rows.insertAdjacentHTML('beforeend', html);
            row = rows.lastElementChild;
            row.dataset.index = String(next);
            next += 1;
            relax(row);
        }
        // A renamed secret no longer has a saved value.
        if (!keepsSecret) {
            row.dataset.savedSecret = '0';
        }
        field(row, 'name').value = name;
        field(row, 'value').value = value;
        field(row, 'secret').checked = secret;
        refresh(row);
        changed();
        modal.hide();
    };

    root.addEventListener('click', (event) => {
        if (event.target.closest('[data-cs-variable-add]')) {
            open(null);
            return;
        }
        const row = event.target.closest('[data-cs-variable]');
        if (row && event.target.closest('[data-cs-variable-edit]')) {
            open(row);
        } else if (row && event.target.closest('[data-cs-variable-remove]')) {
            row.remove();
            changed();
        }
    });
    rows.addEventListener('dblclick', (event) => {
        const row = event.target.closest('[data-cs-variable]');
        if (row && !event.target.closest('button')) {
            open(row);
        }
    });
    modalElement.querySelector('[data-cs-variable-apply]').addEventListener('click', apply);
    modalElement.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && event.target.matches('input')) {
            event.preventDefault();
            apply();
        }
    });
    input('secret').addEventListener('change', updateSecretHint);
    modalElement.addEventListener('shown.bs.modal', () => input('name').focus());
    modalElement.addEventListener('hidden.bs.modal', () => {
        (editing?.querySelector('[data-cs-variable-edit]') ?? root.querySelector('[data-cs-variable-add]'))?.focus();
    });
    entries().forEach((row) => {
        relax(row);
        refresh(row);
    });
};

// A link followed from the edit page of a saved environment with unsaved
// changes opens the modal: stay, leave without saving, or save then leave.
// Closing the tab or reloading can only get the browser's own warning.
const guardLeave = (root) => {
    const form = root.closest('form.ea-edit-form');
    const leaveElement = root.querySelector('[data-cs-variables-leave]');
    if (!form || !leaveElement || !window.bootstrap?.Modal) {
        return;
    }
    document.body.append(leaveElement);
    const leave = window.bootstrap.Modal.getOrCreateInstance(leaveElement);
    const error = leaveElement.querySelector('[data-cs-leave-error]');
    const saveButton = leaveElement.querySelector('[data-cs-leave-save]');
    let dirty = false;
    let destination = null;

    form.addEventListener('cs:variables-changed', () => { dirty = true; });
    form.addEventListener('input', () => { dirty = true; });
    form.addEventListener('change', () => { dirty = true; });
    // Saving with the page's own buttons leaves on purpose.
    form.addEventListener('submit', () => { dirty = false; });
    window.addEventListener('beforeunload', (event) => {
        if (dirty) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    document.addEventListener('click', (event) => {
        const link = event.target.closest('a[href]');
        if (!dirty || !link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey
            || link.target === '_blank' || link.hasAttribute('download') || link.closest('.modal')) {
            return;
        }
        const url = new URL(link.href, window.location.href);
        if (!/^https?:$/.test(url.protocol) || (url.pathname === window.location.pathname && url.search === window.location.search)) {
            return;
        }
        event.preventDefault();
        destination = url.href;
        error.hidden = true;
        leave.show();
    }, true);

    const go = () => {
        dirty = false;
        // EasyAdmin's own warning (DirtyForm) would ask again.
        window.onbeforeunload = null;
        window.location.assign(destination);
    };
    leaveElement.querySelector('[data-cs-leave-discard]').addEventListener('click', go);

    // Saved like "Save and continue": EasyAdmin redirects after a valid form,
    // and renders it again with its errors otherwise, which the page then shows.
    saveButton.addEventListener('click', async () => {
        const submitter = [...form.elements].find((element) => element.type === 'submit' && element.value === 'saveAndContinue')
            ?? [...form.elements].find((element) => element.type === 'submit');
        const data = new FormData(form);
        if (submitter?.name) {
            data.set(submitter.name, submitter.value);
        }
        saveButton.disabled = true;
        try {
            // Only the redirect is wanted, not the page it leads to.
            const response = await fetch(form.action || window.location.href, { method: 'POST', body: data, credentials: 'same-origin', redirect: 'manual' });
            if (response.type === 'opaqueredirect') {
                go();
                return;
            }
            if (response.status === 422 && submitter) {
                leave.hide();
                form.requestSubmit(submitter);
                return;
            }
            error.hidden = false;
        } catch {
            error.hidden = false;
        } finally {
            saveButton.disabled = false;
        }
    });
};

export const initEnvironment = () => {
    document.querySelectorAll('[data-cs-variables]').forEach((root) => {
        initVariables(root);
        guardLeave(root);
    });
};
