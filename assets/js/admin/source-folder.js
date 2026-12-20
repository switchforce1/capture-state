// Source form: the folder list only offers the folders of the chosen
// collection, and goes back to its root when the collection changes.

export const initSourceFolder = () => {
    const folder = document.querySelector('select[data-cs-source-folder]');
    const group = document.querySelector('select[data-cs-source-group]');
    if (!folder || !group) {
        return;
    }
    const update = () => {
        [...folder.options].forEach((option) => {
            if (option.value !== '') {
                option.hidden = option.dataset.collection !== group.value;
                option.disabled = option.hidden;
            }
        });
        if (folder.selectedOptions[0]?.disabled) {
            folder.value = '';
        }
    };
    group.addEventListener('change', update);
    update();
};
