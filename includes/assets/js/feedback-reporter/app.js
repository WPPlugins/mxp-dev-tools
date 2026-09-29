(function () {
  'use strict';

  const config = window.MxpFeedbackReporter || null;
  if (!config || !config.restUrl || !config.nonce) {
    return;
  }

  const state = {
    button: null,
    overlay: null,
    annotatedBlob: null,
    originalBlob: null,
    submitting: false,
    consoleErrors: [],
    lastFocus: null,
    uiLocked: false,
    snapdomPromise: null,
  };

  function label(key, fallback) {
    return (config.labels && config.labels[key]) || fallback;
  }


  const originalConsoleError = window.console && window.console.error;
  if (originalConsoleError) {
    window.console.error = function () {
      try {
        state.consoleErrors.push(Array.prototype.slice.call(arguments).map(String).join(' '));
        state.consoleErrors = state.consoleErrors.slice(-10);
      } catch (err) {}
      return originalConsoleError.apply(this, arguments);
    };
  }

  window.addEventListener('error', function (event) {
    state.consoleErrors.push([event.message, event.filename, event.lineno].filter(Boolean).join(' '));
    state.consoleErrors = state.consoleErrors.slice(-10);
  });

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
    setButtonLoading(true);
    showStatus(label('capturing', 'Capturing current screen...'));
    try {
      const blob = await capturePage();
      state.originalBlob = blob;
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

  function setButtonLoading(loading) {
    if (!state.button) return;
    state.button.disabled = loading;
    state.button.classList.toggle('is-loading', loading);
    state.button.textContent = loading ? label('processing', 'Processing...') : label('button', 'Report issue');
  }

  async function capturePage() {
    const target = document.querySelector(config.captureTarget || 'body') || document.body;
    const restore = preparePrivacyOverlays();
    await nextFrame();
    try {
      const metrics = viewportCaptureMetrics(target);
      const width = metrics.width;
      const height = metrics.height;
      let blob = null;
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
      if (blob.size > Number(config.maxImageBytes || 3145728)) {
        blob = await shrinkBlob(blob);
      }
      if (blob.size > Number(config.maxImageBytes || 3145728)) {
        throw new Error('Screenshot exceeds the size limit.');
      }
      return blob;
    } finally {
      restore();
    }
  }

  function viewportCaptureMetrics(target) {
    const viewport = window.visualViewport || null;
    const width = Math.max(1, Math.min(Math.round(viewport && viewport.width ? viewport.width : (window.innerWidth || target.clientWidth || 1)), Number(config.maxCanvasWidth || 1920)));
    const height = Math.max(1, Math.min(Math.round(viewport && viewport.height ? viewport.height : (window.innerHeight || target.clientHeight || 1)), Number(config.maxCanvasHeight || 3000)));
    const scrollX = Math.max(0, Math.round(window.scrollX || window.pageXOffset || 0));
    const scrollY = Math.max(0, Math.round(window.scrollY || window.pageYOffset || 0));
    const doc = document.documentElement || document.body;
    return {
      width: width,
      height: height,
      scrollX: scrollX,
      scrollY: scrollY,
      scrollWidth: Math.max(width + scrollX, target.scrollWidth || 0, doc.scrollWidth || 0, document.body ? document.body.scrollWidth || 0 : 0),
      scrollHeight: Math.max(height + scrollY, target.scrollHeight || 0, doc.scrollHeight || 0, document.body ? document.body.scrollHeight || 0 : 0)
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
      if (rect.width < 1 || rect.height < 1 || rect.right <= 0 || rect.bottom <= 0 || rect.left >= metrics.width || rect.top >= metrics.height) {
        return;
      }
      const matchedClone = cloneNodes[index];
      if (matchedClone && matchedClone.style) {
        matchedClone.style.setProperty('visibility', 'hidden', 'important');
      }
      const visibleLeft = Math.max(0, rect.left);
      const visibleTop = Math.max(0, rect.top);
      const visibleRight = Math.min(metrics.width, rect.right);
      const visibleBottom = Math.min(metrics.height, rect.bottom);
      const overlayClip = document.createElement('div');
      const overlay = original.cloneNode(true);
      removeCaptureIgnoredDescendants(overlay);
      redactMaskedDescendants(overlay);
      overlayClip.style.setProperty('position', 'absolute', 'important');
      overlayClip.style.setProperty('left', Math.round(visibleLeft) + 'px', 'important');
      overlayClip.style.setProperty('top', Math.round(visibleTop) + 'px', 'important');
      overlayClip.style.setProperty('width', Math.ceil(visibleRight - visibleLeft) + 'px', 'important');
      overlayClip.style.setProperty('height', Math.ceil(visibleBottom - visibleTop) + 'px', 'important');
      overlayClip.style.setProperty('overflow', 'hidden', 'important');
      overlayClip.style.setProperty('z-index', computed.zIndex === 'auto' ? '1' : computed.zIndex, 'important');
      overlay.style.setProperty('position', 'absolute', 'important');
      overlay.style.setProperty('left', Math.round(rect.left - visibleLeft) + 'px', 'important');
      overlay.style.setProperty('top', Math.round(rect.top - visibleTop) + 'px', 'important');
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
    if (typeof window.snapdom === 'function') {
      return window.snapdom;
    }
    if (!config.snapdomModuleUrl) {
      return null;
    }
    if (!state.snapdomPromise) {
      state.snapdomPromise = import(config.snapdomModuleUrl).then(function (module) {
        const snapdom = module && (module.snapdom || module.default);
        if (typeof snapdom === 'function') {
          window.snapdom = snapdom;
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
    const Painter = window.Painterro || window.painterro;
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
      canvas.width = Math.max(1, Math.round(img.width * scale));
      canvas.height = Math.max(1, Math.round(img.height * scale));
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
    modal.querySelector('[data-action=\"cancel\"]').addEventListener('click', function () { modal.parentNode.removeChild(modal); unlockFeedbackUi(); restoreFocus(); });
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
    modal.querySelector('[data-action=\"save\"]').focus();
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
    const message = modal.querySelector('.mxp-feedback-message');
    const close = function () { if (modal.parentNode) modal.parentNode.removeChild(modal); unlockFeedbackUi(); restoreFocus(); };
    modal.querySelector('.mxp-feedback-close').addEventListener('click', close);
    modal.querySelector('[data-action="cancel"]').addEventListener('click', close);
    modal.querySelector('[data-action="retake"]').addEventListener('click', function () { if (modal.parentNode) modal.parentNode.removeChild(modal); unlockFeedbackUi(); startReport(); });
    modal.querySelector('[data-action="submit"]').addEventListener('click', function () { submitReport(modal, blob); });
    modal.addEventListener('keydown', trapKeys);
    message.focus();
  }

  function trapKeys(event) {
    const modal = event.currentTarget;
    if (event.key === 'Escape') {
      event.preventDefault();
      if (confirm(label('confirmCancel', 'Cancel this report?'))) {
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
      const form = new FormData();
      form.append('nonce', config.nonce);
      form.append('message', message);
      form.append('page_url', window.location.href);
      form.append('page_title', document.title || '');
      form.append('viewport_width', String(window.innerWidth || 0));
      form.append('viewport_height', String(window.innerHeight || 0));
      form.append('screen_width', String(window.screen && window.screen.width || 0));
      form.append('screen_height', String(window.screen && window.screen.height || 0));
      form.append('device_pixel_ratio', String(window.devicePixelRatio || 1));
      form.append('client_context_json', JSON.stringify(clientContext()));
      form.append('screenshot', blob, 'mxp-feedback.png');
      const response = await fetch(config.restUrl, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-WP-Nonce': config.nonce },
        body: form
      });
      const json = await response.json().catch(function () { return {}; });
      if (!response.ok || json.success === false || json.code) {
        throw new Error((json && json.message) || 'Submit failed.');
      }
      modal.querySelector('.mxp-feedback-dialog').innerHTML = '<h2>' + escapeHtml(label('successTitle', 'Report sent')) + '</h2><p class="mxp-feedback-success">' + escapeHtml(label('success', 'Sent. Trace ID: ')) + '<code>' + escapeHtml(json.trace_id || '') + '</code></p><div class="mxp-feedback-actions"><button type="button" class="mxp-feedback-primary" data-action="done">' + escapeHtml(label('done', 'Done')) + '</button></div>';
      modal.querySelector('[data-action="done"]').addEventListener('click', function () { modal.parentNode.removeChild(modal); unlockFeedbackUi(); restoreFocus(); });
      modal.querySelector('[data-action="done"]').focus();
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
    modal.querySelector('[data-action="retry"]').focus();
  }

  function lockFeedbackUi() {
    if (state.uiLocked) return;
    state.uiLocked = true;
    document.documentElement.classList.add('mxp-feedback-ui-active');
    document.body && document.body.classList.add('mxp-feedback-ui-active');
  }

  function unlockFeedbackUi() {
    state.uiLocked = false;
    document.documentElement.classList.remove('mxp-feedback-ui-active');
    document.body && document.body.classList.remove('mxp-feedback-ui-active');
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
    if (state.lastFocus && typeof state.lastFocus.focus === 'function') {
      state.lastFocus.focus();
    } else if (state.button) {
      state.button.focus();
    }
  }

  function escapeHtml(value) {
    return String(value).replace(/[&<>'"]/g, function (c) {
      return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#039;', '"': '&quot;' })[c];
    });
  }
})();
