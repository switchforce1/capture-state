// Sidebar (templates/admin/layout/_main_menu.html.twig): each group folds or
// unfolds with its title or its chevron, and the browser remembers it. The template
// folds them all but the group of the page shown, which always comes open.

// Not the former 'cs-sidebar-folds', kept from when groups came open by default.
const STORAGE_KEY = 'cs-sidebar-groups';

const read = () => {
    try {
        return JSON.parse(window.localStorage.getItem(STORAGE_KEY) || '{}') ?? {};
    } catch {
        return {};
    }
};

const write = (folds) => {
    try {
        window.localStorage.setItem(STORAGE_KEY, JSON.stringify(folds));
    } catch {
        // Private browsing: the menu simply forgets.
    }
};

const group = (toggle) => toggle.closest('[data-cs-menu-group]');

const set = (toggle, open) => {
    group(toggle).classList.toggle('is-folded', !open);
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? toggle.dataset.labelFold : toggle.dataset.labelUnfold);
};

const isOpen = (toggle) => toggle.getAttribute('aria-expanded') === 'true';

// Whether the page shown is in it: never folded on load.
const current = (toggle) => {
    const element = group(toggle);

    return element.classList.contains('is-current') || element.querySelector('.is-active, [aria-current="page"]') !== null;
};

export const initSidebar = () => {
    const toggles = document.querySelectorAll('[data-cs-menu-toggle]');
    if (toggles.length === 0) {
        return;
    }
    const folds = read();
    toggles.forEach((toggle) => {
        const saved = folds[toggle.dataset.csMenuToggle];
        if (saved !== undefined && !(current(toggle) && !saved)) {
            set(toggle, saved);
        }
    });
    document.addEventListener('click', (event) => {
        const toggle = event.target.closest('[data-cs-menu-toggle]');
        if (!toggle) {
            return;
        }
        event.preventDefault();
        const open = !isOpen(toggle);
        set(toggle, open);
        const saved = read();
        saved[toggle.dataset.csMenuToggle] = open;
        write(saved);
    });
};
