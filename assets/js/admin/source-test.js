import { t } from './i18n';
import { formatRawData } from './raw-data';

// "Test endpoint" on the source edit and detail pages: the request is sent in the
// background and the preview of the capture opens in a modal. Without the
// modal (or the script), the form leads to the preview page.
const isTestForm = (form) => form.matches('[data-cs-source-test]') || form.querySelector('[data-cs-source-test]') !== null;

export const initSourceTest = () => {
    const modal = document.getElementById('cs-source-test-modal');
    const body = modal?.querySelector('[data-cs-source-test-body]');
    if (!body || !window.bootstrap?.Modal) {
        return;
    }

    let pending = null;
    const run = async (form) => {
        pending?.abort();
        const controller = new AbortController();
        pending = controller;
        body.setAttribute('aria-busy', 'true');
        body.innerHTML = '';
        const loading = document.createElement('p');
        loading.className = 'cs-source-test-loading text-muted mb-0';
        loading.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>';
        loading.append(t('source_test_loading'));
        body.append(loading);
        window.bootstrap.Modal.getOrCreateInstance(modal).show();

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                body: new FormData(form),
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                signal: controller.signal,
            });
            if (!response.ok) {
                throw new Error(String(response.status));
            }
            body.innerHTML = await response.text();
            formatRawData(body);
        } catch (error) {
            if (error.name === 'AbortError') {
                return;
            }
            body.innerHTML = '';
            const alert = document.createElement('div');
            alert.className = 'alert alert-danger mb-0';
            alert.setAttribute('role', 'alert');
            alert.textContent = t('source_test_failed');
            body.append(alert);
        } finally {
            if (pending === controller) {
                pending = null;
                body.removeAttribute('aria-busy');
            }
        }
    };

    // Delegated: the "test again" form of the preview is replaced on each run.
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !isTestForm(form)) {
            return;
        }
        event.preventDefault();
        run(form);
    });

    modal.addEventListener('hidden.bs.modal', () => {
        pending?.abort();
    });
};
