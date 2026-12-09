import  '../styles/admin.css'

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
    copyButton.textContent = 'Copier la réponse';
    copyButton.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(rawValue);
            copyButton.textContent = 'Copié';
            window.setTimeout(() => {
                copyButton.textContent = 'Copier la réponse';
            }, 1500);
        } catch {
            copyButton.textContent = 'Copie impossible';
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