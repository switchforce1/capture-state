// Theme picker added to the avatar menu (admin/layout/_user_menu.html.twig). The choice is
// stored in localStorage and applied as data-cs-theme on <html>; the inline
// script registered in DashboardController::configureAssets() applies it
// before the first paint. Styles live in assets/styles/admin/themes.css.

import { t } from './i18n';

export const THEME_STORAGE_KEY = 'capture-state/theme';

export const THEMES = [
    { id: 'default', label: 'theme_default' },
    { id: 'ocean', label: 'theme_ocean' },
    { id: 'dusk', label: 'theme_dusk' },
    { id: 'blue', label: 'theme_blue' },
];

const isKnownTheme = (id) => THEMES.some((theme) => theme.id === id);

const readTheme = () => {
    try {
        const stored = localStorage.getItem(THEME_STORAGE_KEY);
        return isKnownTheme(stored) ? stored : 'default';
    } catch {
        return 'default';
    }
};

const applyTheme = (id) => {
    if ('default' === id) {
        delete document.documentElement.dataset.csTheme;
    } else {
        document.documentElement.dataset.csTheme = id;
    }
};

// Display preferences are kept only if accepted in the cookie dialog.
const preferencesAllowed = () => /(?:^|;\s*)capture_state_consent=preferences(?:;|$)/.test(document.cookie);

const saveTheme = (id) => {
    if (!preferencesAllowed()) {
        return;
    }
    try {
        if ('default' === id) {
            localStorage.removeItem(THEME_STORAGE_KEY);
        } else {
            localStorage.setItem(THEME_STORAGE_KEY, id);
        }
    } catch {
        // storage unavailable: the theme still applies to the current page
    }
};

const syncSelection = (id) => {
    document.querySelectorAll('[data-cs-theme-option]').forEach((option) => {
        const isSelected = option.dataset.csThemeOption === id;
        option.setAttribute('aria-checked', isSelected ? 'true' : 'false');
        option.classList.toggle('active', isSelected);
    });
};

// Builds the picker from an appearance option of the same menu so it keeps
// EasyAdmin's markup, check icon and alignment.
const buildPicker = (template) => {
    const fragment = document.createDocumentFragment();

    const divider = document.createElement('li');
    divider.className = 'dropdown-divider';
    fragment.append(divider);

    const header = document.createElement('li');
    header.className = 'dropdown-header';
    const headerLabel = document.createElement('span');
    headerLabel.textContent = t('theme');
    header.append(headerLabel);
    fragment.append(header);

    const groupItem = document.createElement('li');
    const group = document.createElement('ul');
    group.setAttribute('role', 'group');
    group.setAttribute('aria-label', t('theme'));
    group.className = 'dropdown-selectable-group dropdown-radio-group';
    groupItem.append(group);
    fragment.append(groupItem);

    for (const theme of THEMES) {
        const option = template.cloneNode(true);
        option.removeAttribute('data-ea-color-scheme');
        option.classList.remove('dropdown-appearance-item');
        option.dataset.csThemeOption = theme.id;

        const swatch = document.createElement('span');
        swatch.className = 'cs-theme-swatch';
        swatch.dataset.csSwatch = theme.id;
        swatch.setAttribute('aria-hidden', 'true');

        const icon = option.firstElementChild;
        const label = [...option.children].find((child) => child !== icon && !child.classList.contains('dropdown-item-trailing'));
        icon?.replaceWith(swatch);
        if (label) {
            label.textContent = t(theme.label);
        }

        option.addEventListener('click', (event) => {
            event.preventDefault();
            applyTheme(theme.id);
            saveTheme(theme.id);
            syncSelection(theme.id);
        });

        const item = document.createElement('li');
        item.append(option);
        group.append(item);
    }

    return fragment;
};

export const initThemePicker = () => {
    applyTheme(readTheme());

    // pages contain two avatar menus (desktop and responsive header)
    document.querySelectorAll('.dropdown-settings').forEach((menu) => {
        if (menu.querySelector('[data-cs-theme-option]')) {
            return;
        }

        const template = menu.querySelector('a.dropdown-appearance-item');
        const list = template?.closest('ul[role="group"]')?.closest('ul:not([role="group"])');
        if (!template || !list) {
            return;
        }

        list.append(buildPicker(template));
    });

    syncSelection(readTheme());
};
