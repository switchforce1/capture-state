// Dynamic lists: sorting, searching, filtering and paging fetch the page in the
// background and replace only the table and its footer. The URL stays the source
// of truth, so a list can be bookmarked, shared and browsed with Back/Forward.
// Anything unexpected (expired session, server error) falls back to a real
// navigation to the same URL.
//
// A page may hold several lists, each in a [data-cs-list="name"] element with its
// criteria under that name in the URL (name[filters], name[sort], name[page]...).
import { t, tPlural } from './i18n';

const TYPING_DELAY = 350;
const LIVE_DELAY = 4000;
const ROW_CONTROLS = 'a, button, input, select, textarea, .form-check, .dropdown, .actions, [data-bs-toggle], .btn, .modal';

// --- Filters form -----------------------------------------------------------

const isChoice = (input) => input.type === 'checkbox' || input.type === 'radio';

const isBetween = (data, name) => data.get(`${name}[comparison]`) === 'between';

// Removes the filters left empty, which EasyAdmin would read as "is null", and
// ranges with a missing bound.
const pruneFilters = (form, data) => {
    for (const field of form.querySelectorAll('[data-filter-name]')) {
        const name = field.dataset.filterName;
        const keys = [...new Set(data.keys())].filter((key) => key.startsWith(`${name}[`));
        const filled = (part) => keys.some((key) => key.startsWith(`${name}[${part}]`)
            && data.getAll(key).some((value) => value.trim() !== ''));
        const between = isBetween(data, name);
        if (!filled('value') || (between && !filled('value2'))) {
            keys.forEach((key) => data.delete(key));
        } else if (!between) {
            keys.filter((key) => key.startsWith(`${name}[value2]`)).forEach((key) => data.delete(key));
        }
    }
};

const toggleSecondValues = (form) => {
    form.querySelectorAll('[data-ea-value2-of-comparison-id]').forEach((second) => {
        const comparison = document.getElementById(second.dataset.eaValue2OfComparisonId);
        second.classList.toggle('d-none', comparison?.value !== 'between');
    });
};

const clearField = (field) => {
    field.querySelectorAll('select, input, textarea').forEach((input) => {
        if (input.name.endsWith('[comparison]')) {
            if (input.tagName === 'SELECT') {
                input.selectedIndex = 0;
            }
        } else if (input.tomselect) {
            input.tomselect.clear(true);
        } else if (isChoice(input)) {
            input.checked = input.type === 'radio' && input.value === '';
        } else if (input.type !== 'hidden') {
            input.value = '';
        }
    });
};

const inputText = (input) => {
    if (input.tagName === 'SELECT') {
        return [...input.selectedOptions].filter((option) => option.value !== '').map((option) => option.textContent.trim()).join(', ');
    }
    if (isChoice(input)) {
        return input.checked && input.value !== '' ? (input.labels?.[0]?.textContent.trim() ?? input.value) : '';
    }
    if (input.type === 'datetime-local' && input.value !== '') {
        return new Intl.DateTimeFormat(document.documentElement.lang || undefined, { dateStyle: 'medium', timeStyle: 'short' })
            .format(new Date(input.value));
    }

    return input.value.trim();
};

// --- List -------------------------------------------------------------------

// Shared by the lists of the page: they have one URL, so one request at a time.
// A new one replaces the running one, whose criteria it includes.
const current = { lists: [], pending: null, targetUrl: null, loadedUrl: window.location.href };

class Datatable {
    constructor(grid) {
        this.grid = grid;
        const list = grid.closest('[data-cs-list]');
        this.name = list?.dataset.csList ?? null;
        this.root = list ?? document;
        this.status = this.root.querySelector('[data-cs-grid-status]');
        this.proxy = this.root.querySelector('[data-cs-action-proxy]');
        this.filters = this.root.querySelector('[data-cs-filters]');
        this.chips = this.root.querySelector('[data-cs-filter-chips]');
        this.search = this.root.querySelector('.form-action-search');
        // EasyAdmin binds the batch actions on load, and only when there are rows.
        this.batchIsBound = grid.querySelector('.form-batch-checkbox-all') !== null;
        // Until the first refresh, the rows still have EasyAdmin's own listeners.
        this.refreshed = false;
        this.bindNavigation();
        this.bindSearch();
        this.bindFilters();
        this.bindRows();
        this.bindSwitches();
        window.setInterval(() => this.refreshLive(), LIVE_DELAY);
    }

