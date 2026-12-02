(() => {
  'use strict';

  const WRAPPER_SELECTOR = '[data-mxp-honeypot="1"]';
  const INTERNAL_FIELD_NAMES = new Set([
    'mxp_hp_action',
    'mxp_hp_token',
    'mxp_hp_pow'
  ]);
  const states = new WeakMap();
  const formStates = new WeakMap();

  class StaleProofError extends Error {}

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

  function parseExcludedFieldNames(value) {
    if (!value) {
      return new Set();
    }
    try {
      const names = JSON.parse(value);
      if (!Array.isArray(names)) {
        return new Set();
      }
      return new Set(names.filter((name) => typeof name === 'string' && name !== ''));
    } catch (error) {
      return new Set();
    }
  }

  function normalizeFieldRoot(name) {
    if (typeof name !== 'string' || !name) {
      return '';
    }
    const bracket = name.indexOf('[');
    return (bracket === -1 ? name : name.slice(0, bracket)).replace(/[ .]/g, '_');
  }

  function normalizeFieldName(name) {
    const root = normalizeFieldRoot(name);
    if (!root) {
      return '';
    }
    const bracket = name.indexOf('[');
    const suffix = bracket === -1 ? '' : name.slice(bracket);
    return root + suffix.replace(/\[(?:0|-?[1-9][0-9]*)?\]/g, '[]');
  }

  function normalizeFieldValue(value) {
    return value.replace(/\r\n?/g, '\n');
  }

  function utf8Encode(value) {
    const bytes = [];
    for (let index = 0; index < value.length; index += 1) {
      let codePoint = value.charCodeAt(index);
      if (codePoint >= 0xd800 && codePoint <= 0xdbff) {
        const next = value.charCodeAt(index + 1);
        if (next >= 0xdc00 && next <= 0xdfff) {
          codePoint = 0x10000 + ((codePoint - 0xd800) << 10) + (next - 0xdc00);
          index += 1;
        } else {
          codePoint = 0xfffd;
        }
      } else if (codePoint >= 0xdc00 && codePoint <= 0xdfff) {
        codePoint = 0xfffd;
      }

      if (codePoint <= 0x7f) {
        bytes.push(codePoint);
      } else if (codePoint <= 0x7ff) {
        bytes.push(0xc0 | (codePoint >> 6), 0x80 | (codePoint & 0x3f));
      } else if (codePoint <= 0xffff) {
        bytes.push(
          0xe0 | (codePoint >> 12),
          0x80 | ((codePoint >> 6) & 0x3f),
          0x80 | (codePoint & 0x3f)
        );
      } else {
        bytes.push(
          0xf0 | (codePoint >> 18),
          0x80 | ((codePoint >> 12) & 0x3f),
          0x80 | ((codePoint >> 6) & 0x3f),
          0x80 | (codePoint & 0x3f)
        );
      }
    }
    return new Uint8Array(bytes);
  }

  function compareBytes(left, right) {
    const length = Math.min(left.length, right.length);
    for (let index = 0; index < length; index += 1) {
      if (left[index] !== right[index]) {
        return left[index] - right[index];
      }
    }
    return left.length - right.length;
  }

  function comparePayloadEntries(left, right) {
    const nameComparison = compareBytes(left.nameBytes, right.nameBytes);
    return nameComparison || compareBytes(left.valueBytes, right.valueBytes);
  }

  // This fingerprint only avoids stale client-side replays. The server still
  // verifies the SHA-256 payload hash, so a fingerprint collision fails closed.
  function payloadFingerprint(canonicalPayload) {
    let first = 0x811c9dc5;
    let second = 0x9e3779b9;
    for (let index = 0; index < canonicalPayload.length; index += 1) {
      const codeUnit = canonicalPayload.charCodeAt(index);
      first = Math.imul(first ^ codeUnit, 0x01000193);
      second = Math.imul(second ^ codeUnit, 0x85ebca6b);
    }
    return `${canonicalPayload.length}:${first >>> 0}:${second >>> 0}`;
  }

  function shouldIncludeField(name, state) {
    return typeof name === 'string' &&
      name !== '' &&
      !INTERNAL_FIELD_NAMES.has(name) &&
      !state.excludedFieldNames.has(normalizeFieldRoot(name)) &&
      name !== state.decoyName;
  }

  function appendPayloadEntry(entries, name, value, state) {
    if (typeof value !== 'string' || !shouldIncludeField(name, state)) {
      return;
    }
    const normalizedName = normalizeFieldName(name);
    if (!normalizedName) {
      return;
    }
    const normalizedValue = normalizeFieldValue(value);
    entries.push({
      name: normalizedName,
      nameBytes: utf8Encode(normalizedName),
      value: normalizedValue,
      valueBytes: utf8Encode(normalizedValue)
    });
  }

  function collectCanonicalPayload(state, submitter = null) {
    const entries = [];
    const data = new FormData(state.form);
    data.forEach((value, name) => {
      if (typeof value === 'string') {
        appendPayloadEntry(entries, name, value, state);
      }
    });
    if (submitter && submitter.form === state.form && submitter.name) {
      appendPayloadEntry(entries, submitter.name, submitter.value, state);
    }
    entries.sort(comparePayloadEntries);

    let canonical = '';
    entries.forEach((entry) => {
      canonical += `${entry.nameBytes.length}:${entry.name}:${entry.valueBytes.length}:`;
      canonical += entry.value;
    });
    return canonical;
  }

  function payloadHash(canonicalPayload) {
    if (!window.crypto || !window.crypto.subtle) {
      return Promise.reject(new Error('Web Crypto is unavailable.'));
    }
    return window.crypto.subtle.digest('SHA-256', utf8Encode(canonicalPayload))
      .then((digest) => Array.from(
        new Uint8Array(digest),
        (byte) => (`0${byte.toString(16)}`).slice(-2)
      ).join(''));
  }

  function currentPayload(state, submitter) {
    try {
      const canonicalPayload = collectCanonicalPayload(state, submitter);
      const fingerprint = payloadFingerprint(canonicalPayload);
      return payloadHash(canonicalPayload).then((hash) => ({ fingerprint, hash }));
    } catch (error) {
      return Promise.reject(error);
    }
  }

  function requestToken(wrapper) {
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
    body.set('request_nonce', `${Date.now()}-${Math.random().toString(36).slice(2)}`);

    return fetch(endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
        'Pragma': 'no-cache',
        'X-MXP-Honeypot': '1'
      },
      body: body.toString()
    })
      .then((response) => {
        if (!response.ok) {
          throw new Error(`Honeypot token request failed with HTTP ${response.status}.`);
        }
        return response.json();
      })
      .then((responsePayload) => {
        const data = responsePayload && responsePayload.success === true ? responsePayload.data : null;
        if (
          !data ||
          typeof data.token !== 'string' ||
          typeof data.honeypot_field !== 'string' ||
          data.action !== formAction ||
          data.context !== formContext
        ) {
          throw new Error('Honeypot token response is invalid.');
        }
        return data;
      });
  }

  function applyToken(wrapper, state, data) {
    const issuedAt = asTimestamp(data.issued_at);
    const serverTime = asTimestamp(data.server_time);
    const minSubmitAt = asTimestamp(data.min_submit_at);
    const expiresAt = asTimestamp(data.expires_at);
    const difficulty = Number(data.pow_difficulty);
    if (
      !issuedAt ||
      !serverTime ||
      minSubmitAt < issuedAt ||
      expiresAt <= minSubmitAt ||
      data.pow_required !== true ||
      !Number.isInteger(difficulty) ||
      difficulty < 8 ||
      difficulty > 24
    ) {
      throw new Error('Proof-of-work challenge is invalid.');
    }

    const tokenInput = wrapper.querySelector('input[name="mxp_hp_token"]');
    const actionInput = wrapper.querySelector('input[name="mxp_hp_action"]');
    const decoyInput = wrapper.querySelector('input[type="text"]');
    const powInput = wrapper.querySelector('input[name="mxp_hp_pow"]');
    if (!tokenInput || !actionInput || !decoyInput || !powInput) {
      throw new Error('Honeypot form fields are incomplete.');
    }

    tokenInput.value = data.token;
    actionInput.value = wrapper.dataset.formAction || '';
    decoyInput.name = data.honeypot_field;
    decoyInput.value = '';
    powInput.value = '';
    state.decoyName = data.honeypot_field;
    state.difficulty = difficulty;
    state.serverOffset = serverTime - nowSeconds();
    state.minSubmitAt = minSubmitAt;
    state.expiresAt = expiresAt;
    state.preparedPayloadHash = '';
    state.preparedPayloadFingerprint = '';
    state.ready = false;
    wrapper.dataset.serverTime = String(serverTime);
    wrapper.dataset.issuedAt = String(issuedAt);
    wrapper.dataset.minSubmitAt = String(minSubmitAt);
    wrapper.dataset.expiresAt = String(expiresAt);
    wrapper.dataset.powDifficulty = String(difficulty);
  }

  function challengeIsUsable(wrapper, state) {
    const tokenInput = wrapper.querySelector('input[name="mxp_hp_token"]');
    return !!tokenInput &&
      tokenInput.value !== '' &&
      Number.isInteger(state.difficulty) &&
      state.difficulty >= 8 &&
      state.difficulty <= 24 &&
      state.expiresAt > serverNowSeconds(state) + 5;
  }

  function stopWorker(state) {
    const worker = state.worker;
    const reject = state.workerReject;
    state.worker = null;
    state.workerReject = null;
    if (worker) {
      worker.terminate();
    }
    if (reject) {
      reject(new StaleProofError('Proof-of-work payload changed.'));
    }
  }

  function solvePow(wrapper, state, token, difficulty, hash) {
    const workerUrl = wrapper.dataset.powWorker || '';
    if (!workerUrl || typeof Worker !== 'function') {
      return Promise.reject(new Error('Proof-of-work worker is unavailable.'));
    }

    return new Promise((resolve, reject) => {
      const worker = new Worker(workerUrl);
      state.worker = worker;
      state.workerReject = reject;

      const clearWorker = () => {
        if (state.worker === worker) {
          state.worker = null;
          state.workerReject = null;
        }
        worker.terminate();
      };

      worker.addEventListener('message', (event) => {
        const counter = event.data && event.data.counter;
        if (!Number.isInteger(counter) || counter < 0 || counter > 2147483647) {
          clearWorker();
          reject(new Error('Proof-of-work result is invalid.'));
          return;
        }
        clearWorker();
        resolve(counter);
      }, { once: true });
      worker.addEventListener('error', () => {
        clearWorker();
        reject(new Error('Proof-of-work worker failed.'));
      }, { once: true });
      worker.postMessage({ token, difficulty, payloadHash: hash });
    });
  }

  function preparePow(wrapper, state, submitter = null) {
    if (state.prepareTimer) {
      window.clearTimeout(state.prepareTimer);
      state.prepareTimer = null;
    }
    if (state.preparePromise) {
      const pending = state.preparePromise;
      return pending
        .catch((error) => {
          if (!(error instanceof StaleProofError)) {
            throw error;
          }
        })
        .then(() => preparePow(wrapper, state, submitter));
    }

    const revision = state.revision;
    const operation = currentPayload(state, submitter)
      .then((payload) => {
        if (revision !== state.revision) {
          throw new StaleProofError('Form values changed before proof preparation.');
        }
        if (
          state.ready &&
          state.preparedPayloadHash === payload.hash &&
          state.expiresAt > serverNowSeconds(state) + 5
        ) {
          return null;
        }

        state.ready = false;
        const challenge = challengeIsUsable(wrapper, state)
          ? Promise.resolve()
          : requestToken(wrapper).then((data) => applyToken(wrapper, state, data));
        return challenge.then(() => {
          if (revision !== state.revision) {
            throw new StaleProofError('Form values changed before challenge solving.');
          }
          const tokenInput = wrapper.querySelector('input[name="mxp_hp_token"]');
          if (!tokenInput) {
            throw new Error('Proof-of-work token field is unavailable.');
          }
          return solvePow(wrapper, state, tokenInput.value, state.difficulty, payload.hash)
            .then((counter) => currentPayload(state, submitter)
              .then((current) => ({ counter, current, prepared: payload })));
        });
      })
      .then((result) => {
        if (null === result) {
          return;
        }
        if (revision !== state.revision || result.current.hash !== result.prepared.hash) {
          throw new StaleProofError('Form values changed during proof-of-work.');
        }
        if (state.expiresAt <= serverNowSeconds(state)) {
          state.expiresAt = 0;
          throw new Error('Proof-of-work challenge expired during solving.');
        }
        const powInput = wrapper.querySelector('input[name="mxp_hp_pow"]');
        if (!powInput) {
          throw new Error('Proof-of-work result field is unavailable.');
        }
        powInput.value = String(result.counter);
        state.preparedPayloadFingerprint = result.prepared.fingerprint;
        state.preparedPayloadHash = result.prepared.hash;
        state.ready = true;
      })
      .finally(() => {
        if (state.preparePromise === operation) {
          state.preparePromise = null;
        }
      });

    state.preparePromise = operation;
    return operation.catch((error) => {
      if (error instanceof StaleProofError && state.submissionQueued) {
        return preparePow(wrapper, state, submitter);
      }
      throw error;
    });
  }

  function getDefaultSubmitter(form) {
    return form.querySelector(
      'button:not([type]):not([disabled]), button[type="submit"]:not([disabled]), input[type="submit"]:not([disabled])'
    );
  }

  function invalidatePow(wrapper, state, delay = 1500) {
    state.revision += 1;
    state.ready = false;
    state.preparedPayloadHash = '';
    state.preparedPayloadFingerprint = '';
    const powInput = wrapper.querySelector('input[name="mxp_hp_pow"]');
    if (powInput) {
      powInput.value = '';
    }
    stopWorker(state);
    if (state.prepareTimer) {
      window.clearTimeout(state.prepareTimer);
    }
    state.prepareTimer = window.setTimeout(() => {
      state.prepareTimer = null;
      preparePow(wrapper, state, getDefaultSubmitter(state.form)).catch(() => {
        // Submission retries preparation and remains fail-closed on failure.
      });
    }, delay);
  }

  function setStatus(wrapper, state, kind) {
    const status = wrapper.querySelector('[data-mxp-pow-status="1"]');
    if (!status) {
      return;
    }
    if ('pending' === kind) {
      status.style.cssText = 'display:block;margin:.5em 0;';
      status.textContent = wrapper.dataset.powPendingText || 'Completing security verification. Please wait...';
      return;
    }
    if ('error' === kind) {
      status.style.cssText = 'display:block;margin:.5em 0;color:#b32d2e;';
      status.textContent = wrapper.dataset.powErrorText || 'Security verification could not be completed. Please try again.';
      return;
    }
    status.style.cssText = state.statusHiddenStyle;
    status.textContent = '';
  }

  function setBusy(wrapper, state, busy, submitter = null) {
    state.form.setAttribute('aria-busy', busy ? 'true' : 'false');
    if (busy) {
      state.busySubmitter = submitter;
      state.submitterWasDisabled = !!(submitter && submitter.disabled);
      if (submitter && !submitter.disabled) {
        submitter.disabled = true;
      }
      setStatus(wrapper, state, 'pending');
      return;
    }
    if (state.busySubmitter && !state.submitterWasDisabled) {
      state.busySubmitter.disabled = false;
    }
    state.busySubmitter = null;
    state.submitterWasDisabled = false;
    setStatus(wrapper, state, '');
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

  function dispatchSubmitFallback(state, submitter) {
    let submitEvent;
    if (typeof Event === 'function') {
      submitEvent = new Event('submit', { bubbles: true, cancelable: true });
    } else {
      submitEvent = document.createEvent('Event');
      submitEvent.initEvent('submit', true, true);
    }
    try {
      Object.defineProperty(submitEvent, 'submitter', {
        configurable: true,
        value: submitter
      });
    } catch (error) {
      // Older browsers expose no submitter property; integrations can still
      // handle the bubbling submit event before native fallback.
    }
    const shouldSubmitNatively = state.form.dispatchEvent(submitEvent);
    if (shouldSubmitNatively) {
      submitDirectly(state.form, submitter);
    }
  }

  function resumeSubmission(wrapper, state, submitter) {
    const delay = Math.max(0, (state.minSubmitAt - serverNowSeconds(state)) * 1000);
    window.setTimeout(() => {
      state.submissionQueued = false;
      setBusy(wrapper, state, false);
      if (typeof state.form.requestSubmit === 'function') {
        try {
          if (submitter && submitter.form === state.form) {
            state.form.requestSubmit(submitter);
          } else {
            state.form.requestSubmit();
          }
          return;
        } catch (error) {
          // Fall through to the event-based compatibility path.
        }
      }
      dispatchSubmitFallback(state, submitter);
    }, delay);
  }

  function getSubmitter(event, form) {
    return event.submitter || getDefaultSubmitter(form);
  }

  function hasUsableProof(state, submitter) {
    const serverNow = serverNowSeconds(state);
    if (
      !state.ready ||
      state.expiresAt <= serverNow + 5 ||
      serverNow < state.minSubmitAt
    ) {
      return false;
    }
    try {
      const canonicalPayload = collectCanonicalPayload(state, submitter);
      return state.preparedPayloadFingerprint === payloadFingerprint(canonicalPayload);
    } catch (error) {
      return false;
    }
  }

  function handleSubmit(event, wrapper, state) {
    const submitter = getSubmitter(event, state.form);
    if (hasUsableProof(state, submitter)) {
      return;
    }

    event.preventDefault();
    event.stopImmediatePropagation();
    if (state.submissionQueued) {
      return;
    }

    state.submissionQueued = true;
    setBusy(wrapper, state, true, submitter);
    preparePow(wrapper, state, submitter)
      .then(() => resumeSubmission(wrapper, state, submitter))
      .catch(() => {
        state.submissionQueued = false;
        setBusy(wrapper, state, false);
        setStatus(wrapper, state, 'error');
      });
  }

  function isPayloadControl(target, state) {
    return target &&
      target.form === state.form &&
      target.type !== 'file' &&
      shouldIncludeField(target.name, state);
  }

  function setupWrapper(wrapper) {
    if (!(wrapper instanceof HTMLElement) || states.has(wrapper)) {
      return;
    }
    const form = wrapper.closest('form');
    if (!form || form.dataset.mxpHoneypotBound === '1') {
      return;
    }

    const decoyInput = wrapper.querySelector('input[type="text"]');
    const status = wrapper.querySelector('[data-mxp-pow-status="1"]');
    const serverTime = asTimestamp(wrapper.dataset.serverTime);
    const state = {
      busySubmitter: null,
      decoyName: decoyInput ? decoyInput.name : '',
      difficulty: Number(wrapper.dataset.powDifficulty),
      excludedFieldNames: parseExcludedFieldNames(wrapper.dataset.excludedPayloadFields),
      // Always replace the HTML-embedded token. Cached login pages must not pin
      // a stale risk level or replay one challenge across visitors.
      expiresAt: 0,
      form,
      minSubmitAt: asTimestamp(wrapper.dataset.minSubmitAt),
      preparedPayloadFingerprint: '',
      preparedPayloadHash: '',
      preparePromise: null,
      prepareTimer: null,
      ready: false,
      revision: 0,
      serverOffset: serverTime ? serverTime - nowSeconds() : 0,
      statusHiddenStyle: status ? status.style.cssText : '',
      submissionQueued: false,
      submitterWasDisabled: false,
      worker: null,
      workerReject: null
    };
    states.set(wrapper, state);
    formStates.set(form, { wrapper, state });
    form.dataset.mxpHoneypotBound = '1';
    form.addEventListener('focusin', (event) => {
      if (isPayloadControl(event.target, state) && !state.ready) {
        invalidatePow(wrapper, state, 300);
      }
    });
    const invalidateFromInput = (event) => {
      if (isPayloadControl(event.target, state)) {
        invalidatePow(wrapper, state);
      }
    };
    form.addEventListener('input', invalidateFromInput);
    form.addEventListener('change', invalidateFromInput);
    form.addEventListener('reset', () => {
      window.setTimeout(() => {
        state.submissionQueued = false;
        setBusy(wrapper, state, false);
        invalidatePow(wrapper, state);
      }, 0);
    });
  }

  function setupAll(root = document) {
    root.querySelectorAll(WRAPPER_SELECTOR).forEach(setupWrapper);
  }

  function initialize() {
    // Run before form-level async gates. Once the proof is ready, the same
    // event passes through so those gates can perform their normal resubmit.
    document.addEventListener('submit', (event) => {
      const entry = formStates.get(event.target);
      if (entry) {
        handleSubmit(event, entry.wrapper, entry.state);
      }
    }, true);
    // Re-check after non-canceling form handlers. They can synchronously
    // change successful controls after the capture listener prepared proof.
    document.addEventListener('submit', (event) => {
      const entry = formStates.get(event.target);
      if (entry && !event.defaultPrevented) {
        handleSubmit(event, entry.wrapper, entry.state);
      }
    });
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
        invalidatePow(wrapper, state, 0);
      }
    });
  });
})();
