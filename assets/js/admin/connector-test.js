// AI connectors: a provider can take a while to answer the test of a key, so its
// button says so and cannot be sent twice. By delegation: the search replaces the list.

export const initConnectorTest = () => {
    document.addEventListener('submit', (event) => {
        const button = event.submitter;
        if (!button?.matches('[data-cs-connector-test]')) {
            return;
        }
        if (button.getAttribute('aria-busy') === 'true') {
            event.preventDefault();
            return;
        }
        button.setAttribute('aria-busy', 'true');
        button.textContent = button.dataset.running;
    });
    // Back to the page from the browser's cache.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted && document.querySelector('[data-cs-connector-test][aria-busy]')) {
            window.location.reload();
        }
    });
};
