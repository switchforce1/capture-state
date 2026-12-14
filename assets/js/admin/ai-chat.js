import { t } from './i18n';

// Conversation with the AI on a capture page: the thread opens on its latest
// message, Enter sends (Shift+Enter for a new line), and while the provider
// answers the question shows in the thread with a typing indicator.
export const initAiChat = () => {
    const form = document.querySelector('[data-ai-chat-form]');
    const thread = document.querySelector('[data-ai-chat-thread]');
    if (!thread) {
        return;
    }

    const target = window.location.hash.startsWith('#question-') ? document.querySelector(window.location.hash) : null;
    if (target && thread.contains(target)) {
        thread.scrollTop = target.offsetTop - thread.offsetTop - 8;
    } else {
        thread.scrollTop = thread.scrollHeight;
    }
    if (!form) {
        return;
    }

    const input = form.querySelector('[data-ai-chat-input]');
    const submit = form.querySelector('[data-ai-chat-submit]');
    if (window.location.hash === '#ai-chat') {
        input.focus({ preventScroll: true });
    }

    input.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
            event.preventDefault();
            form.requestSubmit();
        }
    });

    let sending = false;
    form.addEventListener('submit', (event) => {
        if (sending || input.value.trim() === '') {
            event.preventDefault();
            return;
        }
        sending = true;

        thread.querySelector('[data-ai-chat-empty]')?.remove();
        const turn = document.createElement('li');
        turn.className = 'cs-ai-chat-turn is-pending';
        turn.innerHTML = `
            <div class="cs-ai-chat-msg cs-ai-chat-msg-user is-mine"><div class="cs-ai-chat-bubble cs-ai-chat-question"></div></div>
            <div class="cs-ai-chat-msg cs-ai-chat-msg-ai" role="status">
                <span class="cs-ai-chat-avatar cs-ai-chat-avatar-ai" aria-hidden="true"><i class="fa fa-robot"></i></span>
                <div class="cs-ai-chat-bubble cs-ai-chat-typing">
                    <span class="cs-ai-chat-dots" aria-hidden="true"><span></span><span></span><span></span></span>
                    <span class="cs-ai-chat-typing-text"></span>
                </div>
            </div>`;
        turn.querySelector('.cs-ai-chat-question').textContent = input.value.trim();
        turn.querySelector('.cs-ai-chat-typing-text').textContent = t('ai_chat_typing');
        thread.append(turn);
        thread.scrollTop = thread.scrollHeight;

        // Read-only rather than disabled, so that the question is still sent.
        input.readOnly = true;
        setTimeout(() => { submit.disabled = true; });
    });

    // Back from the browser cache after leaving the page: the form works again.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) {
            sending = false;
            input.readOnly = false;
            submit.disabled = false;
            thread.querySelectorAll('.cs-ai-chat-turn.is-pending').forEach((turn) => turn.remove());
        }
    });
};
