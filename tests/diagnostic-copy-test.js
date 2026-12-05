'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const projectRoot = path.join(__dirname, '..');
const jsSource = fs.readFileSync(path.join(projectRoot, 'public', 'assets', 'app.js'), 'utf8');
const indexSource = fs.readFileSync(path.join(projectRoot, 'public', 'index.php'), 'utf8');
const start = jsSource.indexOf('  function setButtonIcon(button, label) {');
const end = jsSource.indexOf('  function appendDiagnostic(target, data) {');
assert.ok(start >= 0 && end > start, 'clipboard helpers must remain in the expected module section');
const helpers = jsSource.slice(start, end);

// Guard the real modal/global-copy event handlers as well as the isolated
// clipboard helper: invoking the Clipboard API must happen before disabling
// the clicked control, while transient user activation is still available.
const modalCopyStart = jsSource.indexOf("copyButton.addEventListener('click', function () {");
const modalCopyEnd = jsSource.indexOf('heading.appendChild(copyButton)', modalCopyStart);
assert.ok(modalCopyStart >= 0 && modalCopyEnd > modalCopyStart, 'diagnostic modal copy handler must exist');
const modalCopyHandler = jsSource.slice(modalCopyStart, modalCopyEnd);
assert.match(modalCopyHandler, /var copyTask = copyDiagnosticPayload\(data, copyButton\);\s*copyButton\.disabled = true;/,
  'diagnostic modal must start copy before disabling the clicked button');

const bulkCopyStart = jsSource.indexOf('function copyBulkData(payload, button, status) {');
const bulkCopyEnd = jsSource.indexOf('function appendBulkResult(', bulkCopyStart);
assert.ok(bulkCopyStart >= 0 && bulkCopyEnd > bulkCopyStart, 'bulk-result copy handler must exist');
const bulkCopyHandler = jsSource.slice(bulkCopyStart, bulkCopyEnd);
assert.match(bulkCopyHandler, /var copyTask = copyDiagnosticPayload\(payload, button\);\s*button\.disabled = true;/,
  'bulk copy must start before disabling the clicked button');

function createEnvironment({secureContext = false, clipboard, execCommandResult = true, nativeDialog = false} = {}) {
  const document = {body: null, activeElement: null, lastTextarea: null, copyCalls: 0, dialog: null};

  function makeElement(tagName) {
    const listeners = {};
    let ownTextContent = '';
    const element = {
      tagName,
      style: {},
      attributes: {},
      children: [],
      value: '',
      textContent: '',
      className: '',
      readOnly: false,
      rows: 0,
      focused: false,
      selected: false,
      parentNode: null,
      setAttribute(name, value) { this.attributes[name] = value; if (name === 'class') this.className = String(value); },
      appendChild(child) {
        child.parentNode = this;
        this.children.push(child);
        return child;
      },
      replaceChildren(...children) {
        this.children.forEach((child) => { child.parentNode = null; });
        this.children = [];
        ownTextContent = '';
        children.forEach((child) => this.appendChild(child));
      },
      querySelector(selector) {
        const className = selector.startsWith('.') ? selector.slice(1) : '';
        for (const child of this.children) {
          if (className && String(child.className || '').split(/\s+/).includes(className)) return child;
          if (typeof child.querySelector === 'function') {
            const match = child.querySelector(selector);
            if (match) return match;
          }
        }
        return null;
      },
      remove() {
        this.removed = true;
        if (this.parentNode) this.parentNode.children = this.parentNode.children.filter((item) => item !== this);
      },
      focus() { this.focused = true; document.activeElement = this; },
      select() { this.selected = true; },
      setSelectionRange(startIndex, endIndex) { this.selectionRange = [startIndex, endIndex]; },
      addEventListener(name, callback) { (listeners[name] ||= []).push(callback); },
      dispatch(name) { (listeners[name] || []).forEach((callback) => callback({type: name})); },
      closest(selector) {
        if (selector !== 'dialog') return null;
        let current = this;
        while (current) {
          if (current.tagName === 'dialog') return current;
          current = current.parentNode;
        }
        return null;
      },
    };
    Object.defineProperty(element, 'textContent', {
      get() { return this.children.length ? this.children.map((child) => String(child.textContent || '')).join('') : ownTextContent; },
      set(value) {
        ownTextContent = String(value == null ? '' : value);
        this.children.forEach((child) => { child.parentNode = null; });
        this.children = [];
      },
    });
    if (tagName === 'textarea') document.lastTextarea = element;
    return element;
  }

  document.createElement = makeElement;
  document.createElementNS = (_namespace, tagName) => makeElement(tagName);
  document.createTextNode = (text) => ({nodeType: 3, textContent: String(text), parentNode: null});
  document.body = makeElement('body');
  if (nativeDialog) {
    document.dialog = makeElement('dialog');
    document.dialog.open = true;
    document.body.appendChild(document.dialog);
  }
  document.querySelector = (selector) => selector === 'dialog[open]' && document.dialog && document.dialog.open
    ? document.dialog : null;
  document.execCommand = (command) => {
    assert.equal(command, 'copy');
    document.copyCalls += 1;
    assert.ok(document.lastTextarea && document.lastTextarea.focused && document.lastTextarea.selected,
      'legacy copy must focus and select a textarea synchronously before execCommand');
    if (nativeDialog && document.lastTextarea.parentNode !== document.dialog) return false;
    return typeof execCommandResult === 'function' ? execCommandResult() : execCommandResult;
  };

  const target = makeElement('div');
  if (document.dialog) document.dialog.appendChild(target);
  target.querySelector = (selector) => selector === '.diag-copy-fallback'
    ? target.children.find((child) => child.className === 'diag-copy-fallback') || null
    : null;
  const copyButton = makeElement('button');
  target.appendChild(copyButton);

  const context = {
    document,
    navigator: clipboard === undefined ? {} : {clipboard},
    window: {isSecureContext: secureContext},
    Promise,
    JSON,
    textElement(tag, className, text) {
      const element = makeElement(tag);
      element.className = className || '';
      element.textContent = text == null ? '' : String(text);
      return element;
    },
  };
  vm.runInNewContext(helpers + '\nthis.copyDiagnosticPayload = copyDiagnosticPayload; this.showManualCopyFallback = showManualCopyFallback;', context);
  return {context, document, target, copyButton};
}

