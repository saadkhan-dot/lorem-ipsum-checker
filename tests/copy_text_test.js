/**
 * Automated tests for Phase 4, Checkpoint 2 (Copy Text Functionality) in index.html.
 * Executes the actual inline <script> from index.html in a lightweight DOM sandbox.
 */

const fs = require("fs");
const path = require("path");
const vm = require("vm");
const assert = require("assert");

const htmlPath = path.join(__dirname, "..", "index.html");
const html = fs.readFileSync(htmlPath, "utf8");
const scriptMatches = [...html.matchAll(/<script>([\s\S]*?)<\/script>/g)];
assert(scriptMatches.length >= 1, "Expected inline <script> block in index.html");
const scriptCode = scriptMatches[scriptMatches.length - 1][1];

// Minimal DOM mock supporting element creation, textContent, innerHTML escaping, events, and selection
function createMockEnvironment() {
  class MockClassList {
    constructor(el) { this.el = el; this.set = new Set(); }
    add(...cls) { cls.forEach((c) => this.set.add(c)); }
    remove(...cls) { cls.forEach((c) => this.set.delete(c)); }
    toggle(c, force) {
      if (force === undefined) {
        if (this.set.has(c)) { this.set.delete(c); return false; }
        this.set.add(c); return true;
      }
      if (force) this.set.add(c); else this.set.delete(c);
      return Boolean(force);
    }
    contains(c) { return this.set.has(c); }
  }

  class MockElement {
    constructor(tagName) {
      this.tagName = String(tagName).toUpperCase();
      this.children = [];
      this.parentNode = null;
      this.attributes = {};
      this.dataset = {};
      this.style = { cssText: "" };
      this.listeners = {};
      this.classList = new MockClassList(this);
      this._text = "";
      this._value = "";
      this.id = "";
      this.className = "";
      this.isConnected = true;
    }
    set textContent(v) {
      this._text = v === null || v === undefined ? "" : String(v);
      this.children = [];
    }
    get textContent() {
      if (this.children.length === 0) return this._text;
      return this._text + this.children.map((c) => c.textContent).join("");
    }
    set innerHTML(v) {
      this._innerHTML = String(v);
    }
    get innerHTML() {
      if (this._innerHTML !== undefined && this.children.length === 0) return this._innerHTML;
      return this._text
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;");
    }
    set value(v) { this._value = String(v); }
    get value() { return this._value; }
    setAttribute(k, v) {
      this.attributes[k] = String(v);
      if (k === "id") this.id = String(v);
    }
    getAttribute(k) { return this.attributes[k] ?? null; }
    appendChild(child) {
      if (child.parentNode) child.parentNode.removeChild(child);
      child.parentNode = this;
      this.children.push(child);
      return child;
    }
    removeChild(child) {
      const idx = this.children.indexOf(child);
      if (idx >= 0) {
        this.children.splice(idx, 1);
        child.parentNode = null;
      }
      return child;
    }
    addEventListener(type, fn) {
      this.listeners[type] = this.listeners[type] || [];
      this.listeners[type].push(fn);
    }
    dispatchEvent(evt) {
      const list = this.listeners[evt.type] || [];
      for (const fn of list) fn(evt);
    }
    querySelectorAll(predicate) {
      const out = [];
      for (const c of this.children) {
        if (predicate(c)) out.push(c);
        if (typeof c.querySelectorAll === "function") {
          out.push(...c.querySelectorAll(predicate));
        }
      }
      return out;
    }
    focus() { doc.activeElement = this; }
    select() { this._selected = true; }
    setSelectionRange(a, b) { this._selRange = [a, b]; }
  }

  class MockTextNode {
    constructor(text) { this.textContent = String(text); this.parentNode = null; }
  }

  const toastContainer = new MockElement("div");
  toastContainer.id = "toast-container";
  const checkForm = new MockElement("form");
  checkForm.id = "checkForm";
  const body = new MockElement("body");
  body.appendChild(toastContainer);

  const selectionRanges = [];
  const doc = {
    documentElement: new MockElement("html"),
    body,
    activeElement: null,
    createElement: (tag) => new MockElement(tag),
    createTextNode: (t) => new MockTextNode(t),
    getElementById: (id) => {
      if (id === "toast-container") return toastContainer;
      if (id === "checkForm") return checkForm;
      return null;
    },
    querySelectorAll: () => [],
    addEventListener: () => {},
    execCommand: () => false,
    getSelection: () => ({
      get rangeCount() { return selectionRanges.length; },
      getRangeAt: (i) => selectionRanges[i],
      removeAllRanges: () => { selectionRanges.length = 0; },
      addRange: (r) => { selectionRanges.push(r); },
    }),
  };

  const sandbox = {
    console,
    setTimeout,
    clearTimeout,
    setInterval: () => 0,
    clearInterval: () => {},
    Map,
    Set,
    URL,
    location: { protocol: "http:", href: "http://127.0.0.1:8000/index.html" },
    localStorage: {
      _data: {},
      getItem(k) { return this._data[k] ?? null; },
      setItem(k, v) { this._data[k] = String(v); },
    },
    window: { addEventListener: () => {}, scrollTo: () => {}, open: () => {} },
    document: doc,
    navigator: {},
    fetch: async () => ({ ok: true, json: async () => ({ success: true, data: { projects: [], logs: [] } }) }),
  };

  vm.createContext(sandbox);
  // Syntax-verify and execute inline script
  new vm.Script(scriptCode, { filename: "index.html" }).runInContext(sandbox);
  const copyTextStore = vm.runInContext("copyTextStore", sandbox);
  return { sandbox, doc, body, toastContainer, MockElement, selectionRanges, copyTextStore };
}

