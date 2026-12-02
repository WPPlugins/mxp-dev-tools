(function () {
  'use strict';
  const __ = window.wp.i18n.__;

  const config = window.MxpFeedbackReporter || null;
  const runtime = window.MxpFeedbackReporterRuntime || {};
  try {
    delete window.MxpFeedbackReporterRuntime;
  } catch (runtimeCleanupError) {
    window.MxpFeedbackReporterRuntime = undefined;
  }
  if (!config || !config.restUrl || !config.powChallengeUrl || !config.powWorkerUrl || (!config.nonce && !config.isAnonymous)) {
    return;
  }

  const state = {
    button: null,
    overlay: null,
    annotatedBlob: null,
    originalBlob: null,
    videoBlob: null,
    submitting: false,
    consoleErrors: [],
    lastFocus: null,
    uiLocked: false,
    scrollLock: null,
    snapdomPromise: null,
  };

  const reportTransport = reportTransportFactory();

  function label(key, fallback) {
    return (config.labels && config.labels[key]) || fallback;
  }


  const originalConsoleError = window.console && window.console.error;
  let wrappedConsoleError = null;
  if (originalConsoleError) {
    wrappedConsoleError = function () {
      try {
        state.consoleErrors.push(Array.prototype.slice.call(arguments).map(String).join(' '));
        state.consoleErrors = state.consoleErrors.slice(-10);
      } catch (err) {}
      return originalConsoleError.apply(this, arguments);
    };
    window.console.error = wrappedConsoleError;
  }

  const recordWindowError = function (event) {
    state.consoleErrors.push([event.message, event.filename, event.lineno].filter(Boolean).join(' '));
    state.consoleErrors = state.consoleErrors.slice(-10);
  };
  window.addEventListener('error', recordWindowError);
  window.addEventListener('pagehide', function () {
    window.removeEventListener('error', recordWindowError);
    if (wrappedConsoleError && window.console && window.console.error === wrappedConsoleError) {
      window.console.error = originalConsoleError;
    }
  }, { once: true });

  function onReady(callback) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', callback);
    } else {
      callback();
    }
  }

  onReady(function () {
    createButton();
  });

  function createButton() {
    const button = document.createElement('button');
    button.type = 'button';
    const surface = config.surface === 'admin' ? 'admin' : 'front';
    const mode = surface === 'admin' ? (config.adminButtonMode || 'subtle-tab') : 'standard';
    button.className = 'mxp-feedback-button mxp-feedback-ignore mxp-feedback-' + (config.position || 'bottom-right') + ' mxp-feedback-surface-' + surface + ' mxp-feedback-mode-' + mode;
    button.textContent = label('button', 'Report issue');
    button.setAttribute('aria-label', label('buttonAria', button.textContent));
    button.title = label('buttonAria', button.textContent);
    button.addEventListener('click', startReport);
    document.body.appendChild(button);
    state.button = button;
  }

  async function startReport() {
    if (state.submitting) {
      return;
    }
    state.lastFocus = document.activeElement;
    state.videoBlob = null;
    if (canRecordScreen()) {
      openCaptureModeDialog();
      return;
    }
    startScreenshotReport();
  }

  async function startScreenshotReport() {
    setButtonLoading(true);
    try {
      const blob = await capturePage();
      state.originalBlob = blob;
      state.videoBlob = null;
      hideStatus();
      setButtonLoading(false);
      lockFeedbackUi();
      openPainter(blob);
    } catch (err) {
      setButtonLoading(false);
      lockFeedbackUi();
      showFormError('capture_failed', err && err.message ? err.message : 'Screen capture failed.');
    }
  }

  async function startVideoReport() {
    if (openRecordingController()) {
      setButtonLoading(false);
      showTemporaryStatus(label('recorderOpened', 'Recording controller opened in a separate window. Use that window to start and stop recording.'));
      restoreFocus();
      return;
    }
    startInlineVideoReport();
  }

  async function startInlineVideoReport() {
    setButtonLoading(true);
    showStatus(label('recording', 'Select a screen, window, or tab. Recording stops automatically after 60 seconds.'));
    try {
      const recording = await recordScreenClip();
      state.originalBlob = recording.screenshotBlob;
      state.videoBlob = recording.videoBlob;
      hideStatus();
      setButtonLoading(false);
      lockFeedbackUi();
      openPainter(recording.screenshotBlob);
    } catch (err) {
      setButtonLoading(false);
      lockFeedbackUi();
      showFormError('recording_failed', err && err.message ? err.message : label('recordingFailed', 'Screen recording failed.'));
    }
  }

  function openCaptureModeDialog() {
    lockFeedbackUi();
    setButtonLoading(false);
    const modal = document.createElement('div');
    modal.className = 'mxp-feedback-modal mxp-feedback-ignore';
    modal.setAttribute('role', 'dialog');
    modal.setAttribute('aria-modal', 'true');
    modal.innerHTML = '' +
      '<div class="mxp-feedback-dialog mxp-feedback-mode-dialog">' +
      '<button type="button" class="mxp-feedback-close" aria-label="' + escapeHtml(label('cancel', 'Close')) + '">×</button>' +
      '<h2>' + escapeHtml(label('captureModeTitle', 'Choose capture mode')) + '</h2>' +
      '<p class="mxp-feedback-help">' + escapeHtml(label('captureModeHelp', 'Send a screenshot, or record a short clip when motion or steps matter.')) + '</p>' +
      '<div class="mxp-feedback-mode-actions">' +
      '<button type="button" class="mxp-feedback-mode-card" data-action="screenshot"><strong>' + escapeHtml(label('captureScreenshot', 'Screenshot')) + '</strong><span>' + escapeHtml(label('captureScreenshotHelp', 'Capture the current view and annotate it.')) + '</span></button>' +
      '<button type="button" class="mxp-feedback-mode-card" data-action="video"><strong>' + escapeHtml(label('recordScreen', 'Record screen')) + '</strong><span>' + escapeHtml(label('recordScreenHelp', 'Record up to 60 seconds and attach the clip with the screenshot.')) + '</span></button>' +
      '</div>' +
      '</div>';
    document.body.appendChild(modal);
    const close = function () {
      if (modal.parentNode) {
        modal.parentNode.removeChild(modal);
      }
      unlockFeedbackUi();
      restoreFocus();
    };
    modal.querySelector('.mxp-feedback-close').addEventListener('click', close);
    modal.querySelector('[data-action="screenshot"]').addEventListener('click', function () {
      if (modal.parentNode) {
        modal.parentNode.removeChild(modal);
      }
      unlockFeedbackUi();
      startScreenshotReport();
    });
    modal.querySelector('[data-action="video"]').addEventListener('click', function () {
      if (modal.parentNode) {
        modal.parentNode.removeChild(modal);
      }
      unlockFeedbackUi();
      startVideoReport();
    });
    modal.addEventListener('keydown', trapKeys);
    focusWithoutScroll(modal.querySelector('[data-action="screenshot"]'));
  }

  function openRecordingController() {
    if (!canRecordScreen()) {
      return false;
    }
    let popup = null;
    try {
      popup = window.open('', 'mxp-feedback-recorder-' + Date.now(), 'popup=yes,width=520,height=760,resizable=yes,scrollbars=yes');
    } catch (err) {
      popup = null;
    }
    if (!popup || popup.closed) {
      return false;
    }
    const labels = config.labels || {};
    const privacy = installRecordingPrivacyBridge();
    window.MxpFeedbackRecordingPrivacy = privacy.bridge;
    const payload = Object.assign(currentReportPayload(), {
      privacyToken: privacy.token,
      labels: {
        title: labels.recorderTitle || __('Recording Controls', 'mxp-dev-tools'),
        intro: labels.recorderIntro || __('Recording controls stay in this separate window. Navigating away from or refreshing the original page will not interrupt recording.', 'mxp-dev-tools'),
        start: labels.recorderStart || __('Choose Recording Source', 'mxp-dev-tools'),
        recordingActive: labels.recordingActive || __('Recording', 'mxp-dev-tools'),
        recordingRemaining: labels.recordingRemaining || __('Recording, time remaining: ', 'mxp-dev-tools'),
        stopRecording: labels.stopRecording || __('Stop Recording', 'mxp-dev-tools'),
        stoppingRecording: labels.stoppingRecording || __('Stopping...', 'mxp-dev-tools'),
        preparing: labels.recorderPreparing || __('Preparing recording...', 'mxp-dev-tools'),
        reviewTitle: labels.recorderReviewTitle || __('Review and Submit Recording', 'mxp-dev-tools'),
        reviewHelp: labels.recorderReviewHelp || __('Please describe the issue. The cover screenshot and recording will be submitted with your report.', 'mxp-dev-tools'),
        videoPreview: labels.videoPreview || __('Recording Preview', 'mxp-dev-tools'),
        screenshotPreview: labels.screenshotPreview || __('Cover Screenshot Preview', 'mxp-dev-tools'),
        messageLabel: labels.messageLabel || __('Issue Description', 'mxp-dev-tools'),
        required: labels.required || __('Required', 'mxp-dev-tools'),
        placeholder: labels.placeholder || __('Describe the issue you just recorded', 'mxp-dev-tools'),
        submit: labels.submit || __('Submit Report', 'mxp-dev-tools'),
        sending: labels.sending || __('Submitting...', 'mxp-dev-tools'),
        successTitle: labels.successTitle || __('Report Submitted', 'mxp-dev-tools'),
        success: labels.success || __('Submitted. Tracking code:', 'mxp-dev-tools'),
        done: labels.done || __('Done', 'mxp-dev-tools'),
        cancel: labels.cancel || __('Cancel', 'mxp-dev-tools'),
        unsupported: labels.recordingUnsupported || __('This browser does not support screen recording.', 'mxp-dev-tools'),
        failed: labels.recordingFailed || __('Screen recording failed or was canceled.', 'mxp-dev-tools'),
        tooLarge: labels.videoTooLarge || __('The recording is too large. Shorten the recording and try again.', 'mxp-dev-tools'),
        emptyMessage: labels.emptyMessage || __('Please describe the issue.', 'mxp-dev-tools'),
        submitFailed: labels.error || __('Submission failed. Please try again later.', 'mxp-dev-tools')
      }
    });
    try {
      popup.document.open();
      popup.document.write(recordingControllerHtml(payload));
      popup.document.close();
      window.setTimeout(function () {
        try {
          delete window.MxpFeedbackRecordingPrivacy;
          if (!popup.closed && (!popup.document.body || popup.document.body.getAttribute('data-mxp-recorder-ready') !== '1')) {
            popup.close();
            startInlineVideoReport();
          }
        } catch (fallbackErr) {
          startInlineVideoReport();
        }
      }, 1200);
      popup.focus();
      return true;
    } catch (err) {
      try {
        delete window.MxpFeedbackRecordingPrivacy;
      } catch (privacyCleanupError) {}
      try {
        popup.close();
      } catch (closeErr) {}
      return false;
    }
  }

  function installRecordingPrivacyBridge() {
    const token = 'mxp-feedback-privacy-' + Date.now() + '-' + Math.random().toString(36).slice(2);
    const bridge = {
      tokens: {},
      restores: {},
      start: null,
      stop: null
    };
    bridge.tokens[token] = true;
    bridge.start = function (requestedToken) {
      if (!requestedToken || !bridge.tokens[requestedToken]) {
        return false;
      }
      if (bridge.restores[requestedToken]) {
        bridge.stop(requestedToken);
      }
      const restoreChrome = hideFeedbackChrome();
      const restorePrivacy = preparePrivacyOverlays();
      bridge.restores[requestedToken] = function () {
        restorePrivacy();
        restoreChrome();
        delete bridge.restores[requestedToken];
      };
      return true;
    };
    bridge.stop = function (requestedToken) {
      const restore = bridge.restores[requestedToken];
      if (!restore) {
        return false;
      }
      restore();
      return true;
    };
    return {
      token: token,
      bridge: bridge
    };
  }

  function recordingControllerHtml(payload) {
    return '<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' + escapeHtml(payload.labels.title) + '</title><style>' +
      'body{margin:0;background:#f8fafc;color:#111827;font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif}button,textarea{font:inherit}.wrap{max-width:640px;margin:0 auto;padding:24px}.card{background:#fff;border:1px solid #e5e7eb;border-radius:18px;padding:20px;box-shadow:0 18px 55px rgba(15,23,42,.12)}h1{margin:0 0 8px;font-size:22px;line-height:1.25}.help{margin:0 0 16px;color:#4b5563}.actions{display:flex;flex-wrap:wrap;gap:10px;margin-top:16px}.primary,.secondary{min-height:42px;padding:10px 14px;border-radius:10px;font-weight:700;cursor:pointer}.primary{border:0;background:#0f766e;color:#fff}.primary:hover,.primary:focus{background:#0d9488;outline:3px solid rgba(13,148,136,.2)}.secondary{border:1px solid #d1d5db;background:#fff;color:#111827}.alert{margin:14px 0 0;padding:10px 12px;border:1px solid #fecaca;border-radius:10px;background:#fef2f2;color:#991b1b}.success{margin:14px 0 0;padding:12px;border-radius:10px;background:#ecfdf5;color:#065f46}.recording{display:flex;align-items:center;gap:10px;margin:16px 0;padding:12px;border-radius:999px;background:#111827;color:#fff;font-weight:700}.dot{width:10px;height:10px;border-radius:50%;background:#ef4444;box-shadow:0 0 0 0 rgba(239,68,68,.8);animation:pulse 1.2s infinite}.time{font-variant-numeric:tabular-nums}.preview{display:block;width:100%;max-height:280px;margin:8px 0 14px;border:1px solid #e5e7eb;border-radius:12px;background:#000;object-fit:contain}.cover{background:#f9fafb}.label{display:block;margin:14px 0 6px;font-weight:700}.label span{color:#dc2626;font-weight:600}textarea{box-sizing:border-box;width:100%;min-height:116px;padding:12px;border:1px solid #d1d5db;border-radius:12px;resize:vertical}textarea:focus{border-color:#0d9488;outline:3px solid rgba(13,148,136,.18)}code{font-family:ui-monospace,SFMono-Regular,Menlo,Monaco,Consolas,monospace}@keyframes pulse{0%{box-shadow:0 0 0 0 rgba(239,68,68,.8)}70%{box-shadow:0 0 0 8px rgba(239,68,68,0)}100%{box-shadow:0 0 0 0 rgba(239,68,68,0)}}' +
      '</style></head><body><div id="app" class="wrap"></div><script>const mxpFeedbackReportTransport=(' + reportTransportFactory.toString() + ')();(' + popupRecorderMain.toString() + ')(' + safeScriptJson(payload) + ');</scr' + 'ipt></body></html>';
  }

  function safeScriptJson(value) {
    return JSON.stringify(value).replace(/</g, '\\u003c').replace(/-->/g, '--\\>');
  }

  function currentReportPayload() {
    return {
      restUrl: config.restUrl,
      powChallengeUrl: config.powChallengeUrl,
      powWorkerUrl: config.powWorkerUrl,
      nonce: config.nonce || '',
      maxVideoBytes: Number(config.maxVideoBytes || 52428800),
      maxVideoSeconds: Number(config.maxVideoSeconds || 60),
      videoBitsPerSecond: Number(config.videoBitsPerSecond || 2500000),
      maxMessageLength: Number(config.maxMessageLength || 2000),
      pageUrl: window.location.href,
      pageTitle: document.title || '',
      viewportWidth: window.innerWidth || 0,
      viewportHeight: window.innerHeight || 0,
      screenWidth: window.screen && window.screen.width || 0,
      screenHeight: window.screen && window.screen.height || 0,
      devicePixelRatio: window.devicePixelRatio || 1,
      clientContext: clientContext(),
      isAnonymous: !!config.isAnonymous,
      honeypotField: config.honeypotField || ''
    };
  }

  function reportTransportFactory() {
    const appendText = function (form, key, value) {
      form.append(key, value === null || typeof value === 'undefined' ? '' : String(value));
    };
    const normalizeScalar = function (value) {
      return String(value === null || typeof value === 'undefined' ? '' : value).replace(/\r\n|\r/g, '\n');
    };
    const requestHeaders = function (payload) {
      const headers = {
        'Cache-Control': 'no-cache',
        'Pragma': 'no-cache'
      };
      if (payload.nonce) {
        headers['X-WP-Nonce'] = payload.nonce;
      }
      return headers;
    };
    const submissionFields = function (payload, message) {
      return {
        message: String(message),
        page_url: String(payload.pageUrl || ''),
        page_title: String(payload.pageTitle || ''),
        viewport_width: String(payload.viewportWidth || 0),
        viewport_height: String(payload.viewportHeight || 0),
        screen_width: String(payload.screenWidth || 0),
        screen_height: String(payload.screenHeight || 0),
        device_pixel_ratio: String(payload.devicePixelRatio || 1),
        client_context_json: JSON.stringify(payload.clientContext || {})
      };
    };
    const digestHex = async function (bytes) {
      if (!globalThis.crypto || !globalThis.crypto.subtle) {
        throw new Error('This browser cannot complete proof-of-work verification.');
      }
      const digest = new Uint8Array(await globalThis.crypto.subtle.digest('SHA-256', bytes));
      return Array.prototype.map.call(digest, function (byte) {
        return byte.toString(16).padStart(2, '0');
      }).join('');
    };
    const blobBinding = async function (blob, required) {
      if (!blob || typeof blob.arrayBuffer !== 'function' || !blob.size) {
        if (required) {
          throw new Error('The screenshot is unavailable for proof-of-work verification.');
        }
        return { sha256: '', size: '0' };
      }
      return {
        sha256: await digestHex(await blob.arrayBuffer()),
        size: String(blob.size)
      };
    };
    const payloadHash = async function (fields, screenshotBlob, videoBlob) {
      if (typeof TextEncoder !== 'function') {
        throw new Error('This browser cannot encode proof-of-work payloads.');
      }
      const screenshot = await blobBinding(screenshotBlob, true);
      const video = await blobBinding(videoBlob, false);
      const entries = Object.keys(fields).map(function (name) {
        return [name, normalizeScalar(fields[name])];
      });
      entries.push(['screenshot_sha256', screenshot.sha256]);
      entries.push(['screenshot_size', screenshot.size]);
      entries.push(['video_sha256', video.sha256]);
      entries.push(['video_size', video.size]);
      entries.sort(function (left, right) {
        return left[0] < right[0] ? -1 : (left[0] > right[0] ? 1 : 0);
      });

      const encoder = new TextEncoder();
      const chunks = [];
      let length = 0;
      entries.forEach(function (entry) {
        const nameBytes = encoder.encode(entry[0]);
        const valueBytes = encoder.encode(entry[1]);
        const prefix = encoder.encode(nameBytes.length + ':' + entry[0] + ':' + valueBytes.length + ':');
        chunks.push(prefix, valueBytes);
        length += prefix.length + valueBytes.length;
      });
      const canonical = new Uint8Array(length);
      let offset = 0;
      chunks.forEach(function (chunk) {
        canonical.set(chunk, offset);
        offset += chunk.length;
      });
      return digestHex(canonical);
    };
    const issueChallenge = async function (payload, pageUrl) {
      const body = new URLSearchParams();
      body.set('page_url', pageUrl);
      body.set('request_nonce', Date.now() + '-' + Math.random().toString(36).slice(2));
      if (payload.nonce) {
        body.set('nonce', payload.nonce);
      }
      if (payload.isAnonymous && payload.honeypotField) {
        body.set(payload.honeypotField, '');
      }
      const response = await fetch(payload.powChallengeUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: Object.assign({
          'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8'
        }, requestHeaders(payload)),
        body: body.toString()
      });
      const challenge = await response.json().catch(function () { return {}; });
      if (!response.ok || challenge.code || challenge.pow_required !== true) {
        throw new Error(challenge.message || 'Proof-of-work challenge request failed.');
      }
      const expectedScope = payload.isAnonymous ? 'anonymous' : 'authenticated';
      if (
        typeof challenge.token !== 'string' ||
        challenge.token.indexOf('feedback-v1|' + expectedScope + '|') !== 0 ||
        challenge.scope !== expectedScope ||
        !Number.isInteger(Number(challenge.server_time)) ||
        !Number.isInteger(Number(challenge.min_submit_at)) ||
        !Number.isInteger(Number(challenge.expires_at)) ||
        Number(challenge.expires_at) <= Number(challenge.min_submit_at) ||
        !Number.isInteger(Number(challenge.pow_difficulty)) ||
        Number(challenge.pow_difficulty) < 8 ||
        Number(challenge.pow_difficulty) > 24
      ) {
        throw new Error('Proof-of-work challenge response is invalid.');
      }
      return challenge;
    };
    const solveProof = function (payload, challenge, hash) {
      return new Promise(function (resolve, reject) {
        let worker;
        let settled = false;
        const finish = function (error, counter) {
          if (settled) return;
          settled = true;
          if (worker) worker.terminate();
          if (error) reject(error);
          else resolve(counter);
        };
        try {
          worker = new Worker(payload.powWorkerUrl);
          worker.addEventListener('message', function (event) {
            const counter = event.data && event.data.counter;
            if (!Number.isInteger(counter) || counter < 0 || counter > 2147483647) {
              finish(new Error('Proof-of-work worker returned an invalid result.'));
              return;
            }
            finish(null, counter);
          });
          worker.addEventListener('error', function (event) {
            event.preventDefault();
            finish(new Error('Proof-of-work worker failed.'));
          });
          worker.postMessage({
            token: challenge.token,
            difficulty: Number(challenge.pow_difficulty),
            payloadHash: hash
          });
        } catch (error) {
          finish(error);
        }
      });
    };
    const waitUntilUsable = async function (challenge) {
      const serverOffset = Number(challenge.server_time) - Math.floor(Date.now() / 1000);
      const remainingMs = Math.max(0, (Number(challenge.min_submit_at) - (Math.floor(Date.now() / 1000) + serverOffset)) * 1000);
      if (remainingMs > 0) {
        await new Promise(function (resolve) { setTimeout(resolve, remainingMs); });
      }
      if (Math.floor(Date.now() / 1000) + serverOffset >= Number(challenge.expires_at)) {
        throw new Error('Proof-of-work challenge expired before submission.');
      }
    };
    const buildFormData = function (payload, fields, screenshotBlob, videoBlob, screenshotFilename, videoFilename, challenge, counter) {
      const form = new FormData();
      if (payload.nonce) {
        form.append('nonce', payload.nonce);
      }
      Object.keys(fields).forEach(function (name) {
        appendText(form, name, fields[name]);
      });
      form.append('screenshot', screenshotBlob, screenshotFilename || 'mxp-feedback.png');
      if (videoBlob) {
        form.append('screen_recording', videoBlob, videoFilename || 'mxp-feedback.webm');
      }
      appendText(form, 'feedback_pow_token', challenge.token);
      appendText(form, 'feedback_pow_counter', counter);
      if (payload.isAnonymous && payload.honeypotField) {
        form.append(payload.honeypotField, '');
      }
      return form;
    };
    const sendReport = async function (payload, message, screenshotBlob, videoBlob, screenshotFilename, videoFilename) {
      const fields = submissionFields(payload, message);
      const work = await Promise.all([
        issueChallenge(payload, fields.page_url),
        payloadHash(fields, screenshotBlob, videoBlob)
      ]);
      const challenge = work[0];
      const counter = await solveProof(payload, challenge, work[1]);
      await waitUntilUsable(challenge);
      const response = await fetch(payload.restUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: requestHeaders(payload),
        body: buildFormData(payload, fields, screenshotBlob, videoBlob, screenshotFilename, videoFilename, challenge, counter)
      });
      const json = await response.json().catch(function () { return {}; });
      if (!response.ok || json.success === false || json.code) {
        throw new Error((json && json.message) || 'Submit failed.');
      }
      return json;
    };
    return {
      sendReport: sendReport
    };
  }

  function popupRecorderMain(payload) {
    let privacyBridge = null;
    try {
      privacyBridge = window.opener && !window.opener.closed && window.opener.MxpFeedbackRecordingPrivacy;
      if (window.opener && !window.opener.closed) {
        delete window.opener.MxpFeedbackRecordingPrivacy;
      }
    } catch (privacyBridgeError) {}
    const app = document.getElementById('app');
    const labels = payload.labels || {};
    let stream = null;
    let recorder = null;
    let video = null;
    let coverBlob = null;
    let videoBlob = null;
    let videoUrl = '';
    let coverUrl = '';
    let stopTimer = null;
    let tickTimer = null;
    let startedAt = 0;
    const chunks = [];
    document.body && document.body.setAttribute('data-mxp-recorder-ready', '1');
    const t = function (key, fallback) {
      return labels[key] || fallback;
    };
    const clearTimers = function () {
      if (stopTimer) window.clearTimeout(stopTimer);
      if (tickTimer) window.clearInterval(tickTimer);
      stopTimer = null;
      tickTimer = null;
    };
    const stopTracks = function () {
      if (stream) {
        stream.getTracks().forEach(function (track) { track.stop(); });
      }
      stream = null;
    };
    const cleanupUrls = function () {
      if (videoUrl) URL.revokeObjectURL(videoUrl);
      if (coverUrl) URL.revokeObjectURL(coverUrl);
      videoUrl = '';
      coverUrl = '';
    };
    window.addEventListener('beforeunload', function () {
      cleanupUrls();
      clearTimers();
      stopTracks();
      stopOpenerPrivacy();
    });
    const html = function (value) {
      return String(value).replace(/[&<>'"]/g, function (c) {
        return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;' })[c];
      });
    };
    const formatTime = function (seconds) {
      seconds = Math.max(0, Math.floor(Number(seconds) || 0));
      const minutes = Math.floor(seconds / 60);
      const remainder = seconds % 60;
      return String(minutes) + ':' + (remainder < 10 ? '0' : '') + String(remainder);
    };
    const delay = function (milliseconds) {
      return new Promise(function (resolve) {
        window.setTimeout(resolve, milliseconds);
      });
    };
    const startOpenerPrivacy = function () {
      try {
        if (privacyBridge && typeof privacyBridge.start === 'function') {
          return privacyBridge.start(payload.privacyToken) === true;
        }
      } catch (err) {}
      return false;
    };
    const stopOpenerPrivacy = function () {
      try {
        if (privacyBridge && typeof privacyBridge.stop === 'function') {
          privacyBridge.stop(payload.privacyToken);
        }
      } catch (err) {}
    };
    const focusWithoutScroll = function (el) {
      if (!el || typeof el.focus !== 'function') {
        return;
      }
      const x = window.pageXOffset || document.documentElement.scrollLeft || 0;
      const y = window.pageYOffset || document.documentElement.scrollTop || 0;
      try {
        el.focus({ preventScroll: true });
      } catch (err) {
        el.focus();
        window.scrollTo(x, y);
      }
    };
    const renderStart = function (message, isError) {
      cleanupUrls();
      app.innerHTML = '<section class="card"><h1>' + html(t('title', 'Recording controller')) + '</h1><p class="help">' + html(t('intro', 'This separate window keeps recording even if the original page navigates.')) + '</p><div data-message></div><div class="actions"><button type="button" class="primary" data-start>' + html(t('start', 'Choose recording source')) + '</button><button type="button" class="secondary" data-cancel>' + html(t('cancel', 'Cancel')) + '</button></div></section>';
      if (message) {
        app.querySelector('[data-message]').innerHTML = '<div class="' + (isError ? 'alert' : 'success') + '">' + html(message) + '</div>';
      }
      app.querySelector('[data-start]').addEventListener('click', startRecording);
      app.querySelector('[data-cancel]').addEventListener('click', function () {
        window.close();
      });
      focusWithoutScroll(app.querySelector('[data-start]'));
    };
    const supportedMimeType = function () {
      const candidates = ['video/webm;codecs=vp9', 'video/webm;codecs=vp8', 'video/webm', 'video/mp4'];
      if (!window.MediaRecorder || typeof window.MediaRecorder.isTypeSupported !== 'function') {
        return 'video/webm';
      }
      for (let i = 0; i < candidates.length; i++) {
        if (window.MediaRecorder.isTypeSupported(candidates[i])) {
          return candidates[i];
        }
      }
      return '';
    };
    const waitForVideoFrame = function (target) {
      return new Promise(function (resolve, reject) {
        const finish = function () {
          target.videoWidth > 0 && target.videoHeight > 0 ? resolve() : reject(new Error('No video frame.'));
        };
        const timer = window.setTimeout(finish, 1200);
        if (typeof target.requestVideoFrameCallback === 'function') {
          target.requestVideoFrameCallback(function () {
            window.clearTimeout(timer);
            finish();
          });
          return;
        }
        target.addEventListener('loadeddata', function () {
          window.clearTimeout(timer);
          finish();
        }, { once: true });
      });
    };
    const canvasToBlob = function (canvas, type, quality) {
      return new Promise(function (resolve, reject) {
        canvas.toBlob(function (blob) {
          blob ? resolve(blob) : reject(new Error('Cannot export canvas.'));
        }, type || 'image/png', quality || 0.88);
      });
    };
    const frameToBlob = async function (target) {
      const width = Math.max(1, target.videoWidth || 1);
      const height = Math.max(1, target.videoHeight || 1);
      const canvas = document.createElement('canvas');
      canvas.width = width;
      canvas.height = height;
      const ctx = canvas.getContext('2d');
      ctx.fillStyle = '#fff';
      ctx.fillRect(0, 0, width, height);
      ctx.drawImage(target, 0, 0, width, height);
      return canvasToBlob(canvas, 'image/png');
    };
    const updateRecordingUi = function () {
      const elapsed = Math.floor((Date.now() - startedAt) / 1000);
      const remaining = Math.max(0, Math.round(Number(payload.maxVideoSeconds || 60)) - elapsed);
      const time = app.querySelector('[data-time]');
      if (time) time.textContent = formatTime(remaining);
    };
    const stopRecording = function () {
      const button = app.querySelector('[data-stop]');
      if (button) {
        button.disabled = true;
        button.textContent = t('stoppingRecording', 'Stopping...');
      }
      try {
        if (recorder && recorder.state !== 'inactive') {
          recorder.stop();
        }
      } catch (err) {}
    };
    const startRecording = async function () {
      if (!window.isSecureContext || !navigator.mediaDevices || typeof navigator.mediaDevices.getDisplayMedia !== 'function' || typeof window.MediaRecorder !== 'function') {
        renderStart(t('unsupported', 'This browser does not support screen recording.'), true);
        return;
      }
      const mimeType = supportedMimeType();
      if (!mimeType) {
        renderStart(t('unsupported', 'This browser does not support screen recording.'), true);
        return;
      }
      chunks.length = 0;
      try {
        if (startOpenerPrivacy()) {
          await delay(120);
        }
        stream = await navigator.mediaDevices.getDisplayMedia({
          video: {
            cursor: 'always',
            frameRate: { ideal: 15, max: 30 }
          },
          audio: false,
          monitorTypeSurfaces: 'include',
          preferCurrentTab: false,
          selfBrowserSurface: 'include',
          surfaceSwitching: 'include',
          systemAudio: 'exclude'
        });
        video = document.createElement('video');
        video.muted = true;
        video.playsInline = true;
        video.srcObject = stream;
        await video.play();
        await waitForVideoFrame(video);
        coverBlob = await frameToBlob(video);
        recorder = new MediaRecorder(stream, {
          mimeType: mimeType,
          videoBitsPerSecond: Number(payload.videoBitsPerSecond || 2500000)
        });
        const stopped = new Promise(function (resolve, reject) {
          recorder.ondataavailable = function (event) {
            if (event.data && event.data.size > 0) chunks.push(event.data);
          };
          recorder.onerror = function (event) {
            reject(event && event.error ? event.error : new Error(t('failed', 'Screen recording failed.')));
          };
          recorder.onstop = resolve;
        });
        recorder.start(1000);
        startedAt = Date.now();
        app.innerHTML = '<section class="card"><h1>' + html(t('title', 'Recording controller')) + '</h1><p class="help">' + html(t('intro', 'This separate window keeps recording even if the original page navigates.')) + '</p><div class="recording" role="status" aria-live="polite"><span class="dot" aria-hidden="true"></span><span>' + html(t('recordingActive', 'Recording')) + '</span><strong class="time" data-time></strong></div><div class="actions"><button type="button" class="primary" data-stop>' + html(t('stopRecording', 'Stop recording')) + '</button></div></section>';
        app.querySelector('[data-stop]').addEventListener('click', stopRecording);
        stream.getVideoTracks().forEach(function (track) {
          track.addEventListener('ended', stopRecording, { once: true });
        });
        updateRecordingUi();
        tickTimer = window.setInterval(updateRecordingUi, 250);
        stopTimer = window.setTimeout(stopRecording, Math.max(1000, Number(payload.maxVideoSeconds || 60) * 1000));
        await stopped;
        await finishRecording();
      } catch (err) {
        stopOpenerPrivacy();
        clearTimers();
        stopTracks();
        renderStart(err && err.message ? err.message : t('failed', 'Screen recording failed.'), true);
      }
    };
    const finishRecording = async function () {
      clearTimers();
      app.innerHTML = '<section class="card"><h1>' + html(t('title', 'Recording controller')) + '</h1><p class="help">' + html(t('preparing', 'Preparing recording...')) + '</p></section>';
      const finalCover = await frameToBlob(video).catch(function () {
        return coverBlob;
      });
      stopTracks();
      stopOpenerPrivacy();
      videoBlob = new Blob(chunks, { type: recorder && recorder.mimeType || 'video/webm' });
      coverBlob = finalCover;
      if (!videoBlob.size || !coverBlob || !coverBlob.size) {
        renderStart(t('failed', 'Screen recording failed.'), true);
        return;
      }
      if (videoBlob.size > Number(payload.maxVideoBytes || 52428800)) {
        renderStart(t('tooLarge', 'Screen recording is too large. Please record a shorter clip.'), true);
        return;
      }
      renderReview();
    };
    const renderReview = function () {
      cleanupUrls();
      videoUrl = URL.createObjectURL(videoBlob);
      coverUrl = URL.createObjectURL(coverBlob);
      app.innerHTML = '<section class="card"><h1>' + html(t('reviewTitle', 'Review recording')) + '</h1><p class="help">' + html(t('reviewHelp', 'Describe the issue. The cover screenshot and recording will be sent together.')) + '</p><strong>' + html(t('videoPreview', 'Video preview')) + '</strong><video class="preview" controls preload="metadata" src="' + videoUrl + '"></video><strong>' + html(t('screenshotPreview', 'Screenshot preview')) + '</strong><img class="preview cover" src="' + coverUrl + '" alt=""><label class="label">' + html(t('messageLabel', 'Issue description')) + ' <span>' + html(t('required', 'Required')) + '</span></label><textarea data-message maxlength="' + Math.max(1, Number(payload.maxMessageLength || 2000)) + '" placeholder="' + html(t('placeholder', 'Describe the issue')) + '"></textarea><div data-alert></div><div class="actions"><button type="button" class="secondary" data-rerecord>' + html(t('start', 'Record again')) + '</button><button type="button" class="secondary" data-cancel>' + html(t('cancel', 'Cancel')) + '</button><button type="button" class="primary" data-submit>' + html(t('submit', 'Submit report')) + '</button></div></section>';
      app.querySelector('[data-rerecord]').addEventListener('click', function () { renderStart(); });
      app.querySelector('[data-cancel]').addEventListener('click', function () { window.close(); });
      app.querySelector('[data-submit]').addEventListener('click', submitReport);
      focusWithoutScroll(app.querySelector('[data-message]'));
    };
    const videoExtension = function () {
      const type = videoBlob && videoBlob.type ? videoBlob.type.toLowerCase() : '';
      if (type.indexOf('mp4') !== -1) return 'mp4';
      if (type.indexOf('quicktime') !== -1) return 'mov';
      return 'webm';
    };
    const submitReport = async function () {
      const message = (app.querySelector('[data-message]').value || '').trim();
      const alert = app.querySelector('[data-alert]');
      const submit = app.querySelector('[data-submit]');
      if (!message) {
        alert.innerHTML = '<div class="alert">' + html(t('emptyMessage', 'Please enter an issue description.')) + '</div>';
        return;
      }
      submit.disabled = true;
      submit.textContent = t('sending', 'Sending...');
      alert.innerHTML = '';
      try {
        const json = await mxpFeedbackReportTransport.sendReport(payload, message, coverBlob, videoBlob, 'mxp-feedback-cover.png', 'mxp-feedback.' + videoExtension());
        cleanupUrls();
        app.innerHTML = '<section class="card"><h1>' + html(t('successTitle', 'Report sent')) + '</h1><p class="success">' + html(t('success', 'Sent. Trace ID: ')) + '<code>' + html(json.trace_id || '') + '</code></p><div class="actions"><button type="button" class="primary" data-done>' + html(t('done', 'Done')) + '</button></div></section>';
        app.querySelector('[data-done]').addEventListener('click', function () { window.close(); });
        focusWithoutScroll(app.querySelector('[data-done]'));
      } catch (err) {
        alert.innerHTML = '<div class="alert">' + html(t('submitFailed', 'Submit failed. Please try again later.')) + ' ' + html(err && err.message ? err.message : '') + '</div>';
        submit.disabled = false;
        submit.textContent = t('submit', 'Submit report');
      }
    };
    renderStart();
  }

  function setButtonLoading(loading) {
    if (!state.button) return;
    state.button.disabled = loading;
    state.button.classList.toggle('is-loading', loading);
    state.button.textContent = loading ? label('processing', 'Processing...') : label('button', 'Report issue');
  }

  async function capturePage() {
    const target = document.querySelector(config.captureTarget || 'body') || document.body;
    let blob = null;
    if (canUseScreenCapture()) {
      blob = await captureScreenIfAvailable();
    }
    if (!blob || !/^image\//.test(blob.type || '')) {
      showStatus(label('capturing', 'Capturing current screen...'));
      const restore = preparePrivacyOverlays();
      await nextFrame();
      try {
        const metrics = viewportCaptureMetrics(target);
        const width = metrics.width;
        const height = metrics.height;
        const snapdom = await loadSnapdom();
        if (snapdom) {
          try {
            blob = config.captureViewportOnly ? await captureViewportWithSnapdom(snapdom, target, metrics) : await captureElementWithSnapdom(snapdom, target, metrics);
          } catch (err) {
            blob = null;
          }
        }
        if (!blob || !/^image\//.test(blob.type || '')) {
          blob = await fallbackDomCapture(target, width, height);
        }
      } finally {
        restore();
      }
    }
    if (blob.size > Number(config.maxImageBytes || 3145728)) {
      blob = await shrinkBlob(blob);
    }
    if (blob.size > Number(config.maxImageBytes || 3145728)) {
      throw new Error('Screenshot exceeds the size limit.');
    }
    return blob;
  }

  function canUseScreenCapture() {
    return !!(window.isSecureContext && navigator.mediaDevices && typeof navigator.mediaDevices.getDisplayMedia === 'function');
  }

  function canRecordScreen() {
    return config.videoEnabled !== false && Number(config.maxVideoBytes || 0) > 0 && canUseScreenCapture() && typeof window.MediaRecorder === 'function';
  }

  async function captureScreenIfAvailable() {
    if (!canUseScreenCapture()) {
      return null;
    }
    let stream = null;
    const restoreChrome = hideFeedbackChrome();
    const restorePrivacy = preparePrivacyOverlays();
    try {
      await nextFrame();
      stream = await navigator.mediaDevices.getDisplayMedia({
        video: {
          cursor: 'always',
          frameRate: { ideal: 15, max: 30 }
        },
        audio: false,
        monitorTypeSurfaces: 'include',
        preferCurrentTab: false,
        selfBrowserSurface: 'include',
        surfaceSwitching: 'include',
        systemAudio: 'exclude'
      });
      const video = document.createElement('video');
      video.muted = true;
      video.playsInline = true;
      video.srcObject = stream;
      await video.play();
      await waitForVideoFrame(video);
      await nextFrame();
      return await videoFrameToBlob(video);
    } catch (err) {
      return null;
    } finally {
      restorePrivacy();
      restoreChrome();
      if (stream) {
        stream.getTracks().forEach(function (track) { track.stop(); });
      }
    }
  }

  async function recordScreenClip() {
    if (!canRecordScreen()) {
      throw new Error(label('recordingUnsupported', 'This browser does not support screen recording.'));
    }
    const mimeType = supportedRecordingMimeType();
    if (!mimeType) {
      throw new Error(label('recordingUnsupported', 'This browser does not support screen recording.'));
    }
    let stream = null;
    let recorder = null;
    let video = null;
    let coverBlob = null;
    let stopTimer = null;
    let controller = null;
    const chunks = [];
    const restoreChrome = hideFeedbackChrome();
    const restorePrivacy = preparePrivacyOverlays();
    try {
      await nextFrame();
      stream = await navigator.mediaDevices.getDisplayMedia({
        video: {
          cursor: 'always',
          frameRate: { ideal: 15, max: 30 }
        },
        audio: false,
        monitorTypeSurfaces: 'include',
        preferCurrentTab: false,
        selfBrowserSurface: 'include',
        surfaceSwitching: 'include',
        systemAudio: 'exclude'
      });
      video = document.createElement('video');
      video.muted = true;
      video.playsInline = true;
      video.srcObject = stream;
      await video.play();
      await waitForVideoFrame(video);
      coverBlob = await videoFrameToBlob(video);
      recorder = new MediaRecorder(stream, {
        mimeType: mimeType,
        videoBitsPerSecond: Number(config.videoBitsPerSecond || 2500000)
      });
      const stopped = new Promise(function (resolve, reject) {
        recorder.ondataavailable = function (event) {
          if (event.data && event.data.size > 0) {
            chunks.push(event.data);
          }
        };
        recorder.onerror = function (event) {
          reject(event && event.error ? event.error : new Error(label('recordingFailed', 'Screen recording failed.')));
        };
        recorder.onstop = resolve;
      });
      const stopRecorder = function () {
        try {
          if (recorder && recorder.state !== 'inactive') {
            recorder.stop();
          }
        } catch (err) {}
      };
      stream.getVideoTracks().forEach(function (track) {
        track.addEventListener('ended', stopRecorder, { once: true });
      });
      const maxMilliseconds = Math.max(1000, Number(config.maxVideoSeconds || 60) * 1000);
      recorder.start(1000);
      controller = showRecordingController(maxMilliseconds / 1000, stopRecorder);
      stopTimer = window.setTimeout(stopRecorder, maxMilliseconds);
      await stopped;
      if (stopTimer) {
        window.clearTimeout(stopTimer);
      }
      const screenshotBlob = await videoFrameToBlob(video).catch(function () {
        return coverBlob;
      });
      const videoBlob = new Blob(chunks, { type: recorder.mimeType || mimeType || 'video/webm' });
      if (!videoBlob.size) {
        throw new Error(label('recordingFailed', 'Screen recording failed.'));
      }
      if (videoBlob.size > Number(config.maxVideoBytes || 52428800)) {
        throw new Error(label('videoTooLarge', 'Screen recording is too large. Please record a shorter clip.'));
      }
      if (!screenshotBlob || !screenshotBlob.size) {
        throw new Error(label('capture_failed', 'Screen capture failed.'));
      }
      return {
        screenshotBlob: screenshotBlob,
        videoBlob: videoBlob
      };
    } finally {
      if (stopTimer) {
        window.clearTimeout(stopTimer);
      }
      if (controller) {
        controller.close();
      }
      if (recorder && recorder.state !== 'inactive') {
        try {
          recorder.stop();
        } catch (err) {}
      }
      if (stream) {
        stream.getTracks().forEach(function (track) { track.stop(); });
      }
      restorePrivacy();
      restoreChrome();
      hideStatus();
    }
  }

  function showRecordingController(maxSeconds, stopRecorder) {
    const startedAt = Date.now();
    const duration = Math.max(1, Math.round(Number(maxSeconds) || 60));
    const control = document.createElement('div');
    control.className = 'mxp-feedback-recording-control';
    control.setAttribute('role', 'status');
    control.setAttribute('aria-live', 'polite');
    control.innerHTML = '' +
      '<span class="mxp-feedback-recording-dot" aria-hidden="true"></span>' +
      '<span class="mxp-feedback-recording-text">' + escapeHtml(label('recordingActive', 'Recording')) + '</span>' +
      '<strong class="mxp-feedback-recording-time"></strong>' +
      '<button type="button">' + escapeHtml(label('stopRecording', 'Stop recording')) + '</button>';
    document.body.appendChild(control);
    const time = control.querySelector('.mxp-feedback-recording-time');
    const button = control.querySelector('button');
    const update = function () {
      const elapsed = Math.max(0, Math.floor((Date.now() - startedAt) / 1000));
      const remaining = Math.max(0, duration - elapsed);
      time.textContent = formatRecordingTime(remaining);
      control.setAttribute('aria-label', label('recordingRemaining', 'Recording. Time remaining:') + ' ' + formatRecordingTime(remaining));
    };
    const timer = window.setInterval(update, 250);
    update();
    button.addEventListener('click', function () {
      button.disabled = true;
      button.textContent = label('stoppingRecording', 'Stopping...');
      stopRecorder();
    });
    return {
      close: function () {
        window.clearInterval(timer);
        if (control.parentNode) {
          control.parentNode.removeChild(control);
        }
      }
    };
  }

  function formatRecordingTime(seconds) {
    seconds = Math.max(0, Math.floor(Number(seconds) || 0));
    const minutes = Math.floor(seconds / 60);
    const remainder = seconds % 60;
    return String(minutes) + ':' + (remainder < 10 ? '0' : '') + String(remainder);
  }

  function supportedRecordingMimeType() {
    const candidates = ['video/webm;codecs=vp9', 'video/webm;codecs=vp8', 'video/webm', 'video/mp4'];
    if (!window.MediaRecorder || typeof window.MediaRecorder.isTypeSupported !== 'function') {
      return 'video/webm';
    }
    for (let i = 0; i < candidates.length; i++) {
      if (window.MediaRecorder.isTypeSupported(candidates[i])) {
        return candidates[i];
      }
    }
    return '';
  }

  function videoFileExtension(blob) {
    const type = blob && blob.type ? blob.type.toLowerCase() : '';
    if (type.indexOf('mp4') !== -1) {
      return 'mp4';
    }
    if (type.indexOf('quicktime') !== -1) {
      return 'mov';
    }
    return 'webm';
  }

  function waitForVideoFrame(video) {
    return new Promise(function (resolve, reject) {
      const finish = function () {
        if (video.videoWidth > 0 && video.videoHeight > 0) {
          resolve();
        } else {
          reject(new Error('Screen capture did not provide a video frame.'));
        }
      };
      const timer = window.setTimeout(finish, 1200);
      if (typeof video.requestVideoFrameCallback === 'function') {
        video.requestVideoFrameCallback(function () {
          window.clearTimeout(timer);
          finish();
        });
        return;
      }
      video.addEventListener('loadeddata', function () {
        window.clearTimeout(timer);
        finish();
      }, { once: true });
    });
  }

  async function videoFrameToBlob(video) {
    const sourceWidth = Math.max(1, video.videoWidth || window.innerWidth || 1);
    const sourceHeight = Math.max(1, video.videoHeight || window.innerHeight || 1);
    const ratio = Math.min(1, Number(config.maxCanvasWidth || 3840) / sourceWidth, Number(config.maxCanvasHeight || 8192) / sourceHeight);
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(sourceWidth * ratio));
    canvas.height = Math.max(1, Math.round(sourceHeight * ratio));
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
    return canvasToBlob(canvas, 'image/png');
  }

  function hideFeedbackChrome() {
    const changed = [];
    ['.mxp-feedback-button', '.mxp-feedback-status', '.mxp-feedback-modal'].forEach(function (selector) {
      safeQueryAll(selector).forEach(function (el) {
        changed.push([el, el.style.visibility]);
        el.style.visibility = 'hidden';
      });
    });
    return function restore() {
      changed.forEach(function (item) {
        item[0].style.visibility = item[1];
      });
    };
  }

  function viewportCaptureMetrics(target) {
    const viewport = window.visualViewport || null;
    const width = Math.max(1, Math.min(Math.round(viewport && viewport.width ? viewport.width : (window.innerWidth || target.clientWidth || 1)), Number(config.maxCanvasWidth || 1920)));
    const height = Math.max(1, Math.min(Math.round(viewport && viewport.height ? viewport.height : (window.innerHeight || target.clientHeight || 1)), Number(config.maxCanvasHeight || 3000)));
    const layoutScrollX = window.scrollX || window.pageXOffset || 0;
    const layoutScrollY = window.scrollY || window.pageYOffset || 0;
    const visualOffsetX = viewport && typeof viewport.offsetLeft === 'number' ? viewport.offsetLeft : 0;
    const visualOffsetY = viewport && typeof viewport.offsetTop === 'number' ? viewport.offsetTop : 0;
    const pageX = viewport && typeof viewport.pageLeft === 'number' ? viewport.pageLeft : layoutScrollX + visualOffsetX;
    const pageY = viewport && typeof viewport.pageTop === 'number' ? viewport.pageTop : layoutScrollY + visualOffsetY;
    const doc = document.documentElement || document.body;
    const targetRect = target.getBoundingClientRect ? target.getBoundingClientRect() : { left: 0, top: 0 };
    const wholePageTarget = target === document.body || target === document.documentElement;
    const targetDocumentX = wholePageTarget ? 0 : targetRect.left + layoutScrollX;
    const targetDocumentY = wholePageTarget ? 0 : targetRect.top + layoutScrollY;
    const targetScrollWidth = Math.max(target.scrollWidth || 0, target.offsetWidth || 0, Math.ceil(targetRect.width || 0), width);
    const targetScrollHeight = Math.max(target.scrollHeight || 0, target.offsetHeight || 0, Math.ceil(targetRect.height || 0), height);
    const scrollX = Math.max(0, Math.min(Math.round(pageX - targetDocumentX), Math.max(0, targetScrollWidth - width)));
    const scrollY = Math.max(0, Math.min(Math.round(pageY - targetDocumentY), Math.max(0, targetScrollHeight - height)));
    return {
      width: width,
      height: height,
      scrollX: scrollX,
      scrollY: scrollY,
      visualOffsetX: visualOffsetX,
      visualOffsetY: visualOffsetY,
      scrollWidth: wholePageTarget ? Math.max(width + scrollX, targetScrollWidth, doc.scrollWidth || 0, document.body ? document.body.scrollWidth || 0 : 0) : Math.max(width + scrollX, targetScrollWidth),
      scrollHeight: wholePageTarget ? Math.max(height + scrollY, targetScrollHeight, doc.scrollHeight || 0, document.body ? document.body.scrollHeight || 0 : 0) : Math.max(height + scrollY, targetScrollHeight)
    };
  }

  function snapdomOptions() {
    return {
      backgroundColor: '#ffffff',
      dpr: Math.min(window.devicePixelRatio || 1, 2),
      exclude: '.mxp-feedback-ignore,[data-mxp-feedback-ignore]',
      excludeMode: 'hide'
    };
  }

  async function captureElementWithSnapdom(snapdom, target, metrics) {
    const options = snapdomOptions();
    if (config.captureViewportOnly) {
      options.clip = {
        x: metrics.scrollX,
        y: metrics.scrollY,
        width: metrics.width,
        height: metrics.height
      };
    }
    const result = await withTimeout(snapdom(target, options), 4000, 'SnapDOM capture timed out.');
    return snapdomResultToBlob(result);
  }

  async function captureViewportWithSnapdom(snapdom, target, metrics) {
    const stage = createViewportCaptureStage(target, metrics);
    try {
      await nextFrame();
      const result = await withTimeout(snapdom(stage.element, snapdomOptions()), 5500, 'SnapDOM viewport capture timed out.');
      return snapdomResultToBlob(result);
    } finally {
      stage.cleanup();
    }
  }

  async function snapdomResultToBlob(result) {
    let blob = null;
    if (result && typeof result.toBlob === 'function') {
      blob = await withTimeout(result.toBlob({ format: 'png' }), 4000, 'SnapDOM blob export timed out.');
    }
    if (!blob && result && typeof result.toCanvas === 'function') {
      const canvas = await withTimeout(result.toCanvas(), 4000, 'SnapDOM canvas export timed out.');
      blob = await canvasToBlob(canvas, 'image/png');
    }
    return blob;
  }

  function createViewportCaptureStage(target, metrics) {
    const outer = document.createElement('div');
    const viewport = document.createElement('div');
    const content = document.createElement('div');
    const clone = target.cloneNode(true);
    const originalNodes = [target].concat(Array.prototype.slice.call(target.querySelectorAll('*')));
    const cloneNodes = [clone].concat(Array.prototype.slice.call(clone.querySelectorAll('*')));
    outer.className = 'mxp-feedback-capture-stage mxp-feedback-ignore';
    outer.setAttribute('data-mxp-feedback-ignore', '1');
    outer.style.cssText = 'position:absolute;left:-100000px;top:0;width:' + metrics.width + 'px;height:' + metrics.height + 'px;overflow:hidden;pointer-events:none;z-index:-2147483647;';
    viewport.setAttribute('xmlns', 'http://www.w3.org/1999/xhtml');
    viewport.style.cssText = 'position:relative;width:' + metrics.width + 'px;height:' + metrics.height + 'px;overflow:hidden;background:#fff;';
    content.style.cssText = 'position:absolute;left:' + (-metrics.scrollX) + 'px;top:' + (-metrics.scrollY) + 'px;width:' + metrics.scrollWidth + 'px;min-height:' + metrics.scrollHeight + 'px;background:#fff;';
    clone.style.width = metrics.scrollWidth + 'px';
    clone.style.minHeight = metrics.scrollHeight + 'px';
    clone.style.backgroundColor = clone.style.backgroundColor || '#fff';
    normalizeCaptureAssetUrls(clone, target);
    content.appendChild(clone);
    viewport.appendChild(content);
    originalNodes.forEach(function (original, index) {
      if (!original || original.nodeType !== 1 || captureElementIgnored(original)) {
        return;
      }
      let computed = null;
      try {
        computed = window.getComputedStyle(original);
      } catch (err) {
        return;
      }
      if (!computed || (computed.position !== 'fixed' && computed.position !== 'sticky')) {
        return;
      }
      const rect = original.getBoundingClientRect();
      const viewportLeft = rect.left - (metrics.visualOffsetX || 0);
      const viewportTop = rect.top - (metrics.visualOffsetY || 0);
      const viewportRight = viewportLeft + rect.width;
      const viewportBottom = viewportTop + rect.height;
      if (rect.width < 1 || rect.height < 1 || viewportRight <= 0 || viewportBottom <= 0 || viewportLeft >= metrics.width || viewportTop >= metrics.height) {
        return;
      }
      const matchedClone = cloneNodes[index];
      if (matchedClone && matchedClone.style) {
        matchedClone.style.setProperty('visibility', 'hidden', 'important');
      }
      const visibleLeft = Math.max(0, viewportLeft);
      const visibleTop = Math.max(0, viewportTop);
      const visibleRight = Math.min(metrics.width, viewportRight);
      const visibleBottom = Math.min(metrics.height, viewportBottom);
      const overlayClip = document.createElement('div');
      const overlay = original.cloneNode(true);
      removeCaptureIgnoredDescendants(overlay);
      normalizeCaptureAssetUrls(overlay, original);
      redactMaskedDescendants(overlay);
      overlayClip.style.setProperty('position', 'absolute', 'important');
      overlayClip.style.setProperty('left', Math.round(visibleLeft) + 'px', 'important');
      overlayClip.style.setProperty('top', Math.round(visibleTop) + 'px', 'important');
      overlayClip.style.setProperty('width', Math.ceil(visibleRight - visibleLeft) + 'px', 'important');
      overlayClip.style.setProperty('height', Math.ceil(visibleBottom - visibleTop) + 'px', 'important');
      overlayClip.style.setProperty('overflow', 'hidden', 'important');
      overlayClip.style.setProperty('z-index', computed.zIndex === 'auto' ? '1' : computed.zIndex, 'important');
      overlay.style.setProperty('position', 'absolute', 'important');
      overlay.style.setProperty('left', Math.round(viewportLeft - visibleLeft) + 'px', 'important');
      overlay.style.setProperty('top', Math.round(viewportTop - visibleTop) + 'px', 'important');
      overlay.style.setProperty('width', Math.ceil(rect.width) + 'px', 'important');
      overlay.style.setProperty('height', Math.ceil(rect.height) + 'px', 'important');
      overlay.style.setProperty('margin', '0', 'important');
      overlay.style.setProperty('transform', 'none', 'important');
      overlay.style.setProperty('box-sizing', computed.boxSizing || 'border-box', 'important');
      overlay.style.setProperty('z-index', 'auto', 'important');
      overlayClip.appendChild(overlay);
      viewport.appendChild(overlayClip);
    });
    redactMaskedDescendants(clone);
    removeCaptureIgnoredDescendants(clone);
    outer.appendChild(viewport);
    document.body.appendChild(outer);
    return {
      element: viewport,
      cleanup: function () {
        if (outer.parentNode) {
          outer.parentNode.removeChild(outer);
        }
      }
    };
  }

  function captureElementIgnored(el) {
    const selectors = captureIgnoreSelectors();
    for (let i = 0; i < selectors.length; i++) {
      try {
        if ((el.matches && el.matches(selectors[i])) || (el.closest && el.closest(selectors[i]))) {
          return true;
        }
      } catch (err) {}
    }
    return false;
  }

  function captureIgnoreSelectors() {
    const configured = Array.isArray(config.ignoreSelectors) ? config.ignoreSelectors : [];
    return configured.concat(['.mxp-feedback-ignore', '[data-mxp-feedback-ignore]', 'script', 'style']);
  }

  function removeCaptureIgnoredDescendants(root) {
    captureIgnoreSelectors().forEach(function (selector) {
      safeQueryAllIn(root, selector).forEach(function (el) {
        el.parentNode && el.parentNode.removeChild(el);
      });
    });
  }

  function redactMaskedDescendants(root) {
    const maskSelectors = Array.isArray(config.maskSelectors) ? config.maskSelectors : [];
    maskSelectors.forEach(function (selector) {
      try {
        if (root.matches && root.matches(selector)) {
          redactMaskedElement(root);
        }
      } catch (err) {}
      safeQueryAllIn(root, selector).forEach(redactMaskedElement);
    });
  }

  function normalizeCaptureAssetUrls(cloneRoot, sourceRoot) {
    if (!cloneRoot || cloneRoot.nodeType !== 1) {
      return;
    }
    const cloneNodes = [cloneRoot].concat(Array.prototype.slice.call(cloneRoot.querySelectorAll('*')));
    const sourceNodes = sourceRoot && sourceRoot.nodeType === 1 ? [sourceRoot].concat(Array.prototype.slice.call(sourceRoot.querySelectorAll('*'))) : [];
    cloneNodes.forEach(function (el, index) {
      normalizeUrlAttribute(el, 'src');
      normalizeUrlAttribute(el, 'poster');
      normalizeUrlAttribute(el, 'href');
      normalizeUrlAttribute(el, 'xlink:href');
      normalizeSrcsetAttribute(el, 'srcset');
      normalizeStyleUrls(el);
      const source = sourceNodes[index];
      if (source && source.nodeType === 1) {
        normalizeComputedImageUrls(el, source);
      }
    });
  }

  function normalizeComputedImageUrls(cloneEl, sourceEl) {
    let computed = null;
    try {
      computed = window.getComputedStyle(sourceEl);
    } catch (err) {
      return;
    }
    ['backgroundImage', 'maskImage', 'webkitMaskImage'].forEach(function (property) {
      const value = computed && computed[property] ? computed[property] : '';
      const normalized = normalizeCssUrlValue(value);
      if (normalized !== value) {
        cloneEl.style[property] = normalized;
      }
    });
  }

  function normalizeUrlAttribute(el, attr) {
    if (!el || !el.hasAttribute || !el.hasAttribute(attr)) {
      return;
    }
    const value = el.getAttribute(attr);
    const normalized = normalizeCaptureUrl(value);
    if (normalized && normalized !== value) {
      el.setAttribute(attr, normalized);
    }
  }

  function normalizeSrcsetAttribute(el, attr) {
    if (!el || !el.hasAttribute || !el.hasAttribute(attr)) {
      return;
    }
    const value = el.getAttribute(attr) || '';
    const normalized = value.split(',').map(function (part) {
      const trimmed = part.trim();
      if (!trimmed) return '';
      const pieces = trimmed.split(/\s+/);
      const url = normalizeCaptureUrl(pieces[0]);
      if (url) {
        pieces[0] = url;
      }
      return pieces.join(' ');
    }).filter(Boolean).join(', ');
    if (normalized && normalized !== value) {
      el.setAttribute(attr, normalized);
    }
  }

  function normalizeStyleUrls(el) {
    if (!el || !el.getAttribute || !el.setAttribute) {
      return;
    }
    const style = el.getAttribute('style') || '';
    const normalized = normalizeCssUrlValue(style);
    if (normalized !== style) {
      el.setAttribute('style', normalized);
    }
  }

  function normalizeCssUrlValue(value) {
    if (!value || value.indexOf('url(') === -1) {
      return value;
    }
    return value.replace(/url\((['"]?)([^"')]+)\1\)/g, function (match, quote, rawUrl) {
      const normalized = normalizeCaptureUrl(rawUrl);
      return normalized ? 'url(' + (quote || '"') + normalized + (quote || '"') + ')' : match;
    });
  }

  function normalizeCaptureUrl(value) {
    if (!value || /^(data:|blob:|#)/i.test(value)) {
      return '';
    }
    try {
      const current = new URL(window.location.href);
      const url = new URL(value, current.href);
      if (!/^https?:$/i.test(url.protocol) || !/^https?:$/i.test(current.protocol)) {
        return '';
      }
      if (url.origin === current.origin) {
        return url.href;
      }
      if (stripWww(url.hostname) !== stripWww(current.hostname)) {
        return '';
      }
      url.protocol = current.protocol;
      url.hostname = current.hostname;
      url.port = current.port;
      return url.href;
    } catch (err) {
      return '';
    }
  }

  function stripWww(hostname) {
    return String(hostname || '').toLowerCase().replace(/^www\./, '');
  }

  function redactMaskedElement(el) {
    if (!el || !el.style) {
      return;
    }
    if ('value' in el) {
      el.value = '[masked]';
      el.setAttribute('value', '[masked]');
    }
    if (/^(input|textarea|select)$/i.test(el.tagName || '')) {
      el.setAttribute('placeholder', '[masked]');
    } else {
      el.textContent = '[masked]';
    }
    el.style.setProperty('background', 'repeating-linear-gradient(45deg,#111827 0,#111827 8px,#374151 8px,#374151 16px)', 'important');
    el.style.setProperty('color', 'transparent', 'important');
    el.style.setProperty('text-shadow', 'none', 'important');
    el.style.setProperty('border-color', '#111827', 'important');
  }

  async function loadSnapdom() {
    if (typeof runtime.snapdom === 'function') {
      return runtime.snapdom;
    }
    if (!config.snapdomModuleUrl) {
      return null;
    }
    if (!state.snapdomPromise) {
      state.snapdomPromise = import(config.snapdomModuleUrl).then(function (module) {
        const snapdom = module && (module.snapdom || module.default);
        if (typeof snapdom === 'function') {
          runtime.snapdom = snapdom;
          return snapdom;
        }
        return null;
      }).catch(function () {
        return null;
      });
    }
    return state.snapdomPromise;
  }

  async function fallbackDomCapture(target, width, height) {
    if (!config.enableSvgFallback) {
      return textSnapshotCapture(width, height);
    }
    const metrics = viewportCaptureMetrics(target);
    const stage = createViewportCaptureStage(target, metrics);
    let html = '';
    try {
      stage.element.setAttribute('xmlns', 'http://www.w3.org/1999/xhtml');
      html = new XMLSerializer().serializeToString(stage.element);
    } finally {
      stage.cleanup();
    }
    const svg = '<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"' + width + '\" height=\"' + height + '\"><foreignObject width=\"' + width + '\" height=\"' + height + '\">' + html + '</foreignObject></svg>';
    const url = URL.createObjectURL(new Blob([svg], { type: 'image/svg+xml;charset=utf-8' }));
    try {
      const img = await imageFromUrl(url);
      const canvas = document.createElement('canvas');
      canvas.width = width;
      canvas.height = height;
      const ctx = canvas.getContext('2d');
      ctx.fillStyle = '#fff';
      ctx.fillRect(0, 0, width, height);
      ctx.drawImage(img, 0, 0, width, height);
      return await canvasToBlob(canvas, 'image/png');
    } catch (err) {
      return textSnapshotCapture(width, height);
    } finally {
      URL.revokeObjectURL(url);
    }
  }

  function textSnapshotCapture(width, height) {
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, width, height);
    ctx.fillStyle = '#111827';
    ctx.font = 'bold 24px sans-serif';
    ctx.fillText(document.title || 'Website feedback snapshot', 24, 42);
    ctx.font = '14px sans-serif';
    ctx.fillStyle = '#374151';
    wrapCanvasText(ctx, window.location.href, 24, 72, width - 48, 20);
    ctx.fillStyle = '#111827';
    wrapCanvasText(ctx, safeSnapshotText().replace(/\s+/g, ' ').slice(0, 1200), 24, 116, width - 48, 22);
    return canvasToBlob(canvas, 'image/png');
  }

  function safeSnapshotText() {
    if (!document.body) {
      return '';
    }
    const clone = document.body.cloneNode(true);
    const ignoreSelectors = Array.isArray(config.ignoreSelectors) ? config.ignoreSelectors : [];
    ignoreSelectors.concat(['.mxp-feedback-ignore', '[data-mxp-feedback-ignore]', 'script', 'style']).forEach(function (selector) {
      safeQueryAllIn(clone, selector).forEach(function (el) {
        el.parentNode && el.parentNode.removeChild(el);
      });
    });
    const maskSelectors = Array.isArray(config.maskSelectors) ? config.maskSelectors : [];
    maskSelectors.forEach(function (selector) {
      safeQueryAllIn(clone, selector).forEach(function (el) {
        el.textContent = '[masked]';
        if ('value' in el) {
          el.setAttribute('value', '[masked]');
        }
      });
    });
    return clone.innerText || clone.textContent || '';
  }

  function wrapCanvasText(ctx, text, x, y, maxWidth, lineHeight) {
    const words = String(text).split(' ');
    let line = '';
    for (let i = 0; i < words.length; i++) {
      const test = line ? line + ' ' + words[i] : words[i];
      if (ctx.measureText(test).width > maxWidth && line) {
        ctx.fillText(line, x, y);
        line = words[i];
        y += lineHeight;
      } else {
        line = test;
      }
      if (y > (ctx.canvas.height - lineHeight)) break;
    }
    if (line && y <= (ctx.canvas.height - lineHeight)) {
      ctx.fillText(line, x, y);
    }
  }

  function imageFromUrl(url) {
    return new Promise(function (resolve, reject) {
      const img = new Image();
      const timer = window.setTimeout(function () {
        reject(new Error('DOM fallback capture timed out.'));
      }, 1500);
      img.onload = function () { window.clearTimeout(timer); resolve(img); };
      img.onerror = function () { window.clearTimeout(timer); reject(new Error('DOM fallback capture failed.')); };
      img.src = url;
    });
  }

  function preparePrivacyOverlays() {
    const changed = [];
    const overlays = [];
    const ignoreSelectors = Array.isArray(config.ignoreSelectors) ? config.ignoreSelectors : [];
    ignoreSelectors.forEach(function (selector) {
      safeQueryAll(selector).forEach(function (el) {
        changed.push([el, el.style.visibility]);
        el.style.visibility = 'hidden';
      });
    });

    const maskSelectors = Array.isArray(config.maskSelectors) ? config.maskSelectors : [];
    maskSelectors.forEach(function (selector) {
      safeQueryAll(selector).forEach(function (el) {
        const rect = el.getBoundingClientRect();
        if (rect.width < 1 || rect.height < 1) return;
        const overlay = document.createElement('div');
        overlay.className = 'mxp-feedback-mask-overlay';
        overlay.style.left = Math.round(rect.left + window.scrollX) + 'px';
        overlay.style.top = Math.round(rect.top + window.scrollY) + 'px';
        overlay.style.width = Math.ceil(rect.width) + 'px';
        overlay.style.height = Math.ceil(rect.height) + 'px';
        document.body.appendChild(overlay);
        overlays.push(overlay);
      });
    });

    return function restore() {
      overlays.forEach(function (el) { if (el.parentNode) el.parentNode.removeChild(el); });
      changed.forEach(function (item) { item[0].style.visibility = item[1]; });
    };
  }

  function safeQueryAll(selector) {
    try {
      return Array.prototype.slice.call(document.querySelectorAll(selector));
    } catch (err) {
      return [];
    }
  }

  function safeQueryAllIn(root, selector) {
    try {
      return Array.prototype.slice.call(root.querySelectorAll(selector));
    } catch (err) {
      return [];
    }
  }

  function nextFrame() {
    return new Promise(function (resolve) {
      let done = false;
      const finish = function () {
        if (done) return;
        done = true;
        resolve();
      };
      window.setTimeout(finish, 100);
      requestAnimationFrame(function () { requestAnimationFrame(finish); });
    });
  }


  function withTimeout(promise, milliseconds, message) {
    return new Promise(function (resolve, reject) {
      let settled = false;
      const timer = window.setTimeout(function () {
        if (settled) return;
        settled = true;
        reject(new Error(message || 'Operation timed out.'));
      }, milliseconds);
      Promise.resolve(promise).then(function (value) {
        if (settled) return;
        settled = true;
        window.clearTimeout(timer);
        resolve(value);
      }, function (error) {
        if (settled) return;
        settled = true;
        window.clearTimeout(timer);
        reject(error);
      });
    });
  }
  function canvasToBlob(canvas, type, quality) {
    return new Promise(function (resolve, reject) {
      let settled = false;
      const done = function (blob) {
        if (settled) return;
        settled = true;
        blob ? resolve(blob) : reject(new Error('Cannot export canvas.'));
      };
      const timer = window.setTimeout(function () {
        if (settled) return;
        try {
          done(dataUrlToBlob(canvas.toDataURL(type || 'image/png', quality || 0.88)));
        } catch (err) {
          settled = true;
          reject(err);
        }
      }, 1500);
      canvas.toBlob(function (blob) {
        window.clearTimeout(timer);
        done(blob);
      }, type || 'image/png', quality || 0.88);
    });
  }

  function dataUrlToBlob(dataUrl) {
    const parts = dataUrl.split(',');
    const mime = (parts[0].match(/data:([^;]+)/) || [])[1] || 'image/png';
    const binary = atob(parts[1] || '');
    const bytes = new Uint8Array(binary.length);
    for (let i = 0; i < binary.length; i++) {
      bytes[i] = binary.charCodeAt(i);
    }
    return new Blob([bytes], { type: mime });
  }

  async function shrinkBlob(blob, width, height) {
    const img = await blobToImage(blob);
    const canvas = document.createElement('canvas');
    const ratio = Math.min(1, Number(config.maxCanvasWidth || 1920) / img.width, Number(config.maxCanvasHeight || 3000) / img.height);
    canvas.width = Math.max(1, Math.round(img.width * ratio));
    canvas.height = Math.max(1, Math.round(img.height * ratio));
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
    let output = await canvasToBlob(canvas, 'image/jpeg', 0.82);
    if (output.size <= Number(config.maxImageBytes || 3145728)) {
      return output;
    }
    return canvasToBlob(canvas, 'image/jpeg', 0.65);
  }

  function blobToImage(blob) {
    return new Promise(function (resolve, reject) {
      const url = URL.createObjectURL(blob);
      const img = new Image();
      img.onload = function () { URL.revokeObjectURL(url); resolve(img); };
      img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('Cannot read captured image.')); };
      img.src = url;
    });
  }

  function blobToDataUrl(blob) {
    return new Promise(function (resolve, reject) {
      const reader = new FileReader();
      reader.onload = function () { resolve(reader.result); };
      reader.onerror = function () { reject(new Error('Cannot read image.')); };
      reader.readAsDataURL(blob);
    });
  }

  async function normalizeReplacementImage(input) {
    const blob = input instanceof Blob ? input : null;
    if (!blob || !/^image\/(png|jpeg|webp)$/i.test(blob.type || '')) {
      throw new Error(label('unsupportedImage', 'Only PNG, JPEG, or WebP images are supported.'));
    }
    const img = await blobToImage(blob);
    const canvas = document.createElement('canvas');
    const ratio = Math.min(1, Number(config.maxCanvasWidth || 1920) / img.width, Number(config.maxCanvasHeight || 3000) / img.height);
    canvas.width = Math.max(1, Math.round(img.width * ratio));
    canvas.height = Math.max(1, Math.round(img.height * ratio));
    const ctx = canvas.getContext('2d');
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
    let output = await canvasToBlob(canvas, 'image/png');
    if (output.size > Number(config.maxImageBytes || 3145728)) {
      output = await canvasToBlob(canvas, 'image/jpeg', 0.82);
    }
    if (output.size > Number(config.maxImageBytes || 3145728)) {
      output = await shrinkBlob(output);
    }
    if (output.size > Number(config.maxImageBytes || 3145728)) {
      throw new Error('Screenshot exceeds the size limit.');
    }
    return output;
  }

  function imageFromPasteEvent(event) {
    const items = event && event.clipboardData && event.clipboardData.items ? event.clipboardData.items : [];
    for (let i = 0; i < items.length; i++) {
      const item = items[i];
      if (item && item.kind === 'file' && /^image\//i.test(item.type || '')) {
        return item.getAsFile();
      }
    }
    return null;
  }


  async function openPainter(blob) {
    if (config.responsiveEditor !== false) {
      return openCanvasEditor(blob);
    }
    const Painter = runtime.painterro;
    if (!Painter) {
      return openCanvasEditor(blob);
    }
    try {
      const dataUrl = await blobToDataUrl(blob);
      let saved = false;
      const editor = Painter({
        defaultTool: 'rect',
        hiddenTools: ['open', 'resize', 'rotate', 'bucket', 'ellipse', 'redo'],
        saveHandler: function (image, done) {
          try {
            state.annotatedBlob = image.asBlob('image/png');
            saved = true;
            done(true);
            openSubmitForm(state.annotatedBlob);
          } catch (err) {
            done(false);
            showFormError('editor_save_failed', 'Could not export annotated image.');
          }
        },
        onClose: function () {
          if (!saved) {
            state.videoBlob = null;
            unlockFeedbackUi();
            restoreFocus();
          }
        }
      });
      editor.show(dataUrl, blob.type || 'image/png');
      enforcePainterroTopLayer();
    } catch (err) {
      openCanvasEditor(blob);
    }
  }

  async function openCanvasEditor(blob) {
    await blobToDataUrl(blob);
    let img = await blobToImage(blob);
    const modal = document.createElement('div');
    modal.className = 'mxp-feedback-modal mxp-feedback-ignore mxp-feedback-editor-modal';
    modal.setAttribute('role', 'dialog');
    modal.setAttribute('aria-modal', 'true');
    modal.innerHTML = '' +
      '<div class=\"mxp-feedback-dialog mxp-feedback-editor-dialog\">' +
      '<h2>' + escapeHtml(label('editorTitle', 'Annotate screenshot')) + '</h2>' +
      '<p class=\"mxp-feedback-help\">' + escapeHtml(label('editorHelp', 'Select a tool, then drag on the screenshot. Text annotations can be dragged after creation.')) + '</p>' +
      '<div class=\"mxp-feedback-replace\" data-replace-zone tabindex=\"0\">' +
      '<strong>' + escapeHtml(label('replaceScreenshot', 'Replace screenshot')) + '</strong>' +
      '<span>' + escapeHtml(label('pasteHint', 'Paste an image here, or choose an image file.')) + '</span>' +
      '<input type=\"file\" accept=\"image/png,image/jpeg,image/webp,image/*\" data-action=\"replace-input\" hidden>' +
      '<button type=\"button\" class=\"mxp-feedback-secondary\" data-action=\"replace-file\">' + escapeHtml(label('uploadScreenshot', 'Upload screenshot')) + '</button>' +
      '<em data-replace-status></em>' +
      '</div>' +
      '<div class=\"mxp-feedback-toolbar\" role=\"toolbar\" aria-label=\"' + escapeHtml(label('editorTitle', 'Annotation tools')) + '\">' +
      '<button type=\"button\" data-tool=\"rect\" class=\"is-active\">' + escapeHtml(label('rect', 'Box')) + '</button>' +
      '<button type=\"button\" data-tool=\"arrow\">' + escapeHtml(label('arrow', 'Arrow')) + '</button>' +
      '<button type=\"button\" data-tool=\"brush\">' + escapeHtml(label('brush', 'Brush')) + '</button>' +
      '<button type=\"button\" data-tool=\"text\">' + escapeHtml(label('text', 'Text')) + '</button>' +
      '<button type=\"button\" data-tool=\"pixelate\">' + escapeHtml(label('pixelate', 'Mask')) + '</button>' +
      '<label class=\"mxp-feedback-style-control\">' + escapeHtml(label('styleColor', 'Color')) + '<input type=\"color\" data-style=\"color\" value=\"#dc2626\"></label>' +
      '<label class=\"mxp-feedback-style-control\">' + escapeHtml(label('styleSize', 'Size')) + '<select data-style=\"size\"><option value=\"small\">' + escapeHtml(label('sizeSmall', 'Small')) + '</option><option value=\"medium\" selected>' + escapeHtml(label('sizeMedium', 'Medium')) + '</option><option value=\"large\">' + escapeHtml(label('sizeLarge', 'Large')) + '</option></select></label>' +
      '<button type=\"button\" data-action=\"undo\">' + escapeHtml(label('undo', 'Undo')) + '</button>' +
      '<button type=\"button\" data-action=\"reset\">' + escapeHtml(label('reset', 'Reset')) + '</button>' +
      '</div>' +
      '<div class=\"mxp-feedback-canvas-wrap\"><canvas class=\"mxp-feedback-canvas\" aria-label=\"' + escapeHtml(label('editorTitle', 'Screenshot annotation canvas')) + '\"></canvas></div>' +
      '<div class=\"mxp-feedback-actions\"><button type=\"button\" class=\"mxp-feedback-secondary\" data-action=\"cancel\">' + escapeHtml(label('cancel', 'Cancel')) + '</button><button type=\"button\" class=\"mxp-feedback-primary\" data-action=\"save\">' + escapeHtml(label('next', 'Next')) + '</button></div>' +
      '</div>';
    document.body.appendChild(modal);
    const canvas = modal.querySelector('canvas');
    const ctx = canvas.getContext('2d');
    const configureCanvasForImage = function () {
      const viewportWidth = window.visualViewport && window.visualViewport.width ? window.visualViewport.width : window.innerWidth;
      const viewportHeight = window.visualViewport && window.visualViewport.height ? window.visualViewport.height : window.innerHeight;
      const maxWidth = Math.max(280, Math.min(viewportWidth - 48, img.width));
      const maxHeight = Math.max(180, Math.min(viewportHeight - 320, img.height));
      const scale = Math.min(1, maxWidth / img.width, maxHeight / img.height);
      const displayWidth = Math.max(1, Math.round(img.width * scale));
      const displayHeight = Math.max(1, Math.round(img.height * scale));
      canvas.width = Math.max(1, img.width);
      canvas.height = Math.max(1, img.height);
      canvas.style.width = displayWidth + 'px';
      canvas.style.height = displayHeight + 'px';
    };
    const operations = [];
    const history = [];
    let selectedTextIndex = -1;
    let tool = 'rect';
    let drawing = false;
    let draggingText = false;
    let dragOffset = { x: 0, y: 0 };
    const style = { color: '#dc2626', size: 'medium' };
    let activeOperation = null;
    const undoButton = modal.querySelector('[data-action=\"undo\"]');
    const colorInput = modal.querySelector('[data-style=\"color\"]');
    const sizeInput = modal.querySelector('[data-style=\"size\"]');
    const resetButton = modal.querySelector('[data-action=\"reset\"]');
    const cloneOperations = function () {
      return JSON.parse(JSON.stringify(operations));
    };
    const restoreOperations = function (snapshot) {
      operations.length = 0;
      snapshot.forEach(function (operation) {
        operations.push(operation);
      });
    };
    const updateHistoryButtons = function () {
      undoButton.disabled = history.length === 0;
      resetButton.disabled = operations.length === 0;
    };
    const pushHistory = function () {
      history.push(cloneOperations());
      if (history.length > 50) {
        history.shift();
      }
      updateHistoryButtons();
    };
    const currentOperationStyle = function () {
      const metrics = styleMetrics(style.size);
      return {
        color: style.color,
        lineWidth: metrics.lineWidth,
        fontSize: metrics.fontSize,
        font: 'bold ' + metrics.fontSize + 'px sans-serif'
      };
    };
    const sizeNameFromOperation = function (operation) {
      const fontSize = operation.fontSize || 22;
      if (fontSize <= 18) return 'small';
      if (fontSize >= 28) return 'large';
      return 'medium';
    };
    const syncStyleInputsFromOperation = function (operation) {
      if (!operation) return;
      style.color = operation.color || style.color;
      style.size = sizeNameFromOperation(operation);
      colorInput.value = style.color;
      sizeInput.value = style.size;
    };
    const applyStyleToSelectedText = function () {
      if (selectedTextIndex < 0 || !operations[selectedTextIndex] || operations[selectedTextIndex].type !== 'text') {
        return;
      }
      const next = currentOperationStyle();
      const operation = operations[selectedTextIndex];
      if (operation.color === next.color && operation.fontSize === next.fontSize) {
        return;
      }
      pushHistory();
      operation.color = next.color;
      operation.fontSize = next.fontSize;
      operation.font = next.font;
      updateHistoryButtons();
      render();
    };
    const render = function (preview) {
      ctx.clearRect(0, 0, canvas.width, canvas.height);
      ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
      operations.forEach(function (operation, index) {
        drawOperation(ctx, operation);
        if (operation.type === 'text' && index === selectedTextIndex) {
          drawTextSelection(ctx, operation);
        }
      });
      if (preview) {
        drawOperation(ctx, preview);
      }
    };
    configureCanvasForImage();
    render();
    updateHistoryButtons();
    modal.querySelectorAll('[data-tool]').forEach(function (button) {
      button.addEventListener('click', function () {
        tool = button.getAttribute('data-tool');
        modal.querySelectorAll('[data-tool]').forEach(function (b) { b.classList.toggle('is-active', b === button); });
      });
    });
    colorInput.addEventListener('input', function () {
      style.color = colorInput.value || '#dc2626';
      applyStyleToSelectedText();
    });
    sizeInput.addEventListener('change', function () {
      style.size = sizeInput.value || 'medium';
      applyStyleToSelectedText();
    });
    undoButton.addEventListener('click', function () {
      const previous = history.pop();
      if (!previous) return;
      restoreOperations(previous);
      selectedTextIndex = -1;
      updateHistoryButtons();
      render();
    });
    resetButton.addEventListener('click', function () {
      if (operations.length) {
        pushHistory();
      }
      operations.length = 0;
      selectedTextIndex = -1;
      updateHistoryButtons();
      render();
    });
    const fileInput = modal.querySelector('[data-action=\"replace-input\"]');
    const replaceStatus = modal.querySelector('[data-replace-status]');
    const setReplaceStatus = function (message, isError) {
      replaceStatus.textContent = message || '';
      replaceStatus.classList.toggle('is-error', !!isError);
    };
    const replaceImageBlob = async function (nextBlob, message) {
      img = await blobToImage(nextBlob);
      operations.length = 0;
      history.length = 0;
      selectedTextIndex = -1;
      activeOperation = null;
      drawing = false;
      draggingText = false;
      configureCanvasForImage();
      render();
      updateHistoryButtons();
      setReplaceStatus(message || label('replacementReady', 'Replacement screenshot loaded.'), false);
    };
    const handleReplacementBlob = async function (candidate) {
      try {
        const nextBlob = await normalizeReplacementImage(candidate);
        await replaceImageBlob(nextBlob, label('replacementReady', 'Replacement screenshot loaded.'));
      } catch (err) {
        setReplaceStatus(err && err.message ? err.message : label('unsupportedImage', 'Unsupported image.'), true);
      }
    };
    modal.querySelector('[data-action=\"replace-file\"]').addEventListener('click', function () {
      fileInput.click();
    });
    fileInput.addEventListener('change', function () {
      const file = fileInput.files && fileInput.files[0];
      if (file) {
        handleReplacementBlob(file);
      }
      fileInput.value = '';
    });
    modal.addEventListener('paste', function (event) {
      const pasted = imageFromPasteEvent(event);
      if (!pasted) {
        return;
      }
      event.preventDefault();
      handleReplacementBlob(pasted);
    });
    modal.querySelector('[data-action=\"cancel\"]').addEventListener('click', function () { state.videoBlob = null; modal.parentNode.removeChild(modal); unlockFeedbackUi(); restoreFocus(); });
    modal.querySelector('[data-action=\"save\"]').addEventListener('click', async function () {
      selectedTextIndex = -1;
      render();
      const out = await canvasToBlob(canvas, 'image/png');
      modal.parentNode.removeChild(modal);
      openSubmitForm(out);
    });
    canvas.addEventListener('pointerdown', function (event) {
      const point = canvasPoint(canvas, event);
      const textIndex = hitTextOperation(ctx, operations, point);
      if (textIndex !== -1) {
        pushHistory();
        selectedTextIndex = textIndex;
        const textOperation = operations[textIndex];
        syncStyleInputsFromOperation(textOperation);
        dragOffset = { x: point.x - textOperation.x, y: point.y - textOperation.y };
        draggingText = true;
        canvas.setPointerCapture && canvas.setPointerCapture(event.pointerId);
        render();
        return;
      }
      selectedTextIndex = -1;
      if (tool === 'text') {
        const text = window.prompt(label('annotationPrompt', 'Enter annotation text'), label('annotationDefault', 'Issue location'));
        if (text) {
          pushHistory();
          operations.push(Object.assign({ type: 'text', text: text, x: point.x, y: point.y }, currentOperationStyle()));
          selectedTextIndex = operations.length - 1;
          updateHistoryButtons();
          render();
        }
        return;
      }
      drawing = true;
      pushHistory();
      if (tool === 'brush') {
        activeOperation = Object.assign({ type: 'brush', points: [point] }, currentOperationStyle());
      } else {
        activeOperation = Object.assign({ type: tool, start: point, end: point }, currentOperationStyle());
      }
      canvas.setPointerCapture && canvas.setPointerCapture(event.pointerId);
      render(activeOperation);
    });
    canvas.addEventListener('pointermove', function (event) {
      const point = canvasPoint(canvas, event);
      if (draggingText && selectedTextIndex !== -1) {
        operations[selectedTextIndex].x = point.x - dragOffset.x;
        operations[selectedTextIndex].y = point.y - dragOffset.y;
        render();
        return;
      }
      if (!drawing || !activeOperation) return;
      if (activeOperation.type === 'brush') {
        activeOperation.points.push(point);
      } else {
        activeOperation.end = point;
      }
      render(activeOperation);
    });
    ['pointerup', 'pointerleave', 'pointercancel'].forEach(function (name) {
      canvas.addEventListener(name, function (event) {
        if (draggingText) {
          draggingText = false;
          canvas.releasePointerCapture && canvas.releasePointerCapture(event.pointerId);
          render();
          return;
        }
        if (drawing && activeOperation) {
          operations.push(activeOperation);
          activeOperation = null;
          updateHistoryButtons();
          render();
        }
        drawing = false;
        canvas.releasePointerCapture && canvas.releasePointerCapture(event.pointerId);
      });
    });
    modal.addEventListener('keydown', trapKeys);
    focusWithoutScroll(modal.querySelector('[data-action=\"save\"]'));
  }

  function canvasPoint(canvas, event) {
    const rect = canvas.getBoundingClientRect();
    const scaleX = canvas.width / rect.width;
    const scaleY = canvas.height / rect.height;
    return { x: (event.clientX - rect.left) * scaleX, y: (event.clientY - rect.top) * scaleY };
  }

  function drawOperation(ctx, operation) {
    if (!operation) return;
    const color = operation.color || '#dc2626';
    ctx.lineWidth = operation.lineWidth || (operation.type === 'brush' ? 5 : 4);
    ctx.strokeStyle = color;
    ctx.fillStyle = hexToRgba(color, .16);
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';
    if (operation.type === 'rect') {
      ctx.strokeRect(operation.start.x, operation.start.y, operation.end.x - operation.start.x, operation.end.y - operation.start.y);
      return;
    }
    if (operation.type === 'arrow') {
      drawArrow(ctx, operation.start.x, operation.start.y, operation.end.x, operation.end.y);
      return;
    }
    if (operation.type === 'pixelate') {
      ctx.fillStyle = hexToRgba(color, .72);
      ctx.fillRect(operation.start.x, operation.start.y, operation.end.x - operation.start.x, operation.end.y - operation.start.y);
      return;
    }
    if (operation.type === 'text') {
      drawTextOperation(ctx, operation);
      return;
    }
    if (operation.type === 'brush') {
      const points = operation.points || [];
      if (points.length < 2) return;
      ctx.beginPath();
      ctx.moveTo(points[0].x, points[0].y);
      for (let i = 1; i < points.length; i++) {
        ctx.lineTo(points[i].x, points[i].y);
      }
      ctx.stroke();
    }
  }


  function drawTextOperation(ctx, operation) {
    ctx.save();
    ctx.font = operation.font || ('bold ' + (operation.fontSize || 20) + 'px sans-serif');
    ctx.fillStyle = operation.color || '#dc2626';
    ctx.textBaseline = 'alphabetic';
    ctx.fillText(operation.text, operation.x, operation.y);
    ctx.restore();
  }

  function textOperationBounds(ctx, operation) {
    ctx.save();
    const fontSize = operation.fontSize || 20;
    ctx.font = operation.font || ('bold ' + fontSize + 'px sans-serif');
    const width = Math.max(24, ctx.measureText(operation.text).width);
    ctx.restore();
    const height = fontSize + 6;
    return {
      x: operation.x - 6,
      y: operation.y - height - 6,
      width: width + 12,
      height: height + 12
    };
  }

  function drawTextSelection(ctx, operation) {
    const box = textOperationBounds(ctx, operation);
    ctx.save();
    ctx.setLineDash([5, 4]);
    ctx.lineWidth = 2;
    ctx.strokeStyle = '#0f766e';
    ctx.fillStyle = 'rgba(15, 118, 110, .08)';
    ctx.fillRect(box.x, box.y, box.width, box.height);
    ctx.strokeRect(box.x, box.y, box.width, box.height);
    ctx.restore();
  }

  function hitTextOperation(ctx, operations, point) {
    for (let i = operations.length - 1; i >= 0; i--) {
      const operation = operations[i];
      if (operation.type !== 'text') continue;
      const box = textOperationBounds(ctx, operation);
      if (point.x >= box.x && point.x <= box.x + box.width && point.y >= box.y && point.y <= box.y + box.height) {
        return i;
      }
    }
    return -1;
  }

  function styleMetrics(size) {
    if (size === 'small') {
      return { lineWidth: 2, fontSize: 16 };
    }
    if (size === 'large') {
      return { lineWidth: 8, fontSize: 32 };
    }
    return { lineWidth: 4, fontSize: 22 };
  }

  function hexToRgba(color, alpha) {
    const match = /^#?([a-f\d]{2})([a-f\d]{2})([a-f\d]{2})$/i.exec(color || '');
    if (!match) {
      return 'rgba(220, 38, 38, ' + alpha + ')';
    }
    return 'rgba(' + parseInt(match[1], 16) + ', ' + parseInt(match[2], 16) + ', ' + parseInt(match[3], 16) + ', ' + alpha + ')';
  }
  function drawArrow(ctx, fromX, fromY, toX, toY) {
    const head = 14;
    const angle = Math.atan2(toY - fromY, toX - fromX);
    ctx.beginPath();
    ctx.moveTo(fromX, fromY);
    ctx.lineTo(toX, toY);
    ctx.lineTo(toX - head * Math.cos(angle - Math.PI / 6), toY - head * Math.sin(angle - Math.PI / 6));
    ctx.moveTo(toX, toY);
    ctx.lineTo(toX - head * Math.cos(angle + Math.PI / 6), toY - head * Math.sin(angle + Math.PI / 6));
    ctx.stroke();
  }

  async function openSubmitForm(blob) {
    const dataUrl = await blobToDataUrl(blob);
    const videoBlob = state.videoBlob;
    const videoUrl = videoBlob ? URL.createObjectURL(videoBlob) : '';
    const modal = document.createElement('div');
    modal.className = 'mxp-feedback-modal mxp-feedback-ignore';
    modal.setAttribute('role', 'dialog');
    modal.setAttribute('aria-modal', 'true');
    modal.innerHTML = '' +
      '<div class="mxp-feedback-dialog">' +
      '<button type="button" class="mxp-feedback-close" aria-label="' + escapeHtml(label('cancel', 'Close')) + '">×</button>' +
      '<h2>' + escapeHtml(label('reportTitle', 'Report website issue')) + '</h2>' +
      '<p class="mxp-feedback-help">' + escapeHtml(label('reportHelp', 'Briefly describe the issue. The annotated screenshot is sent with your report.')) + '</p>' +
      '<img class="mxp-feedback-preview" alt="' + escapeHtml(label('screenshotPreview', 'Annotated screenshot preview')) + '" />' +
      (videoUrl ? '<p class="mxp-feedback-video-note">' + escapeHtml(label('recordingAttached', 'Screen recording attached.')) + '</p><video class="mxp-feedback-video-preview" controls preload="metadata"></video>' : '') +
      '<label class="mxp-feedback-label">' + escapeHtml(label('messageLabel', 'Issue description')) + ' <span>' + escapeHtml(label('required', 'Required')) + '</span></label>' +
      '<textarea class="mxp-feedback-message" maxlength="' + Number(config.maxMessageLength || 2000) + '" rows="5" placeholder="' + escapeHtml(label('placeholder', 'Example: the checkout button is covered by the bottom toolbar on mobile')) + '"></textarea>' +
      '<div class="mxp-feedback-alert" role="alert" hidden></div>' +
      '<div class="mxp-feedback-actions">' +
      '<button type="button" class="mxp-feedback-secondary" data-action="retake">' + escapeHtml(label('retake', 'Retake')) + '</button>' +
      '<button type="button" class="mxp-feedback-secondary" data-action="cancel">' + escapeHtml(label('cancel', 'Cancel')) + '</button>' +
      '<button type="button" class="mxp-feedback-primary" data-action="submit">' + escapeHtml(label('submit', 'Submit report')) + '</button>' +
      '</div>' +
      '</div>';
    document.body.appendChild(modal);
    modal.querySelector('.mxp-feedback-preview').src = dataUrl;
    if (videoUrl) {
      modal.querySelector('.mxp-feedback-video-preview').src = videoUrl;
    }
    const cleanupPreview = function () {
      if (videoUrl) {
        URL.revokeObjectURL(videoUrl);
      }
    };
    modal.addEventListener('mxp-feedback:closing', cleanupPreview, { once: true });
    const message = modal.querySelector('.mxp-feedback-message');
    const close = function () {
      modal.dispatchEvent(new Event('mxp-feedback:closing'));
      state.videoBlob = null;
      if (modal.parentNode) modal.parentNode.removeChild(modal);
      unlockFeedbackUi();
      restoreFocus();
    };
    modal.querySelector('.mxp-feedback-close').addEventListener('click', close);
    modal.querySelector('[data-action="cancel"]').addEventListener('click', close);
    modal.querySelector('[data-action="retake"]').addEventListener('click', function () {
      modal.dispatchEvent(new Event('mxp-feedback:closing'));
      state.videoBlob = null;
      if (modal.parentNode) modal.parentNode.removeChild(modal);
      unlockFeedbackUi();
      startReport();
    });
    modal.querySelector('[data-action="submit"]').addEventListener('click', function () { submitReport(modal, blob); });
    modal.addEventListener('keydown', trapKeys);
    focusWithoutScroll(message);
  }

  function trapKeys(event) {
    const modal = event.currentTarget;
    if (event.key === 'Escape') {
      event.preventDefault();
      if (confirm(label('confirmCancel', 'Cancel this report?'))) {
        modal.dispatchEvent(new Event('mxp-feedback:closing'));
        state.videoBlob = null;
        modal.parentNode.removeChild(modal);
        unlockFeedbackUi();
        restoreFocus();
      }
      return;
    }
    if (event.key !== 'Tab') return;
    const focusable = Array.prototype.slice.call(modal.querySelectorAll('button, textarea, input, select, a[href], [tabindex]:not([tabindex="-1"])')).filter(function (el) { return !el.disabled && el.offsetParent !== null; });
    if (!focusable.length) return;
    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    if (event.shiftKey && document.activeElement === first) {
      event.preventDefault();
      last.focus();
    } else if (!event.shiftKey && document.activeElement === last) {
      event.preventDefault();
      first.focus();
    }
  }

  async function submitReport(modal, blob) {
    if (state.submitting) return;
    const message = modal.querySelector('.mxp-feedback-message').value.trim();
    const alert = modal.querySelector('.mxp-feedback-alert');
    const submit = modal.querySelector('[data-action="submit"]');
    if (!message) {
      setAlert(alert, label('emptyMessage', 'Please enter an issue description.'));
      return;
    }
    state.submitting = true;
    submit.disabled = true;
    submit.textContent = label('sending', 'Sending...');
    try {
      const json = await reportTransport.sendReport(currentReportPayload(), message, blob, state.videoBlob, 'mxp-feedback.png', state.videoBlob ? 'mxp-feedback.' + videoFileExtension(state.videoBlob) : '');
      modal.dispatchEvent(new Event('mxp-feedback:closing'));
      state.videoBlob = null;
      modal.querySelector('.mxp-feedback-dialog').innerHTML = '<h2>' + escapeHtml(label('successTitle', 'Report sent')) + '</h2><p class="mxp-feedback-success">' + escapeHtml(label('success', 'Sent. Trace ID: ')) + '<code>' + escapeHtml(json.trace_id || '') + '</code></p><div class="mxp-feedback-actions"><button type="button" class="mxp-feedback-primary" data-action="done">' + escapeHtml(label('done', 'Done')) + '</button></div>';
      modal.querySelector('[data-action="done"]').addEventListener('click', function () { modal.parentNode.removeChild(modal); unlockFeedbackUi(); restoreFocus(); });
      focusWithoutScroll(modal.querySelector('[data-action="done"]'));
    } catch (err) {
      setAlert(alert, label('error', 'Submit failed. Please try again later.') + ' ' + (err && err.message ? err.message : ''));
      submit.disabled = false;
      submit.textContent = label('submit', 'Submit report');
    } finally {
      state.submitting = false;
    }
  }

  function clientContext() {
    return {
      url: window.location.href,
      title: document.title || '',
      language: navigator.language || '',
      timezone: Intl && Intl.DateTimeFormat ? Intl.DateTimeFormat().resolvedOptions().timeZone : '',
      userAgent: navigator.userAgent || '',
      consoleErrors: state.consoleErrors.slice(-10),
      seo: seoContext()
    };
  }

  function seoContext() {
    const meta = function (selector) {
      const el = document.querySelector(selector);
      return truncateText(el ? (el.getAttribute('content') || el.getAttribute('href') || '') : '', 500);
    };
    const headings = Array.prototype.slice.call(document.querySelectorAll('h1')).map(function (el) {
      return truncateText((el.textContent || '').replace(/\s+/g, ' ').trim(), 160);
    }).filter(Boolean).slice(0, 5);
    const jsonLdTypes = [];
    Array.prototype.slice.call(document.querySelectorAll('script[type="application/ld+json"]')).forEach(function (el) {
      try {
        collectJsonLdTypes(JSON.parse(el.textContent || '{}'), jsonLdTypes);
      } catch (err) {}
    });
    return {
      documentTitle: truncateText(document.title || '', 500),
      metaTitle: meta('meta[name="title"]'),
      description: meta('meta[name="description"]'),
      robots: meta('meta[name="robots"]'),
      canonical: meta('link[rel="canonical"]'),
      ogTitle: meta('meta[property="og:title"]'),
      ogDescription: meta('meta[property="og:description"]'),
      ogUrl: meta('meta[property="og:url"]'),
      ogType: meta('meta[property="og:type"]'),
      ogImage: meta('meta[property="og:image"]'),
      twitterCard: meta('meta[name="twitter:card"]'),
      twitterTitle: meta('meta[name="twitter:title"]'),
      twitterDescription: meta('meta[name="twitter:description"]'),
      twitterImage: meta('meta[name="twitter:image"]'),
      h1: headings,
      jsonLdTypes: jsonLdTypes
    };
  }

  function collectJsonLdTypes(value, output) {
    if (!value || output.length >= 10) {
      return;
    }
    if (Array.isArray(value)) {
      value.forEach(function (item) { collectJsonLdTypes(item, output); });
      return;
    }
    if (typeof value !== 'object') {
      return;
    }
    if (value['@type']) {
      const types = Array.isArray(value['@type']) ? value['@type'] : [value['@type']];
      types.forEach(function (type) {
        type = truncateText(type, 80);
        if (type && output.indexOf(type) === -1 && output.length < 10) {
          output.push(type);
        }
      });
    }
    Object.keys(value).forEach(function (key) {
      if (key === '@type') return;
      collectJsonLdTypes(value[key], output);
    });
  }

  function truncateText(value, limit) {
    value = String(value || '').replace(/\s+/g, ' ').trim();
    return value.length > limit ? value.slice(0, limit - 1) + '…' : value;
  }

  function setAlert(el, message) {
    el.hidden = false;
    el.textContent = message;
    el.focus && el.focus();
  }

  function showStatus(message) {
    hideStatus();
    const overlay = document.createElement('div');
    overlay.className = 'mxp-feedback-status mxp-feedback-ignore';
    overlay.setAttribute('role', 'status');
    overlay.textContent = message;
    document.body.appendChild(overlay);
    state.overlay = overlay;
  }

  function showTemporaryStatus(message) {
    showStatus(message);
    window.setTimeout(function () {
      if (state.overlay && state.overlay.textContent === message) {
        hideStatus();
      }
    }, 5000);
  }

  function hideStatus() {
    if (state.overlay && state.overlay.parentNode) {
      state.overlay.parentNode.removeChild(state.overlay);
    }
    state.overlay = null;
  }

  function showFormError(code, message) {
    hideStatus();
    const modal = document.createElement('div');
    modal.className = 'mxp-feedback-modal mxp-feedback-ignore';
    modal.setAttribute('role', 'dialog');
    modal.setAttribute('aria-modal', 'true');
    modal.innerHTML = '<div class="mxp-feedback-dialog"><h2>' + escapeHtml(label('unableTitle', 'Could not create report')) + '</h2><div class="mxp-feedback-alert" role="alert">' + escapeHtml(message) + ' <code>' + escapeHtml(code) + '</code></div><div class="mxp-feedback-actions"><button type="button" class="mxp-feedback-secondary" data-action="cancel">' + escapeHtml(label('cancel', 'Cancel')) + '</button><button type="button" class="mxp-feedback-primary" data-action="retry">' + escapeHtml(label('retry', 'Retry')) + '</button></div></div>';
    document.body.appendChild(modal);
    modal.querySelector('[data-action="cancel"]').addEventListener('click', function () { modal.parentNode.removeChild(modal); unlockFeedbackUi(); restoreFocus(); });
    modal.querySelector('[data-action="retry"]').addEventListener('click', function () { modal.parentNode.removeChild(modal); unlockFeedbackUi(); startReport(); });
    focusWithoutScroll(modal.querySelector('[data-action="retry"]'));
  }

  function lockFeedbackUi() {
    if (state.uiLocked) return;
    state.uiLocked = true;
    const body = document.body;
    const doc = document.documentElement;
    const scrollX = window.pageXOffset || doc.scrollLeft || 0;
    const scrollY = window.pageYOffset || doc.scrollTop || 0;
    state.scrollLock = body ? {
      x: scrollX,
      y: scrollY,
      bodyPosition: body.style.position,
      bodyTop: body.style.top,
      bodyLeft: body.style.left,
      bodyRight: body.style.right,
      bodyWidth: body.style.width,
      bodyOverflow: body.style.overflow,
      htmlScrollBehavior: doc.style.scrollBehavior
    } : null;
    if (body) {
      body.style.position = 'fixed';
      body.style.top = '-' + scrollY + 'px';
      body.style.left = '-' + scrollX + 'px';
      body.style.right = '0';
      body.style.width = '100%';
      body.style.overflow = 'hidden';
    }
    document.documentElement.classList.add('mxp-feedback-ui-active');
    body && body.classList.add('mxp-feedback-ui-active');
  }

  function unlockFeedbackUi() {
    const scrollLock = state.scrollLock;
    const body = document.body;
    const doc = document.documentElement;
    state.uiLocked = false;
    state.scrollLock = null;
    document.documentElement.classList.remove('mxp-feedback-ui-active');
    body && body.classList.remove('mxp-feedback-ui-active');
    if (body && scrollLock) {
      body.style.position = scrollLock.bodyPosition;
      body.style.top = scrollLock.bodyTop;
      body.style.left = scrollLock.bodyLeft;
      body.style.right = scrollLock.bodyRight;
      body.style.width = scrollLock.bodyWidth;
      body.style.overflow = scrollLock.bodyOverflow;
      doc.style.scrollBehavior = 'auto';
      window.scrollTo(scrollLock.x, scrollLock.y);
      doc.style.scrollBehavior = scrollLock.htmlScrollBehavior;
    }
  }

  function enforcePainterroTopLayer() {
    let attempts = 0;
    const apply = function () {
      attempts += 1;
      ['.ptro-holder-wrapper', '.ptro-holder', '.ptro-wrapper'].forEach(function (selector) {
        document.querySelectorAll(selector).forEach(function (el) {
          el.classList.add('mxp-feedback-painterro-layer', 'mxp-feedback-ignore');
        });
      });
      if (attempts < 8 && state.uiLocked) {
        window.setTimeout(apply, 50);
      }
    };
    apply();
  }

  function restoreFocus() {
    focusWithoutScroll(state.lastFocus || state.button);
  }

  function focusWithoutScroll(el) {
    if (!el || typeof el.focus !== 'function') {
      return;
    }
    const x = window.pageXOffset || document.documentElement.scrollLeft || 0;
    const y = window.pageYOffset || document.documentElement.scrollTop || 0;
    try {
      el.focus({ preventScroll: true });
    } catch (err) {
      el.focus();
      window.scrollTo(x, y);
    }
  }

  function escapeHtml(value) {
    return String(value).replace(/[&<>'"]/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;' })[c];
    });
  }
})();
