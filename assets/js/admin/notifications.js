// Bell of the admin header: the unread count follows the notifications that
// arrive while the page stays open (a schedule run that ends, for example).
// Checked every minute while the page is visible, and when it becomes visible again.
const INTERVAL = 60_000;

export const initNotifications = () => {
    const bells = document.querySelectorAll('[data-cs-notifications]');
    if (bells.length === 0) {
        return;
    }
    const url = bells[0].dataset.summaryUrl;
    let timer = null;

    const show = (unread) => {
        bells.forEach((bell) => {
            const count = bell.querySelector('[data-cs-notifications-count]');
            count.textContent = unread > 99 ? '99+' : String(unread);
            count.hidden = unread === 0;
        });
    };

    const refresh = async () => {
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            if (response.ok) {
                const { unread } = await response.json();
                if (Number.isInteger(unread)) {
                    show(unread);
                }
            }
        } catch {
            // Offline or signed out: the count stays as it is.
        }
    };

    const schedule = () => {
        clearInterval(timer);
        timer = document.hidden ? null : setInterval(refresh, INTERVAL);
    };
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) {
            refresh();
        }
        schedule();
    });
    schedule();
};