    get footer() {
        return this.root.querySelector('.content-panel-footer:has([data-cs-pager])');
    }

    // The name in the URL of one of this list's criteria.
    param(name) {
        return this.name ? `${this.name}[${name}]` : name;
    }

    // The same list in a page just fetched.
    findIn(page) {
        const root = this.name ? page.querySelector(`[data-cs-list="${CSS.escape(this.name)}"]`) : page;

        return { root, grid: root?.querySelector('[data-cs-grid]') ?? null };
    }

    // Current list URL with other criteria, back on the first page.
    urlWith(change) {
        const url = new URL(current.targetUrl ?? window.location.href);
        url.hash = '';
        url.searchParams.delete(this.param('page'));
        change(url.searchParams);

        return url;
    }

    async load(url, { history = 'push', focus = null, scroll = false, silent = false } = {}) {
        window.clearTimeout(this.timer);
        this.timer = null;
        current.pending?.abort();
        const controller = new AbortController();
        current.pending = controller;
        // Criteria changed while a request is running add up.
        current.targetUrl = String(url);
        if (!silent) {
            this.setBusy(true);
        }

        try {
            const response = await fetch(url, { signal: controller.signal, credentials: 'same-origin', headers: { Accept: 'text/html' } });
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (controller.signal.aborted) {
                return;
            }
            const { root, grid } = this.findIn(page);
            if (silent && (!response.ok || !grid || this.isInUse())) {
                return;
            }
            if (!response.ok || !grid || (!this.batchIsBound && grid.querySelector('.form-batch-checkbox-all'))) {
                window.location.assign(url);

                return;
            }

            const finalUrl = response.redirected ? response.url : String(url);
            if (history === 'push') {
                window.history.pushState(null, '', finalUrl);
            } else if (history === 'replace') {
                window.history.replaceState(null, '', finalUrl);
            }
            current.loadedUrl = finalUrl;
            this.render(root, grid, silent);
            // The links and forms of the other lists carry the criteria of this one.
            current.lists.filter((other) => other !== this).forEach((other) => {
                const found = other.findIn(page);
                if (found.grid) {
                    other.setBusy(false);
                    other.render(found.root, found.grid, true);
                }
            });
            this.restoreFocus(focus);
            if (scroll && this.grid.getBoundingClientRect().top < 0) {
                this.grid.scrollIntoView({ block: 'start' });
            }
        } catch (error) {
            if (error.name !== 'AbortError' && !silent) {
                window.location.assign(url);
            }
        } finally {
            if (current.pending === controller) {
                current.pending = null;
                current.targetUrl = null;
                this.setBusy(false);
            }
        }
    }

    loadLater(url, options) {
        window.clearTimeout(this.timer);
        this.timer = window.setTimeout(() => {
            this.timer = null;
            if (String(url()) !== current.loadedUrl || current.pending) {
                this.load(url(), options);
            }
        }, TYPING_DELAY);
    }

    // Rows with a run waiting or in progress are refreshed until it is over,
    // unless that would disturb what the user is doing.
    refreshLive() {
        if (this.grid.querySelector('[data-cs-live]') && !document.hidden && !current.pending && !this.timer && !this.isInUse()) {
            this.load(current.loadedUrl, { history: 'none', silent: true });
        }
    }

    isInUse() {
        return document.querySelector('.modal.show') !== null
            || this.grid.querySelector('.dropdown-menu.show, .form-batch-checkbox:checked') !== null
            || (document.activeElement !== this.grid && this.grid.contains(document.activeElement));
    }

    setBusy(busy) {
        this.grid.classList.toggle('is-loading', busy);
        this.grid.setAttribute('aria-busy', String(busy));
        if (busy && this.status) {
            this.status.textContent = t('list_loading');
        }
    }

