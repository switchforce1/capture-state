import '../../styles/admin/compare.css'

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
    if (Array.isArray(data) && data.length === 0) return 'Aucune différence.';
    const snapshot1 = data.snapshot1;
    const snapshot2 = data.snapshot2;

    const sides = [['snapshot1', snapshot1, snapshot2], ['snapshot2', snapshot2, snapshot1]];
    if (Object.keys(data)[0] === 'snapshot2') sides.reverse();
    return sides
        .map(([name, value, otherValue]) => {
        const rendered = renderValue(value, otherValue, 0)
            .split('\n')
        .map((line) => `<span class="json-line">${escapeHtml(line)
            .replaceAll('__DIFF__', '<mark class="json-difference">')
            .replaceAll('__END_DIFF__', '</mark>')}</span>`)
            .join('');

        return `<section class="comparison-snapshot json-${name}">
            <header>${name === 'snapshot1' ? 'Snapshot 1' : 'Snapshot 2'}</header>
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
        code.textContent = 'No comparison data available. Refresh the comparison to generate it.';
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
    copyButton.textContent = 'Copy JSON';
    copyButton.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(rawValue);
            copyButton.textContent = 'Copied';
            window.setTimeout(() => {
                copyButton.textContent = 'Copy JSON';
            }, 1500);
        } catch {
            copyButton.textContent = 'Copy failed';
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
    legend.innerHTML = '<span class="legend-snapshot1">Snapshot 1</span><span class="legend-snapshot2">Snapshot 2</span>';
    mainField.parentElement?.insertBefore(legend, mainField);
}

document.querySelectorAll('[data-copy-snapshot]').forEach((button) => {
    const modal = button.closest('.modal');
    const content = modal.querySelector('[data-snapshot-content]');
    const status = modal.querySelector('[data-snapshot-copy-status]');

    button.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(JSON.parse(content.dataset.snapshotContent));
            status.textContent = 'Contenu copié.';
        } catch {
            content.focus();
            content.select();
            status.textContent = 'Contenu sélectionné. Copiez-le avec Ctrl+C ou ⌘C.';
        }
    });

    modal.addEventListener('hidden.bs.modal', () => {
        status.textContent = '';
    });
});
