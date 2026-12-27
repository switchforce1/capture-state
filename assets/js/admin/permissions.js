// Permissions page: the lists are EasyAdmin's searchable ones. Several groups of one
// organization go together; any other choice replaces what was chosen. Who edits is
// among who sees: the second list only offers what the first one allows. The server
// checks it again (App\Permission\PermissionEditor).

const together = (tomSelect, first, second) => {
    const [a, b] = [tomSelect.options[first], tomSelect.options[second]];

    return a?.scope === 'team' && b?.scope === 'team' && a.optgroup === b.optgroup;
};

const has = (list, value) => list.some((item) => item === value);
const same = (first, second) => first.length === second.length && first.every((value) => has(second, value));

/** Keeps the choices of the edit right within those of the visibility. */
const link = (form, visibility, editing) => {
    const all = Object.values(editing.options).map((option) => ({ ...option }));
    // A collection everyone who sees may edit: stays so while the visibility changes.
    let follows = form.hasAttribute('data-follows');
    let updating = false;

    const allows = ({ value, scope, optgroup }) => {
        if (scope === 'private' || scope === 'inherit' || has(visibility.items, value)) {
            return true;
        }

        return scope === 'team' && visibility.items.some((item) => {
            const seen = visibility.options[item];

            return seen.scope === 'inherit' || (seen.scope === 'organization' && seen.optgroup === optgroup);
        });
    };
    const update = () => {
        // Between two choices: nothing to follow yet.
        if (visibility.items.length === 0) {
            return;
        }
        updating = true;
        const kept = editing.items.filter((item) => allows(all.find(({ value }) => value === item)));
        all.forEach((option) => {
            if (!allows(option)) {
                editing.removeOption(option.value, true);
            } else if (!editing.options[option.value]) {
                editing.addOption({ ...option });
            }
        });
        const inherit = editing.options.inherit ? ['inherit'] : visibility.items.filter((item) => editing.options[item]);
        const next = follows || kept.length === 0 ? inherit : kept;
        if (!same(next, editing.items)) {
            editing.setValue(next, true);
        }
        editing.refreshOptions(false);
        updating = false;
    };
    visibility.on('change', update);
    editing.on('change', () => {
        if (!updating) {
            follows = same(editing.items, visibility.items) && !editing.options.inherit;
        }
    });
    update();
};

export const initPermissions = () => {
    if (!document.querySelector('[data-cs-permissions]')) {
        return;
    }
    const lists = {};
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
        lists[target.name] = tomSelect;
        if (lists['visibility[]'] && lists['editing[]']) {
            link(target.closest('[data-cs-permissions]'), lists['visibility[]'], lists['editing[]']);
        }
    });
};