(async () => {
  const payload = {
    success: false,
    connection: {protocol: 'SNMP v2 / v2c', target: '10.10.90.230:161'},
    summary: 'Timeout diagnostic payload',
  };

  // HTTP: legacy copy executes synchronously inside the original click call.
  const http = createEnvironment({secureContext: false, execCommandResult: true});
  const httpPromise = http.context.copyDiagnosticPayload(payload);
  assert.equal(http.document.copyCalls, 1, 'HTTP copy must be attempted synchronously before returning a Promise');
  const httpResult = await httpPromise;
  assert.equal(httpResult.copied, true);
  assert.ok(httpResult.content.includes('Timeout diagnostic payload'));
  console.log('PASS: HTTP/IIS uses synchronous legacy clipboard copy');

  // A native modal is top-layer content: the temporary textarea must be
  // appended inside that dialog, otherwise Chromium can reject focus/copy.
  const modal = createEnvironment({secureContext: false, execCommandResult: true, nativeDialog: true});
  const modalResult = await modal.context.copyDiagnosticPayload(payload, modal.copyButton);
  assert.equal(modalResult.copied, true);
  assert.equal(modal.document.lastTextarea.parentNode, modal.document.dialog,
    'copy textarea must remain inside the open native dialog');
  assert.equal(modal.document.copyCalls, 1);
  console.log('PASS: native modal uses an in-dialog textarea for legacy copy');

  // When the asynchronous Clipboard API rejects, do not race execCommand
  // against it. Render the selectable content and retry only on a fresh click.
  const modalDeniedClipboard = createEnvironment({
    secureContext: true,
    nativeDialog: true,
    clipboard: {writeText: () => Promise.reject(new Error('permission denied'))},
    execCommandResult: true,
  });
  const modalDeniedResult = await modalDeniedClipboard.context.copyDiagnosticPayload(payload, modalDeniedClipboard.copyButton);
  assert.equal(modalDeniedResult.copied, false);
  assert.equal(modalDeniedClipboard.document.copyCalls, 0, 'async Clipboard API rejection must not race an automatic execCommand attempt');
  const deniedStatus = modalDeniedClipboard.context.textElement('span', 'status', '');
  modalDeniedClipboard.context.showManualCopyFallback(
    modalDeniedClipboard.target,
    modalDeniedResult.content,
    modalDeniedClipboard.copyButton,
    deniedStatus
  );
  const deniedFallback = modalDeniedClipboard.target.querySelector('.diag-copy-fallback');
  const deniedRetry = deniedFallback.children.find((child) => String(child.className).split(/\s+/).includes('diag-copy-retry'));
  assert.ok(modalDeniedClipboard.document.lastTextarea.selected, 'modal fallback text must be selected after asynchronous denial');
  deniedRetry.dispatch('click');
  assert.equal(modalDeniedClipboard.document.copyCalls, 1, 'retry button must make a fresh synchronous copy attempt');
  assert.equal(modalDeniedClipboard.copyButton.textContent, 'Datos copiados');
  assert.match(deniedStatus.textContent, /Se copiaron/);
  console.log('PASS: async Clipboard denial offers selected text and a fresh-click retry inside the modal');

  // HTTPS: modern Clipboard API resolves successfully.
  const modern = createEnvironment({
    secureContext: true,
    clipboard: {writeText: (text) => Promise.resolve(assert.ok(text.includes('Timeout diagnostic payload')))},
  });
  const modernResult = await modern.context.copyDiagnosticPayload(payload);
  assert.equal(modernResult.copied, true);
  console.log('PASS: HTTPS uses navigator.clipboard.writeText');

  // The API can exist but throw before returning a Promise (for example, a SecurityError).
  const throwing = createEnvironment({
    secureContext: true,
    clipboard: {writeText: () => { throw new Error('synchronous SecurityError'); }},
    execCommandResult: true,
  });
  const throwingResult = await throwing.context.copyDiagnosticPayload(payload);
  assert.equal(throwingResult.copied, true, 'a synchronous clipboard API exception may use the same-click legacy fallback');
  assert.equal(throwing.document.copyCalls, 1);
  let fallback = null;
  console.log('PASS: synchronous Clipboard API exceptions use the in-gesture legacy fallback');

  // A rejected Clipboard API promise uses the manual panel. A retry button
  // is a separate user action and invokes execCommand synchronously.
  const denied = createEnvironment({
    secureContext: true,
    clipboard: {writeText: () => Promise.reject(new Error('permission denied'))},
    execCommandResult: true,
  });
  const deniedResult = await denied.context.copyDiagnosticPayload(payload);
  assert.equal(deniedResult.copied, false);
  const primaryButton = denied.context.textElement('button', 'primary', 'Copiar todos los datos');
  denied.context.setButtonIcon(primaryButton, 'Copiar todos los datos');
  const status = denied.context.textElement('span', 'status', '');
  denied.context.showManualCopyFallback(denied.target, deniedResult.content, primaryButton, status);
  fallback = denied.target.querySelector('.diag-copy-fallback');
  const textarea = fallback.children.find((child) => child.tagName === 'textarea');
  const retryButton = fallback.children.find((child) => String(child.className).split(/\s+/).includes('diag-copy-retry'));
  assert.ok(textarea && textarea.focused && textarea.selected, 'fallback text must be focused and selected');
  assert.ok(retryButton, 'fallback must provide an explicit second copy action');
  retryButton.dispatch('click');
  assert.equal(primaryButton.textContent, 'Datos copiados');
  assert.ok(primaryButton.querySelector('.button-icon'), 'successful retry must preserve the real SVG button icon');
  assert.match(status.textContent, /Se copiaron/);
  assert.equal(denied.target.querySelector('.diag-copy-fallback'), null);
  console.log('PASS: denied Clipboard API offers selected text and a second working copy button');

  // HTTP fallback denied: show selected text rather than reporting false success.
  const blocked = createEnvironment({secureContext: false, execCommandResult: false});
  const blockedResult = await blocked.context.copyDiagnosticPayload(payload);
  assert.equal(blockedResult.copied, false);
  blocked.context.showManualCopyFallback(blocked.target, blockedResult.content, null, null);
  fallback = blocked.target.querySelector('.diag-copy-fallback');
  assert.ok(fallback && fallback.children.some((child) => child.tagName === 'textarea' && child.selected));
  console.log('PASS: blocked HTTP clipboard never reports a false success');

  // Ensure asset URLs always change with the release version so browsers cannot keep stale JS.
  assert.match(indexSource, /assets\/app\.css\?v=<\?= app_h\(APP_VERSION\) \?>/);
  assert.match(indexSource, /assets\/app\.js\?v=<\?= app_h\(APP_VERSION\) \?>/);
  console.log('PASS: CSS/JS cache keys follow APP_VERSION dynamically');
})().catch((error) => {
  console.error(error.stack || error.message);
  process.exitCode = 1;
});