const results = [];
function test(name, fn) {
  results.push({ name, fn });
}

test("1. Clipboard API success copies exact matched_text (not normalized/context) and updates only clicked button", async () => {
  const { sandbox, doc, toastContainer, copyTextStore } = createMockEnvironment();
  const written = [];
  const navMock = {
    clipboard: {
      writeText: async (text) => { written.push(text); },
    },
  };
  sandbox.navigator = navMock;

  const container = doc.createElement("div");
  const exactRaw = "Lorem\n   ipsum";
  sandbox.renderFindingsPanel("proj_1", {
    status: "completed",
    results: [{
      url: "https://example.com/p1",
      page_title: "Page One",
      status: "lorem_found",
      occurrences: 2,
      findings: [
        { occurrence_index: 1, matched_text: exactRaw, normalized_text: "Lorem ipsum", context: "Before Lorem ipsum after" },
        { occurrence_index: 2, matched_text: "dolor sit amet", normalized_text: "dolor sit amet", context: "Second dolor sit amet end" },
      ],
    }],
  }, container);

  const buttons = container.querySelectorAll((el) => el.tagName === "BUTTON" && Boolean(el.dataset.copyKey));
  assert.strictEqual(buttons.length, 2);

  let bubbled = false;
  container.addEventListener("click", () => { bubbled = true; });
  let prevented = false;
  let stopped = false;

  const clickRes = await sandbox.handleCopyFindingClick(buttons[0], copyTextStore.get(buttons[0].dataset.copyKey), {
    navigator: navMock,
    document: doc,
  });
  // Also simulate DOM click event isolation
  buttons[0].dispatchEvent({
    type: "click",
    preventDefault: () => { prevented = true; },
    stopPropagation: () => { stopped = true; },
  });

  assert.strictEqual(clickRes.ok, true);
  assert.strictEqual(clickRes.method, "clipboard");
  assert.strictEqual(written[0], exactRaw);
  assert.strictEqual(prevented, true);
  assert.strictEqual(stopped, true);
  assert.strictEqual(bubbled, false);
  assert(buttons[0].classList.contains("copy-btn-ok"));
  assert(buttons[0].textContent.includes("Copied!"));
  assert(!buttons[1].classList.contains("copy-btn-ok"));
  assert(buttons[1].textContent.includes("Copy Text"));
  assert(toastContainer.children.length >= 1);

  const clickRes2 = await sandbox.handleCopyFindingClick(buttons[1], copyTextStore.get(buttons[1].dataset.copyKey), {
    navigator: navMock,
    document: doc,
  });
  assert.strictEqual(clickRes2.ok, true);
  assert.deepStrictEqual(written, [exactRaw, exactRaw, "dolor sit amet"]);
  assert(buttons[1].classList.contains("copy-btn-ok"));
  assert(buttons[1].textContent.includes("Copied!"));
});

test("2. Unicode/multibyte and HTML-like matched_text preserved literally and rendered safely without XSS", async () => {
  const { sandbox, doc, copyTextStore } = createMockEnvironment();
  const copied = [];
  const navMock = { clipboard: { writeText: async (t) => { copied.push(t); } } };

  const xssAndUnicode = '<script>alert("xss")</script> Lorem — 日本語 🚀 \'quoted\'';
  const container = doc.createElement("div");
  sandbox.renderFindingsPanel("proj_xss", {
    status: "completed",
    results: [{
      url: "https://example.com/?q=<img src=x onerror=alert(1)>",
      page_title: '<svg onload="alert(1)">Title',
      status: "lorem_found",
      occurrences: 1,
      findings: [{
        occurrence_index: 1,
        matched_text: xssAndUnicode,
        context: "Prefix " + xssAndUnicode + " Suffix",
      }],
    }],
  }, container);

  const scripts = container.querySelectorAll((el) => el.tagName === "SCRIPT" || el.tagName === "SVG" || el.tagName === "IMG");
  assert.strictEqual(scripts.length, 0, "Untrusted strings must never create HTML elements");

  const buttons = container.querySelectorAll((el) => el.tagName === "BUTTON" && Boolean(el.dataset.copyKey));
  await sandbox.handleCopyFindingClick(buttons[0], copyTextStore.get(buttons[0].dataset.copyKey), {
    navigator: navMock,
    document: doc,
  });
  assert.strictEqual(copied[0], xssAndUnicode);
});

