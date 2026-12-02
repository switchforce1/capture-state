import  '../styles/admin.css'

const formatRawData = () => {
    const field = document.querySelector('.snapshot-raw-data');
    const value = field?.querySelector('.field-value span');
    if (!field || !value) {
        return;
    }

    const rawValue = value.textContent.trim();
    const code = document.createElement('pre');
    code.className = 'snapshot-raw-data-content';

    try {
        code.textContent = JSON.stringify(JSON.parse(rawValue), null, 2);
        field.classList.add('is-json');
    } catch {
        code.textContent = rawValue;
    }

    value.replaceChildren(code);

    const copyButton = document.createElement('button');
    copyButton.type = 'button';
    copyButton.className = 'snapshot-copy-button';
    copyButton.textContent = 'Copy response';
    copyButton.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(code.textContent);
            copyButton.textContent = 'Copied';
            window.setTimeout(() => {
                copyButton.textContent = 'Copy response';
            }, 1500);
        } catch {
            copyButton.textContent = 'Copy failed';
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