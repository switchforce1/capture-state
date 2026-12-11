import  '../styles/admin.css'
import '../styles/admin/themes.css';
import { initThemePicker } from './admin/theme';
import { t, tPlural } from './admin/i18n';

initThemePicker();

const formatRawData = () => {
    const field = document.querySelector('.snapshot-raw-data');
    const code = field?.querySelector('.snapshot-raw-data-content');
    if (!code) {
        return;
    }

    const rawValue = JSON.parse(code.dataset.rawResponse);
    try {
        code.textContent = JSON.stringify(JSON.parse(rawValue), null, 2);
    } catch {
        code.textContent = rawValue;
    }

    const copyButton = document.createElement('button');
    copyButton.type = 'button';
    copyButton.className = 'snapshot-copy-button';
    copyButton.textContent = t('copy_response');
    copyButton.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(rawValue);
            copyButton.textContent = t('copied');
            window.setTimeout(() => {
                copyButton.textContent = t('copy_response');
            }, 1500);
        } catch {
            copyButton.textContent = t('copy_failed');
        }
    });
    field.querySelector('.field-label')?.append(copyButton);
};

formatRawData();

document.addEventListener('show.bs.collapse', (event) => {
    const openedPanel = event.target;
    if (!openedPanel.matches('.field-collection .accordion-collapse')) {
        return;
    }

    const collection = openedPanel.closest('.field-collection');
    collection.querySelectorAll('.accordion-collapse.show').forEach((panel) => {
        if (panel !== openedPanel) {
            window.bootstrap.Collapse.getOrCreateInstance(panel).hide();
        }
    });
});
const searchForm = document.querySelector('[data-ai-search]');
if (searchForm) {
    const input = searchForm.elements.q;
    const results = document.querySelector('[data-ai-results]');
    const status = document.querySelector('[data-ai-search-status]');
    let timer;
    let pendingRequest;

    input.addEventListener('input', () => {
        window.clearTimeout(timer);
        pendingRequest?.abort();
        results.removeAttribute('aria-busy');
        const query = input.value.trim();
        status.textContent = query.length > 0 && query.length < 3
            ? t('search_min_chars')
            : '';
        if (query.length > 0 && query.length < 3) {
            return;
        }

        timer = window.setTimeout(async () => {
            const controller = new AbortController();
            pendingRequest = controller;
            const url = new URL(searchForm.action);
            url.searchParams.set('q', query);
            results.setAttribute('aria-busy', 'true');
            status.textContent = t('searching');
            try {
                const response = await fetch(url, { signal: controller.signal });
                if (!response.ok) {
                    throw new Error('Search failed');
                }
                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                const updatedResults = page.querySelector('[data-ai-results]');
                if (!updatedResults) {
                    throw new Error('Missing results');
                }
                if (controller.signal.aborted) {
                    return;
                }
                results.replaceChildren(...updatedResults.childNodes);
                window.history.replaceState(null, '', url);
                const count = results.querySelectorAll('.ai-connector').length;
                status.textContent = tPlural('connectors_found', count);
            } catch (error) {
                if (error.name !== 'AbortError') {
                    status.textContent = t('search_unavailable');
                }
            } finally {
                if (pendingRequest === controller) {
                    results.removeAttribute('aria-busy');
                }
            }
        }, 300);
    });
}

document.querySelector('[data-source-filters]')?.addEventListener('formdata', ({ target, formData }) => {
    for (const field of target.querySelectorAll('[data-filter-name]')) {
        const name = field.dataset.filterName;
        const keys = [...formData.keys()].filter((key) => key.startsWith(name + '['));
        const hasValue = keys.some((key) => !key.startsWith(name + '[comparison]')
            && formData.getAll(key).some((value) => value.trim() !== ''));
        if (!hasValue) {
            keys.forEach((key) => formData.delete(key));
        }
    }
});
