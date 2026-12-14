import { t } from './i18n';

// Conversation with the AI on a capture or comparison page: the thread opens
// on its latest message, Enter sends (Shift+Enter for a new line), and while
// the provider answers the question shows in the thread with a typing
// indicator. On a comparison page the conversation is a chatbot: a floating
// button opens it in a side panel, which also opens by itself when the page
// comes back from a question (#ai-chat or #question-n). Any answer can be
// enlarged in a modal.

// Shows a copy of the answer as displayed, already escaped by the server.
const initExpand = () => {
    const modal = document.querySelector('[data-ai-chat-expanded]');
    if (!modal || !window.bootstrap?.Modal) {
        return;
    }
    const body = modal.querySelector('[data-ai-chat-expanded-body]');
    const question = modal.querySelector('[data-ai-chat-expanded-question]');
    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-ai-chat-expand]');
        const turn = button?.closest('.cs-ai-chat-turn');
        const answer = turn?.querySelector('[data-cs-ai-panel="rendered"]');
        if (!answer) {
            return;
        }
        body.replaceChildren(...Array.from(answer.cloneNode(true).childNodes));
        const text = turn.querySelector('.cs-ai-chat-question')?.textContent.trim() ?? '';
        question.textContent = text;
        question.title = text;
        window.bootstrap.Modal.getOrCreateInstance(modal).show();
    });
    // The copy goes when the modal closes, and focus returns to the panel.
    modal.addEventListener('hidden.bs.modal', () => body.replaceChildren());
};

export const initAiChat = () => {
    const form = document.querySelector('[data-ai-chat-form]');
    const thread = document.querySelector('[data-ai-chat-thread]');
    if (!thread) {
        return;
    }
    initExpand();

    const target = window.location.hash.startsWith('#question-') ? document.querySelector(window.location.hash) : null;
    const scrollThread = () => {
        if (target && thread.contains(target)) {
            thread.scrollTop = target.offsetTop - thread.offsetTop - 8;
        } else {
            thread.scrollTop = thread.scrollHeight;
        }
    };
    scrollThread();

    const input = form?.querySelector('[data-ai-chat-input]');
    const panel = document.querySelector('[data-ai-chat-panel]');
    if (panel && window.bootstrap?.Offcanvas) {
        // Fixed to the window: out of the page cards, whose styles could hold them.
        const launcher = document.querySelector('[data-ai-chat-launcher]');
        document.body.append(...[launcher, panel, document.querySelector('[data-ai-chat-expanded]')].filter(Boolean));
        const offcanvas = window.bootstrap.Offcanvas.getOrCreateInstance(panel);
        panel.addEventListener('shown.bs.offcanvas', () => {
            scrollThread();
            input?.focus({ preventScroll: true });
        });
        // Links to the conversation, such as the "Ask the AI" page action, open the panel.
        document.addEventListener('click', (event) => {
            const link = event.target.closest('a[href="#ai-chat"]');
            if (link) {
                event.preventDefault();
                offcanvas.show();
            }
        });
        if (window.location.hash === '#ai-chat' || (target && thread.contains(target))) {
            offcanvas.show();
        }
    }
    if (!form) {
        return;
    }

    const submit = form.querySelector('[data-ai-chat-submit]');
    if (window.location.hash === '#ai-chat' && !panel) {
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