    render(page, grid, silent = false) {
        this.refreshed = true;
        this.grid.replaceChildren(...grid.childNodes);

        const footer = page.querySelector('.content-panel-footer:has([data-cs-pager])');
        this.footer?.remove();
        if (footer) {
            this.grid.after(footer);
        }

        const sortFields = document.querySelector('.datagrid-sort-fields');
        const newSortFields = page.querySelector('.datagrid-sort-fields');
        if (sortFields && newSortFields) {
            sortFields.replaceChildren(...newSortFields.childNodes);
        }

        this.search?.querySelector('.content-search-reset')?.remove();
        const searchReset = page.querySelector('.form-action-search .content-search-reset');
        if (searchReset) {
            this.search?.querySelector('.content-search-label')?.after(searchReset);
        }

        this.grid.querySelectorAll('[data-default-action-url]').forEach((row) => row.classList.add('ea-clickable-row'));
        this.grid.querySelectorAll('[data-bs-toggle="tooltip"]').forEach((element) => new window.bootstrap.Tooltip(element));
        this.grid.querySelectorAll('[data-bs-toggle="popover"]').forEach((element) => new window.bootstrap.Popover(element));
        this.highlightSearch();
        this.updateBatchActions();
        this.updateFilterSummary();

        if (this.status && !silent) {
            this.status.textContent = tPlural('results_found', Number(this.footer?.querySelector('[data-cs-count]')?.dataset.csCount ?? 0));
        }
    }

    restoreFocus(focus) {
        if (focus) {
            (this.grid.querySelector(focus) ?? this.footer?.querySelector(focus) ?? this.grid).focus({ preventScroll: true });
        }
    }

    highlightSearch() {
        const query = new URL(current.loadedUrl).searchParams.get('query') ?? '';
        const terms = (query.match(/"[^"]+"|\S+/g) ?? []).map((term) => term.replaceAll('"', '').trim()).filter(Boolean);
        if (terms.length === 0) {
            return;
        }
        const pattern = new RegExp(`(${terms.map((term) => term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')).join('|')})`, 'gi');
        this.grid.querySelectorAll('[data-id] .searchable').forEach((cell) => {
            const walker = document.createTreeWalker(cell, NodeFilter.SHOW_TEXT);
            const texts = [];
            while (walker.nextNode()) {
                texts.push(walker.currentNode);
            }
            texts.forEach((text) => {
                const parts = text.data.split(pattern);
                if (parts.length > 1) {
                    // split() with one group puts the matches at the odd positions.
                    text.replaceWith(...parts.map((part, index) => {
                        if (index % 2 === 0) {
                            return part;
                        }
                        const mark = document.createElement('mark');
                        mark.textContent = part;

                        return mark;
                    }));
                }
            });
        });
    }

    // --- Sorting, paging, history ---

    bindNavigation() {
        document.addEventListener('click', (event) => {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
                return;
            }
            const link = event.target.closest('a');
            if (!link || !this.root.contains(link)) {
                return;
            }
            const sorted = link.closest('[data-cs-grid] thead th, .datagrid-sort-fields');
            const paged = link.closest('[data-cs-pager] .page-item');
            if (!sorted && !paged) {
                return;
            }
            event.preventDefault();
            if (paged?.matches('.disabled, .active')) {
                return;
            }
            if (sorted?.matches('.datagrid-sort-fields')) {
                window.bootstrap.Modal.getInstance(link.closest('.modal'))?.hide();
            }
            const column = link.closest('th')?.dataset.column;
            this.load(link.href, {
                focus: column ? `th[data-column="${CSS.escape(column)}"] a` : '[data-cs-grid]',
                scroll: Boolean(paged),
            });
        });

        document.addEventListener('change', ({ target }) => {
            if (target.matches('[data-cs-page-size]') && this.root.contains(target)) {
                this.load(this.urlWith((params) => params.set(target.name, target.value)), { focus: '[data-cs-page-size]' });
            }
        });

        document.addEventListener('submit', (event) => {
            if (event.target.matches('[data-cs-go-to-page]') && this.root.contains(event.target)) {
                event.preventDefault();
                const page = event.target.elements.page.value;
                this.load(this.urlWith((params) => params.set(this.param('page'), page)), { focus: '#cs-page', scroll: true });
            }
        });

        window.addEventListener('popstate', () => {
            if (window.location.href.split('#')[0] === current.loadedUrl.split('#')[0]) {
                return;
            }
            // The filters form must show the criteria of the restored URL.
            window.location.reload();
        });
    }

    // --- Search ---