test("3. Clipboard API failure falls back to temporary textarea and cleans up DOM/selection/focus", async () => {
  const { sandbox, doc, body, selectionRanges } = createMockEnvironment();
  const existingFocus = doc.createElement("button");
  doc.activeElement = existingFocus;
  const savedRange = { id: "saved-range" };
  selectionRanges.push(savedRange);

  const execCalls = [];
  let textareaValueDuringCopy = null;
  doc.execCommand = (cmd) => {
    execCalls.push(cmd);
    const textareas = body.querySelectorAll((el) => el.tagName === "TEXTAREA");
    assert.strictEqual(textareas.length, 1, "Temporary textarea must exist during execCommand");
    textareaValueDuringCopy = textareas[0].value;
    return true;
  };

  const failingNav = {
    clipboard: {
      writeText: async () => { throw new Error("NotAllowedError"); },
    },
  };

  const res = await sandbox.copyTextToClipboard("Lorem Ipsum Exact", { navigator: failingNav, document: doc });
  assert.strictEqual(res.ok, true);
  assert.strictEqual(res.method, "fallback");
  assert.deepStrictEqual(execCalls, ["copy"]);
  assert.strictEqual(textareaValueDuringCopy, "Lorem Ipsum Exact");
  assert.strictEqual(body.querySelectorAll((el) => el.tagName === "TEXTAREA").length, 0, "Temp textarea must be removed");
  assert.strictEqual(selectionRanges.length, 1);
  assert.strictEqual(selectionRanges[0], savedRange);
  assert.strictEqual(doc.activeElement, existingFocus);
});

test("4. Both Clipboard API and fallback failure return clear error and show error state", async () => {
  const { sandbox, doc, body, toastContainer } = createMockEnvironment();
  doc.execCommand = () => false;
  const failingNav = {
    clipboard: {
      writeText: async () => { throw new Error("Denied"); },
    },
  };

  const btn = doc.createElement("button");
  const res = await sandbox.handleCopyFindingClick(btn, "Lorem Ipsum", { navigator: failingNav, document: doc });
  assert.strictEqual(res.ok, false);
  assert.strictEqual(body.querySelectorAll((el) => el.tagName === "TEXTAREA").length, 0);
  assert(btn.classList.contains("copy-btn-err"));
  assert(btn.textContent.includes("Copy Failed"));
  assert(toastContainer.children[toastContainer.children.length - 1]._innerHTML.includes("Copy Failed"));
});

test("5. Empty or missing matched_text fails gracefully without invoking clipboard", async () => {
  const { sandbox, doc } = createMockEnvironment();
  let clipboardCalled = false;
  const navMock = { clipboard: { writeText: async () => { clipboardCalled = true; } } };

  for (const bad of ["", null, undefined]) {
    const btn = doc.createElement("button");
    const res = await sandbox.handleCopyFindingClick(btn, bad, { navigator: navMock, document: doc });
    assert.strictEqual(res.ok, false);
    assert.strictEqual(res.method, "none");
    assert(btn.classList.contains("copy-btn-err"));
  }
  assert.strictEqual(clipboardCalled, false);
});

test("6. Legacy results without findings[] render summary safely without inventing findings or copy buttons", async () => {
  const { sandbox, doc } = createMockEnvironment();
  const container = doc.createElement("div");
  sandbox.renderFindingsPanel("proj_legacy", {
    status: "completed",
    results: [{
      url: "https://www.lipsum.com/",
      status: "lorem_found",
      details: "Lorem Ipsum (28x), dolor sit amet (6x)",
      occurrences: 34,
    }],
  }, container);

  const buttons = container.querySelectorAll((el) => el.tagName === "BUTTON");
  const legacyRows = container.querySelectorAll((el) => el.getAttribute("data-legacy-result") === "true");
  assert.strictEqual(buttons.length, 0);
  assert.strictEqual(legacyRows.length, 1);
  assert(legacyRows[0].textContent.includes("Lorem Ipsum (28x)"));
});

test("7. Toast escapes HTML characters to prevent XSS", async () => {
  const { sandbox, toastContainer } = createMockEnvironment();
  sandbox.toast('<img src=x onerror=alert(1)>', '<b>bad</b>', 'error');
  const htmlOut = toastContainer.children[toastContainer.children.length - 1]._innerHTML;
  assert(!htmlOut.includes("<img src=x"), "Title must be HTML-escaped");
  assert(!htmlOut.includes("<b>bad</b>"), "Message must be HTML-escaped");
  assert(htmlOut.includes("&lt;img src=x"));
});

(async () => {
  let failed = 0;
  for (const t of results) {
    try {
      await t.fn();
      console.log(`PASS - ${t.name}`);
    } catch (err) {
      failed++;
      console.error(`FAIL - ${t.name}: ${err.stack || err.message}`);
    }
  }
  console.log(`\n${results.length} tests; ${failed} failed.`);
  process.exit(failed ? 1 : 0);
})();
