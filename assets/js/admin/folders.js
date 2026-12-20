// Folders of a collection (templates/admin/source_group/_folders.html.twig):
// fills each modal from the button that opens it. In the parent list, a folder
// cannot go inside itself or one of its subfolders, nor below the last level;
// App\Folder\SourceFolders checks it again.

const fill = (modal, button, root) => {
    const form = modal.querySelector('form');
    form.action = button.dataset.csAction;
    if (modal.id === 'cs-folder-form') {
        const editing = button.dataset.csMode === 'edit';
        const title = modal.querySelector('.modal-title');
        title.textContent = editing ? title.dataset.titleEdit : title.dataset.titleCreate;
        form.elements.name.value = editing ? button.dataset.csName : '';
        const id = button.dataset.csId ?? '';
        const height = Number(button.dataset.csHeight || 1);
        const max = Number(root.dataset.maxDepth);
        [...form.elements.parent.options].forEach((option) => {
            if (option.value === '') {
                option.disabled = false;
                return;
            }
            const inside = editing && option.dataset.lineage.split(' ').some((ancestor) => ancestor === id);
            const depth = Number(option.dataset.depth);
            option.disabled = inside || depth + (editing ? height : 1) > max;
        });
        form.elements.parent.value = button.dataset.csParent ?? '';
    } else if (modal.id === 'cs-source-move') {
        modal.querySelector('[data-cs-move-name]').textContent = button.dataset.csName;
        form.elements.folder.value = button.dataset.csFolder ?? '';
    } else {
        modal.querySelector('[data-cs-delete-name]').textContent = button.dataset.csName;
    }
};

export const initFolders = () => {
    document.querySelectorAll('[data-cs-folders]').forEach((root) => {
        root.querySelectorAll('.modal').forEach((modal) => {
            // Outside the detail page's markup, like the other modals.
            document.body.append(modal);
            modal.addEventListener('show.bs.modal', (event) => {
                if (event.relatedTarget) {
                    fill(modal, event.relatedTarget, root);
                }
            });
            modal.addEventListener('shown.bs.modal', () => modal.querySelector('input[type="text"], select')?.focus());
        });
        // The folder or source just changed, from the redirect's ?folder= or ?source=.
        root.querySelector('.cs-folder-source.is-current, .cs-folder.is-current')?.scrollIntoView({ block: 'center' });
    });
};
