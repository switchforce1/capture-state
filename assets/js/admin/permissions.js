// Permissions page: the lists are EasyAdmin's searchable ones. Several groups of one
// organization go together; any other choice replaces what was chosen. The server
// checks it again (App\Permission\PermissionEditor).

const together = (tomSelect, first, second) => {
    const [a, b] = [tomSelect.options[first], tomSelect.options[second]];

    return a?.scope === 'team' && b?.scope === 'team' && a.optgroup === b.optgroup;
};

export const initPermissions = () => {
    if (!document.querySelector('[data-cs-permissions]')) {
        return;
    }
    // Sent by EasyAdmin around the creation of each list, once the page is loaded.
    document.addEventListener('ea.autocomplete.pre-connect', ({ target, detail }) => {
        if (!target.closest('[data-cs-permissions]')) {
            return;
        }
        // Someone always has the right: nothing to clear.
        delete detail.config.plugins.clear_button;
        detail.config.plugins.remove_button = { title: target.dataset.remove };
        detail.config.refreshThrottle = 0;
    });
    document.addEventListener('ea.autocomplete.connect', ({ target, detail: { tomSelect } }) => {
        if (!target.closest('[data-cs-permissions]')) {
            return;
        }
        tomSelect.control_input.placeholder = target.dataset.search;
        tomSelect.control_input.setAttribute('aria-label', target.dataset.search);
        tomSelect.on('item_add', (added) => {
            tomSelect.items
                .filter((item) => item !== added && !together(tomSelect, item, added))
                .forEach((item) => tomSelect.removeItem(item, true));
            tomSelect.refreshOptions(false);
            if (tomSelect.options[added]?.scope !== 'team') {
                tomSelect.close();
            }
        });
    });
};
