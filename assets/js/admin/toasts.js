// Messages after an action (templates/bundles/EasyAdminBundle/flash_messages.html.twig).
// The styles time and fade them; pointing at them or focusing one holds them all.
// This removes the faded ones, and holds them while the tab is in the background.

export const initToasts = () => {
    const toasts = document.querySelector('.cs-toasts');
    if (!toasts) {
        return;
    }
    toasts.addEventListener('animationend', ({ target, animationName }) => {
        if (animationName === 'cs-toast-out') {
            target.remove();
        }
    });
    const hold = () => toasts.classList.toggle('is-held', document.hidden);
    document.addEventListener('visibilitychange', hold);
    hold();
};
