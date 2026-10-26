(() => {
  'use strict';

  const WRAPPER_SELECTOR = '[data-mxp-honeypot="1"]';
  const states = new WeakMap();

  function nowSeconds() {
    return Math.floor(Date.now() / 1000);
  }

  function asTimestamp(value) {
    const parsed = Number(value);
    return Number.isFinite(parsed) && Math.floor(parsed) === parsed ? parsed : 0;
  }

  function serverNowSeconds(state) {
    return nowSeconds() + state.serverOffset;
  }

  function refreshToken(wrapper, state) {
    if (state.refreshPromise) {
      return state.refreshPromise;
    }

    const endpoint = wrapper.dataset.endpoint || '';
    const formAction = wrapper.dataset.formAction || '';
    const formContext = wrapper.dataset.formContext || '';
    if (!endpoint || !formAction) {
      return Promise.reject(new Error('Honeypot token endpoint is unavailable.'));
    }

    const body = new URLSearchParams();
    body.set('action', 'mxp_honeypot_token');
    body.set('form_action', formAction);
    body.set('form_context', formContext);
    state.refreshPromise = fetch(endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
      },
      body: body.toString()
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error(`Honeypot token request failed with HTTP ${response.status}.`);
        }
        return response.json();
      })
      .then((payload) => {
        const data = payload && payload.success === true ? payload.data : null;
        if (
          !data ||
          typeof data.token !== 'string' ||
          typeof data.honeypot_field !== 'string' ||
          data.action !== formAction ||
          data.context !== formContext
        ) {
          throw new Error('Honeypot token response is invalid.');
        }

        const issuedAt = asTimestamp(data.issued_at);
        const serverTime = asTimestamp(data.server_time);
        const minSubmitAt = asTimestamp(data.min_submit_at);
        const expiresAt = asTimestamp(data.expires_at);
        if (!issuedAt || !serverTime || minSubmitAt < issuedAt || expiresAt <= minSubmitAt) {
          throw new Error('Honeypot token timestamps are invalid.');
        }

        const tokenInput = wrapper.querySelector('input[name="mxp_hp_token"]');
        const actionInput = wrapper.querySelector('input[name="mxp_hp_action"]');
        const decoyInput = wrapper.querySelector('input[type="text"]');
        if (!tokenInput || !actionInput || !decoyInput) {
          throw new Error('Honeypot form fields are incomplete.');
        }

        tokenInput.value = data.token;
        actionInput.value = formAction;
        decoyInput.name = data.honeypot_field;
        decoyInput.value = '';
        state.serverOffset = serverTime - nowSeconds();
        state.minSubmitAt = minSubmitAt;
        state.expiresAt = expiresAt;
        state.ready = true;
        wrapper.dataset.issuedAt = String(issuedAt);
        wrapper.dataset.minSubmitAt = String(state.minSubmitAt);
        wrapper.dataset.expiresAt = String(state.expiresAt);
      })
      .finally(() => {
        state.refreshPromise = null;
      });

    return state.refreshPromise;
  }

  function submitDirectly(form, submitter) {
    let submitterField = null;
    if (submitter && submitter.form === form && submitter.name) {
      submitterField = document.createElement('input');
      submitterField.type = 'hidden';
      submitterField.name = submitter.name;
      submitterField.value = submitter.value;
      form.appendChild(submitterField);
    }

    HTMLFormElement.prototype.submit.call(form);
    if (submitterField && submitterField.parentNode) {
      submitterField.parentNode.removeChild(submitterField);
    }
  }

  function resumeSubmission(form, submitter, state) {
    const delay = Math.max(0, (state.minSubmitAt - serverNowSeconds(state)) * 1000);
    window.setTimeout(() => {
      state.resuming = true;
      if (typeof form.requestSubmit === 'function') {
        try {
          if (submitter && submitter.form === form) {
            form.requestSubmit(submitter);
          } else {
            form.requestSubmit();
          }
          window.setTimeout(() => {
            state.resuming = false;
            state.submissionQueued = false;
          }, 0);
          return;
        } catch (error) {
          state.resuming = false;
          state.submissionQueued = false;
        }
      }
      submitDirectly(form, submitter);
      state.resuming = false;
      state.submissionQueued = false;
    }, delay);
  }

  function getSubmitter(event) {
    return event.submitter || event.currentTarget.querySelector('button:not([type]), button[type="submit"], input[type="submit"]');
  }

  function handleSubmit(event, wrapper, state) {
    if (state.resuming) {
      state.resuming = false;
      state.submissionQueued = false;
      return;
    }

    const now = serverNowSeconds(state);
    const tokenNeedsRefresh = !state.ready || state.expiresAt <= now + 5;
    if (state.refreshPromise || tokenNeedsRefresh) {
      event.preventDefault();
      event.stopImmediatePropagation();
      if (state.submissionQueued) {
        return;
      }
      state.submissionQueued = true;
      const form = event.currentTarget;
      const submitter = getSubmitter(event);
      const refresh = state.refreshPromise || refreshToken(wrapper, state);
      refresh
        .then(() => resumeSubmission(form, submitter, state))
        .catch(() => resumeSubmission(form, submitter, state));
      return;
    }

    if (now < state.minSubmitAt) {
      event.preventDefault();
      event.stopImmediatePropagation();
      if (state.submissionQueued) {
        return;
      }
      state.submissionQueued = true;
      resumeSubmission(event.currentTarget, getSubmitter(event), state);
    }
  }

  function setupWrapper(wrapper) {
    if (!(wrapper instanceof HTMLElement) || states.has(wrapper)) {
      return;
    }
    const form = wrapper.closest('form');
    if (!form || form.dataset.mxpHoneypotBound === '1') {
      return;
    }

    const state = {
      expiresAt: asTimestamp(wrapper.dataset.expiresAt),
      minSubmitAt: asTimestamp(wrapper.dataset.minSubmitAt),
      ready: true,
      refreshPromise: null,
      resuming: false,
      serverOffset: 0,
      submissionQueued: false
    };
    states.set(wrapper, state);
    form.dataset.mxpHoneypotBound = '1';
    form.addEventListener('submit', (event) => handleSubmit(event, wrapper, state), true);
    form.addEventListener('reset', () => {
      window.setTimeout(() => {
        state.resuming = false;
        state.submissionQueued = false;
        state.ready = false;
        refreshToken(wrapper, state).catch(() => {
          // A later submit retries refresh and server validation remains fail-closed.
        });
      }, 0);
    });
    refreshToken(wrapper, state).catch(() => {
      // Keep the signed server-rendered token as a fail-closed fallback.
    });
  }

  function setupAll(root = document) {
    root.querySelectorAll(WRAPPER_SELECTOR).forEach(setupWrapper);
  }

  function initialize() {
    setupAll();
    const observer = new MutationObserver((mutations) => {
      mutations.forEach((mutation) => {
        mutation.addedNodes.forEach((node) => {
          if (!(node instanceof Element)) {
            return;
          }
          if (node.matches(WRAPPER_SELECTOR)) {
            setupWrapper(node);
          }
          setupAll(node);
        });
      });
    });
    observer.observe(document.documentElement, { childList: true, subtree: true });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initialize, { once: true });
  } else {
    initialize();
  }

  window.addEventListener('pageshow', (event) => {
    if (!event.persisted) {
      return;
    }
    document.querySelectorAll(WRAPPER_SELECTOR).forEach((wrapper) => {
      const state = states.get(wrapper);
      if (state) {
        refreshToken(wrapper, state).catch(() => {
          // Submission remains protected by server-side expiry validation.
        });
      }
    });
  });
})();