    bindSearch() {
        const input = this.search?.elements.query;
        if (!input) {
            return;
        }
        const url = () => this.urlWith((params) => {
            const query = input.value.trim();
            if (query) {
                params.set('query', query);
            } else {
                params.delete('query');
            }
        });

        input.addEventListener('input', () => this.loadLater(url, { history: 'replace' }));
        this.search.addEventListener('submit', (event) => {
            event.preventDefault();
            this.load(url(), { history: 'replace' });
        });
        this.search.addEventListener('click', (event) => {
            if (event.target.closest('.content-search-reset')) {
                event.preventDefault();
                input.value = '';
                input.parentNode.dataset.value = '';
                input.focus();
                this.load(url(), { history: 'replace' });
            }
        });
    }

    // --- Filters ---

    bindFilters() {
        const form = this.filters?.querySelector('[data-cs-filters-form]');
        if (!form) {
            return;
        }
        this.filtersForm = form;
        form.addEventListener('formdata', ({ formData }) => pruneFilters(form, formData));
        form.querySelector('[data-cs-filters-apply]').hidden = true;

        const prefix = `${this.param('filters')}[`;
        const url = () => this.urlWith((params) => {
            [...new Set(params.keys())].filter((key) => key.startsWith(prefix)).forEach((key) => params.delete(key));
            for (const [key, value] of new FormData(form)) {
                if (key.startsWith(prefix)) {
                    params.append(key, value);
                }
            }
        });
        const apply = () => {
            toggleSecondValues(form);
            this.loadLater(url);
        };

        form.addEventListener('input', apply);
        form.addEventListener('change', apply);
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            this.load(url());
        });
        form.querySelector('[data-cs-filters-reset]').addEventListener('click', (event) => {
            event.preventDefault();
            form.querySelectorAll('[data-filter-name]').forEach(clearField);
            toggleSecondValues(form);
            this.load(url());
        });
        this.chips?.addEventListener('click', (event) => {
            const name = event.target.closest('button')?.dataset.filter;
            if (name) {
                clearField(form.querySelector(`[data-filter-name="${CSS.escape(name)}"]`));
                toggleSecondValues(form);
                this.load(url(), { focus: '[data-cs-grid]' });
            }
        });

        toggleSecondValues(form);
        this.updateFilterSummary();
    }

    updateFilterSummary() {
        const form = this.filtersForm;
        if (!form) {
            return;
        }
        const active = [...new Set(new FormData(form).keys())];
        const chips = [...form.querySelectorAll('[data-filter-name]')]
            .filter(({ dataset }) => active.some((key) => key.startsWith(`${dataset.filterName}[`)))
            .map((field) => this.filterChip(field));

        const count = this.filters.querySelector('[data-cs-filters-count]');
        count.textContent = String(chips.length);
        count.hidden = chips.length === 0;
        this.chips.replaceChildren(...chips);
        this.chips.hidden = chips.length === 0;
    }

    filterChip(field) {
        const name = field.dataset.filterName;
        const label = field.querySelector('label').textContent.trim();
        const comparison = field.querySelector(`select[name="${CSS.escape(name)}[comparison]"]`);
        const texts = (part) => [...field.querySelectorAll('select, input, textarea')]
            .filter((input) => input.name.startsWith(`${name}[${part}]`))
            .map(inputText).filter(Boolean).join(' ');
        const values = [texts('value'), comparison?.value === 'between' ? texts('value2') : ''].filter(Boolean).join(' – ');

        const chip = document.createElement('li');
        const text = document.createElement('span');
        const title = document.createElement('strong');
        title.textContent = label;
        text.append(title, ` ${[comparison?.selectedOptions[0]?.textContent.trim(), values].filter(Boolean).join(' ')}`);
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.dataset.filter = name;
        remove.setAttribute('aria-label', t('remove_filter', { name: label }));
        remove.textContent = '×';
        chip.append(text, remove);

        return chip;
    }

    // --- Rows loaded after the first page, without EasyAdmin's listeners ---

    bindRows() {
        const openRow = (event) => {
            const row = event.target.closest('[data-default-action-url]');
            if (!this.refreshed || !row || row.classList.contains('selected-row')) {
                return;
            }
            if (event.target !== row && event.target.closest(ROW_CONTROLS)) {
                return;
            }
            const newTab = event.metaKey || event.ctrlKey || event.button === 1;
            if (!newTab && event.type === 'click' && window.getSelection()?.toString()) {
                return;
            }
            event.preventDefault();
            if (newTab) {
                window.open(row.dataset.defaultActionUrl, '_blank', 'noopener');
            } else {
                window.location.assign(row.dataset.defaultActionUrl);
            }
        };
        const trigger = () => this.grid.querySelector('[data-default-action-trigger]')?.dataset.defaultActionTrigger;
        this.grid.addEventListener('click', (event) => trigger() !== 'double' && openRow(event));
        this.grid.addEventListener('dblclick', (event) => trigger() === 'double' && openRow(event));
        this.grid.addEventListener('auxclick', (event) => event.button === 1 && openRow(event));
        this.grid.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' || event.key === ' ') {
                openRow(event);
            }
        });

        this.grid.addEventListener('click', (event) => {
            const action = event.target.closest('[data-action-confirmation="true"], [data-ea-action-form-id], [data-ea-action-url]');
            if (!this.refreshed || !action) {
                return;
            }
            event.preventDefault();
            if (action.dataset.actionConfirmation === 'true') {
                this.confirm(action);
            } else if (action.dataset.eaActionFormId) {
                document.getElementById(action.dataset.eaActionFormId).submit();
            } else {
                const url = new URL(action.dataset.eaActionUrl, window.location.href);
                if (url.protocol === 'http:' || url.protocol === 'https:') {
                    window.location.assign(url);
                }
            }
        });

        this.grid.addEventListener('change', ({ target }) => {
            if (!this.refreshed) {
                return;
            }
            const all = this.grid.querySelector('.form-batch-checkbox-all');
            const boxes = [...this.grid.querySelectorAll('.form-batch-checkbox')];
            if (target === all) {
                boxes.forEach((box) => { box.checked = all.checked; });
            } else if (!target.matches('.form-batch-checkbox')) {
                return;
            }
            all.checked = boxes.every((box) => box.checked);
            this.updateBatchActions();
        });
    }

    // On/off switches: EasyAdmin saves those of the first page only.
    bindSwitches() {
        this.grid.addEventListener('change', async ({ target }) => {
            if (!this.refreshed || !target.matches('.field-boolean .ea-switch input[type="checkbox"]')) {
                return;
            }
            target.disabled = true;
            try {
                const response = await fetch(`${target.dataset.toggleUrl}&newValue=${target.checked}`, {
                    method: 'PATCH',
                    credentials: 'same-origin',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                });
                if (!response.ok || response.redirected) {
                    throw new Error('Not saved');
                }
                target.disabled = false;
            } catch {
                // Same feedback as EasyAdmin: back to the saved value, and locked.
                target.checked = !target.checked;
                target.closest('.ea-switch').classList.add('ea-switch-disabled');
            }
        });
    }

    // The dialog itself is opened by Bootstrap; EasyAdmin fills it and runs the
    // action from the attributes of the clicked button, here copied to the proxy.
    confirm(action) {
        const keep = new Set(['type', 'hidden', 'data-cs-action-proxy']);
        const skip = new Set([...keep, 'id', 'class', 'data-bs-toggle', 'data-bs-target']);
        [...this.proxy.attributes].filter(({ name }) => !keep.has(name)).forEach(({ name }) => this.proxy.removeAttribute(name));
        [...action.attributes]
            .filter(({ name }) => !skip.has(name))
            .forEach(({ name, value }) => this.proxy.setAttribute(name, value));
        this.proxy.textContent = action.textContent;
        this.proxy.dispatchEvent(new MouseEvent('click', { cancelable: true }));
    }

    updateBatchActions() {
        const boxes = [...this.grid.querySelectorAll('.form-batch-checkbox')];
        boxes.forEach((box) => box.closest('[data-id]').classList.toggle('selected-row', box.checked));
        const selecting = boxes.some((box) => box.checked);
        const stack = document.querySelector('.page-actions-stack');
        stack?.classList.toggle('rows-are-selected', selecting);
        const defaults = stack?.querySelector('.page-actions-default');
        const batch = stack?.querySelector('.batch-actions');
        if (defaults) {
            defaults.inert = selecting && batch !== null;
        }
        if (batch) {
            batch.inert = !selecting;
        }
    }
}

export const initDatatable = () => {
    document.querySelectorAll('[data-cs-grid]').forEach((grid) => current.lists.push(new Datatable(grid)));
};
