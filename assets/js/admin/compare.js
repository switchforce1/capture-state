import '../../styles/admin/compare.css'
import { t } from './i18n';
import { initComparisonForm, showComputePrompt } from './comparison-form';

const escapeHtml = (value) => value
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#039;');

const valuesEqual = (left, right) => JSON.stringify(left) === JSON.stringify(right);

const renderValue = (value, otherValue, indent) => {
    if (value === undefined) return 'Absent';
    if (Array.isArray(value)) {
        const lines = ['['];
        value.forEach((item, index) => {
            const child = renderValue(item, otherValue?.[index], indent + 1);
            lines.push(`${'  '.repeat(indent + 1)}${child}${index < value.length - 1 ? ',' : ''}`);
        });
        lines.push(`${'  '.repeat(indent)}]`);
        return lines.join('\n');
    }

    if (value && typeof value === 'object') {
        const entries = Object.entries(value);
        const lines = ['{'];
        entries.forEach(([key, childValue], index) => {
            const child = renderValue(childValue, otherValue?.[key], indent + 1);
            const prefix = `${'  '.repeat(indent + 1)}${JSON.stringify(key)}: `;
            const childLines = child.split('\n');
            childLines[0] = prefix + childLines[0];
            lines.push(`${childLines.join('\n')}${index < entries.length - 1 ? ',' : ''}`);
        });
        lines.push(`${'  '.repeat(indent)}}`);
        return lines.join('\n');
    }

    const rendered = JSON.stringify(value);
    return valuesEqual(value, otherValue)
        ? rendered
        : `__DIFF__${rendered}__END_DIFF__`;
};

const renderJson = (data) => {
    if (Array.isArray(data) && data.length === 0) return t('no_difference');
    const snapshot1 = data.snapshot1;
    const snapshot2 = data.snapshot2;

    const sides = [['snapshot1', snapshot1, snapshot2], ['snapshot2', snapshot2, snapshot1]];
    if (Object.keys(data)[0] === 'snapshot2') sides.reverse();
    return sides
        .map(([name, value, otherValue]) => {
        // Indentation becomes a margin, capped in CSS: deep HTML trees stay
        // readable and a wrapped line stays aligned with its own key.
        const rendered = renderValue(value, otherValue, 0)
            .split('\n')
            .map((line) => {
                const text = line.trimStart();
                const depth = (line.length - text.length) / 2;

                return `<span class="json-line" style="--depth: ${depth}">${escapeHtml(text)
                    .replaceAll('__DIFF__', '<mark class="json-difference">')
                    .replaceAll('__END_DIFF__', '</mark>')}</span>`;
            })
            .join('');

        return `<section class="comparison-snapshot json-${name}">
            <header>${escapeHtml(t(name))}</header>
            <pre class="comparison-json-content">${rendered}</pre>
        </section>`;
        })
        .join('');
};

const normalizeComparisonData = (data, reverse) => {
    if (data && !data.snapshot1 && !data.snapshot2 && (data.old || data.new)) {
        return reverse
            ? { snapshot2: data.new, snapshot1: data.old }
            : { snapshot1: data.old, snapshot2: data.new };
    }

    return data;
};

const formatComparisonField = (fieldSelector, reverse = false) => {
    const field = document.querySelector(fieldSelector);
    const value = field?.querySelector('.field-value span');
    if (!field || !value) {
        return;
    }

    const rawValue = value.textContent.trim();
    const code = document.createElement('div');
    code.className = 'comparison-json';

    if (rawValue === '') {
        field.classList.add('is-empty');
        code.textContent = t('no_comparison_data');
    } else {
        try {
            code.innerHTML = renderJson(normalizeComparisonData(JSON.parse(rawValue), reverse));
        } catch {
            code.textContent = rawValue;
        }
    }

    value.replaceChildren(code);

    const copyButton = document.createElement('button');
    copyButton.type = 'button';
    copyButton.className = 'comparison-copy-button';
    copyButton.textContent = t('copy_json');
    copyButton.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(rawValue);
            copyButton.textContent = t('copied');
            window.setTimeout(() => {
                copyButton.textContent = t('copy_json');
            }, 1500);
        } catch {
            copyButton.textContent = t('copy_failed');
        }
    });
    field.querySelector('.field-label')?.append(copyButton);
};

formatComparisonField('.compare-main-data');
formatComparisonField('.compare-revert-data', true);

const mainField = document.querySelector('.compare-main-data');
if (mainField) {
    const legend = document.createElement('div');
    legend.className = 'comparison-legend';
    legend.innerHTML = `<span class="legend-snapshot1">${escapeHtml(t('snapshot1'))}</span><span class="legend-snapshot2">${escapeHtml(t('snapshot2'))}</span>`;
    mainField.parentElement?.insertBefore(legend, mainField);
}

document.querySelectorAll('[data-copy-snapshot]').forEach((button) => {
    const modal = button.closest('.modal');
    const content = modal.querySelector('[data-snapshot-content]');
    const status = modal.querySelector('[data-snapshot-copy-status]');

    button.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(JSON.parse(content.dataset.snapshotContent));
            status.textContent = t('content_copied');
        } catch {
            content.focus();
            content.select();
            status.textContent = t('content_selected');
        }
    });

    modal.addEventListener('hidden.bs.modal', () => {
        status.textContent = '';
    });
});

// "Ignore this field": the modal opens on the path of the button, its list indexes as [*].
const ignoreModal = document.getElementById('cs-ignore-path');
ignoreModal?.addEventListener('show.bs.modal', (event) => {
    const button = event.relatedTarget;
    const input = ignoreModal.querySelector('[data-cs-ignore-input]');
    input.value = button?.dataset.csIgnorePath ?? '';
    ignoreModal.querySelector('[data-cs-ignore-exact-text]').textContent = button?.dataset.csIgnoreExact ?? '';
});
ignoreModal?.addEventListener('shown.bs.modal', () => ignoreModal.querySelector('[data-cs-ignore-input]').focus());

initComparisonForm();
showComputePrompt();
