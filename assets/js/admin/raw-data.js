import { t } from './i18n';

// Formats the raw response of a capture (valid JSON is indented, for display
// only) and adds a button that copies it exactly as received.
export const formatRawData = (root = document) => {
    const field = root.querySelector('.snapshot-raw-data');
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
    copyButton.textContent = t('copy_response');
    copyButton.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(rawValue);
            copyButton.textContent = t('copied');
            window.setTimeout(() => {
                copyButton.textContent = t('copy_response');
            }, 1500);
        } catch {
            copyButton.textContent = t('copy_failed');
        }
    });
    field.querySelector('.field-label')?.append(copyButton);
};
