import  '../styles/admin.css'
import '../styles/admin/themes.css';
import { initThemePicker } from './admin/theme';
import { initDashboard } from './admin/dashboard';
import { t, tPlural } from './admin/i18n';

initThemePicker();
initDashboard();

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

// AI analysis: the provider can take a while to answer the form, so the page
// shows a waiting screen with the elapsed time and blocks a second submission.
const initAiAnalysisProgress = () => {
    const form = document.querySelector('[data-ai-analysis-form]');
    if (!form) {
        return;
    }

    const overlay = document.createElement('div');
    overlay.className = 'cs-ai-progress';
    overlay.hidden = true;
    overlay.setAttribute('role', 'status');
    overlay.setAttribute('aria-live', 'polite');
    overlay.innerHTML = `
        <div class="cs-ai-progress-card">
            <div class="cs-ai-progress-orb" aria-hidden="true"><span></span><span></span><span></span><i class="fa fa-robot"></i></div>
            <h2 class="cs-ai-progress-title"></h2>
            <p class="cs-ai-progress-text"></p>
            <div class="cs-ai-progress-bar" aria-hidden="true"><span></span></div>
            <p class="cs-ai-progress-elapsed"><span class="cs-ai-progress-elapsed-label"></span> <strong>0:00</strong></p>
        </div>`;
    overlay.querySelector('.cs-ai-progress-title').textContent = t('ai_running_title');
    overlay.querySelector('.cs-ai-progress-text').textContent = t('ai_running_text');
    overlay.querySelector('.cs-ai-progress-elapsed-label').textContent = `${t('ai_running_elapsed')} :`;
    document.body.append(overlay);

    const elapsed = overlay.querySelector('.cs-ai-progress-elapsed strong');
    let timer = null;
    let running = false;

    const stop = () => {
        running = false;
        clearInterval(timer);
        overlay.hidden = true;
        document.body.classList.remove('cs-ai-running');
        form.querySelectorAll('[data-ai-analysis-submit]').forEach((button) => {
            button.disabled = false;
            if (button.dataset.label) {
                button.innerHTML = button.dataset.label;
            }
        });
    };

    form.addEventListener('submit', (event) => {
        if (running) {
            event.preventDefault();
            return;
        }
        running = true;

        const button = form.querySelector('[data-ai-analysis-submit]');
        if (button) {
            button.dataset.label = button.innerHTML;
            button.innerHTML = `<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${t('ai_running_button')}`;
            // Disabled after the browser has taken the submission into account.
            setTimeout(() => { button.disabled = true; });
        }
        form.closest('body')?.querySelectorAll('.modal.show').forEach((modal) => {
            modal.classList.remove('show');
            modal.style.display = 'none';
        });
        document.querySelectorAll('.modal-backdrop').forEach((backdrop) => backdrop.remove());

        const started = Date.now();
        elapsed.textContent = '0:00';
        timer = setInterval(() => {
            const seconds = Math.floor((Date.now() - started) / 1000);
            elapsed.textContent = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
        }, 1000);
        overlay.hidden = false;
        document.body.classList.add('cs-ai-running');
    });

    // Coming back with the browser history must not show a stale waiting screen.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            stop();
        }
    });
};

initAiAnalysisProgress();

// "Unfold all" / "Fold all" buttons for a list of <details> (AI analysis history).
document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-cs-unfold-all], [data-cs-fold-all]');
    if (!button) {
        return;
    }
    const open = button.hasAttribute('data-cs-unfold-all');
    document.querySelectorAll(open ? button.dataset.csUnfoldAll : button.dataset.csFoldAll).forEach((details) => {
        details.open = open;
    });
});

// AI analyses: switch between the formatted Markdown and its source.
document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-cs-ai-view]');
    if (!button) {
        return;
    }
    const body = button.closest('.cs-ai-history-body');
    const view = button.dataset.csAiView;
    body.querySelectorAll('[data-cs-ai-view]').forEach((other) => {
        const active = other === button;
        other.classList.toggle('active', active);
        other.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
    body.querySelectorAll('[data-cs-ai-panel]').forEach((panel) => {
        panel.hidden = panel.dataset.csAiPanel !== view;
    });
});
