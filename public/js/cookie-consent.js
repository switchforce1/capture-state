// Cookie management dialog (templates/_partials/cookie_consent.html.twig), shared
// by the public pages and the admin. It opens on the first visit and again from
// any .cs-cookie-settings element. The choice is kept 6 months in a cookie:
// "preferences" keeps the display preferences stored in the browser,
// "necessary" deletes them on each page (they still apply to the current one).
(() => {
  const COOKIE = 'cheqgaps_consent';
  const MAX_AGE = 60 * 60 * 24 * 183;
  const PREFERENCE_KEYS = ['cheqgaps/theme', 'ea/colorScheme', 'ea/sidebar/width', 'ea/content/width'];

  const readChoice = () => {
    const match = document.cookie.match(/(?:^|;\s*)cheqgaps_consent=(preferences|necessary)(?:;|$)/);
    return match ? match[1] : null;
  };

  const writeChoice = (choice) => {
    const secure = location.protocol === 'https:' ? '; Secure' : '';
    document.cookie = `${COOKIE}=${choice}; Max-Age=${MAX_AGE}; Path=/; SameSite=Lax${secure}`;
  };

  // The choice made under the application's former name is kept.
  const former = document.cookie.match(/(?:^|;\s*)capture_state_consent=(preferences|necessary)(?:;|$)/);
  if (former) {
    if (readChoice() === null) {
      writeChoice(former[1]);
    }
    document.cookie = 'capture_state_consent=; Max-Age=0; Path=/; SameSite=Lax';
  }

  const forgetPreferences = () => {
    try {
      PREFERENCE_KEYS.forEach((key) => localStorage.removeItem(key));
    } catch {
      // storage unavailable: nothing is kept anyway
    }
  };

  if (readChoice() !== 'preferences') {
    forgetPreferences();
  }

  const init = () => {
    const dialog = document.getElementById('cs-cookie-consent');
    if (!dialog || typeof dialog.showModal !== 'function') {
      return;
    }
    const preferences = dialog.querySelector('[name="cs-consent-preferences"]');
    const details = dialog.querySelector('.cs-consent-details');

    const open = () => {
      preferences.checked = readChoice() === 'preferences';
      details.hidden = readChoice() === null;
      if (!dialog.open) {
        dialog.showModal();
      }
    };

    const save = (choice) => {
      writeChoice(choice);
      if (choice !== 'preferences') {
        forgetPreferences();
      }
      dialog.close();
    };

    // A choice is required on the first visit: Escape does not dismiss it.
    dialog.addEventListener('cancel', (event) => {
      if (readChoice() === null) {
        event.preventDefault();
      }
    });
    dialog.querySelector('[data-cs-consent="accept"]').addEventListener('click', () => save('preferences'));
    dialog.querySelector('[data-cs-consent="reject"]').addEventListener('click', () => save('necessary'));
    dialog.querySelector('[data-cs-consent="customize"]').addEventListener('click', () => {
      details.hidden = false;
      preferences.focus();
    });
    dialog.querySelector('[data-cs-consent="save"]').addEventListener('click', () => save(preferences.checked ? 'preferences' : 'necessary'));

    document.addEventListener('click', (event) => {
      const trigger = event.target.closest('.cs-cookie-settings, .cs-cookie-settings a');
      if (trigger) {
        event.preventDefault();
        open();
      }
    });

    if (readChoice() === null) {
      open();
    }
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
