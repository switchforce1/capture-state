// Interface texts for the admin scripts, translated server-side and embedded
// as JSON by templates/bundles/EasyAdminBundle/layout.html.twig.
let catalog;
let locale;

const load = () => {
    if (catalog === undefined) {
        const element = document.getElementById('cs-i18n');
        locale = element?.dataset.locale || document.documentElement.lang || 'fr';
        try {
            catalog = JSON.parse(element?.textContent || '{}');
        } catch {
            catalog = {};
        }
    }

    return catalog;
};

export const t = (key, parameters = {}) => {
    const text = load()[key] ?? key;

    return Object.entries(parameters).reduce((result, [name, value]) => result.replaceAll(`{${name}}`, String(value)), text);
};

// Picks `${key}_one` or `${key}_other` with the interface language's plural rules.
export const tPlural = (key, count) => {
    load();
    const form = new Intl.PluralRules(locale).select(count) === 'one' ? 'one' : 'other';

    return t(`${key}_${form}`, { count });
};
