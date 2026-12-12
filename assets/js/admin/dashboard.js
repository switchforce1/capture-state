// Home page touches: greeting by local hour, counted-up figures, relative
// times and the activity chart tooltip. Without JavaScript the page shows the
// same figures, absolute dates and an accessible table.

const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

const greet = () => {
    const title = document.querySelector('[data-cs-greeting]');
    if (!title) {
        return;
    }
    const hour = new Date().getHours();
    const moment = hour >= 18 || hour < 5 ? 'evening' : hour >= 12 ? 'afternoon' : 'morning';
    title.textContent = title.dataset[moment];
};

const countUp = (locale) => {
    const format = new Intl.NumberFormat(locale);
    document.querySelectorAll('[data-cs-count]').forEach((element) => {
        const target = Number(element.dataset.csCount);
        if (!target || reducedMotion()) {
            return;
        }
        const duration = 900;
        const start = performance.now();
        const step = (now) => {
            const progress = Math.min(1, (now - start) / duration);
            const eased = 1 - (1 - progress) ** 3;
            element.textContent = format.format(Math.round(target * eased));
            if (progress < 1) {
                requestAnimationFrame(step);
            }
        };
        element.textContent = format.format(0);
        requestAnimationFrame(step);
    });
};

const relativeTimes = (locale) => {
    const elements = document.querySelectorAll('time[data-cs-relative]');
    if (!elements.length || typeof Intl.RelativeTimeFormat !== 'function') {
        return;
    }
    const format = new Intl.RelativeTimeFormat(locale, { numeric: 'auto' });
    const units = [['year', 31536000], ['month', 2592000], ['week', 604800], ['day', 86400], ['hour', 3600], ['minute', 60]];
    const update = () => {
        elements.forEach((element) => {
            const seconds = (new Date(element.getAttribute('datetime')) - Date.now()) / 1000;
            const [unit, size] = units.find(([, length]) => Math.abs(seconds) >= length) ?? ['second', 1];
            element.textContent = unit === 'second' ? format.format(0, 'minute') : format.format(Math.round(seconds / size), unit);
        });
    };
    update();
    window.setInterval(update, 60000);
};

const chartTooltip = () => {
    const chart = document.querySelector('.cs-chart');
    const tip = chart?.querySelector('.cs-chart-tip');
    if (!tip) {
        return;
    }
    const show = (day) => {
        const line = (series, text) => {
            const row = document.createElement('span');
            row.style.display = 'block';
            const swatch = document.createElement('span');
            swatch.className = `cs-swatch cs-series-${series}`;
            row.append(swatch, text);
            return row;
        };
        const title = document.createElement('strong');
        title.textContent = day.dataset.csTipTitle;
        tip.replaceChildren(title, line('snapshots', day.dataset.csTipSnapshots), line('comparisons', day.dataset.csTipComparisons));
        const chartBox = chart.getBoundingClientRect();
        const dayBox = day.getBoundingClientRect();
        const bars = day.querySelector('.cs-chart-bars').getBoundingClientRect();
        const tallest = Math.min(...[...day.querySelectorAll('.cs-chart-bar')].map((bar) => bar.getBoundingClientRect().top), bars.bottom);
        tip.hidden = false;
        const half = tip.offsetWidth / 2;
        const center = dayBox.left - chartBox.left + dayBox.width / 2;
        tip.style.left = `${Math.min(Math.max(center, half), chartBox.width - half)}px`;
        tip.style.top = `${tallest - chartBox.top}px`;
    };
    chart.querySelectorAll('.cs-chart-day').forEach((day) => {
        day.addEventListener('mouseenter', () => show(day));
        day.addEventListener('focus', () => show(day));
        day.addEventListener('mouseleave', () => { tip.hidden = true; });
        day.addEventListener('blur', () => { tip.hidden = true; });
    });
};

export const initDashboard = () => {
    if (!document.querySelector('.cs-home')) {
        return;
    }
    const locale = document.getElementById('cs-i18n')?.dataset.locale || document.documentElement.lang || undefined;
    greet();
    countUp(locale);
    relativeTimes(locale);
    chartTooltip();
};
