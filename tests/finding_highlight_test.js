/**
 * Automated tests for Phase 4, Checkpoint 4 (Text Highlighting & Fallback) in index.html.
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
      this.id = "";
      this.className = "";
      this.title = "";
    }
    set textContent(v) {
      this._text = v === null || v === undefined ? "" : String(v);
      this.children = [];
    }
    get textContent() {
      if (this.children.length === 0) return this._text;
      return this._text + this.children.map((c) => c.textContent).join("");
    }
    set innerHTML(v) { this._innerHTML = String(v); }
    get innerHTML() {
      if (this._innerHTML !== undefined && this.children.length === 0) return this._innerHTML;
      return this._text
        .replace(/&/g, "&amp;")
        .replace(/</g, "&lt;")
        .replace(/>/g, "&gt;")
        .replace(/"/g, "&quot;");
    }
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
      const fn = typeof predicate === "string" && predicate.startsWith(".")
        ? (el) => String(el.className || "").split(/\s+/).includes(predicate.slice(1)) || (el.classList && el.classList.contains(predicate.slice(1)))
        : predicate;
      const out = [];
      for (const c of this.children) {
        if (typeof fn === "function" && fn(c)) out.push(c);
        if (typeof c.querySelectorAll === "function") {
          out.push(...c.querySelectorAll(fn));
        }
      }
      return out;
    }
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

  const elementsById = {
    "toast-container": toastContainer,
    "checkForm": checkForm,
  };
  const doc = {
    documentElement: new MockElement("html"),
    body,
    createElement: (tag) => new MockElement(tag),
    createTextNode: (t) => new MockTextNode(t),
    getElementById: (id) => elementsById[id] || null,
    querySelectorAll: () => [],
    addEventListener: () => { },
  };

  const openCalls = [];
  const win = {
    addEventListener: () => { },
    scrollTo: () => { },
    open: (url, target, features) => {
      openCalls.push({ url, target, features });
      return null;
    },
  };

  const writtenClipboard = [];
  const nav = {
    clipboard: {
      writeText: async (txt) => { writtenClipboard.push(txt); },
    },
  };

  const sandbox = {
    console,
    setTimeout,
    clearTimeout,
    setInterval: () => 0,
    clearInterval: () => { },
    Map,
    Set,
    URL,
    location: { protocol: "http:", href: "http://127.0.0.1:8000/index.html" },
    localStorage: {
      _data: {},
      getItem(k) { return this._data[k] ?? null; },
      setItem(k, v) { this._data[k] = String(v); },
    },
    window: win,
    document: doc,
    navigator: nav,
    fetch: async () => ({ ok: true, json: async () => ({ success: true, data: { projects: [], logs: [] } }) }),
  };

  vm.createContext(sandbox);
  new vm.Script(scriptCode, { filename: "index.html" }).runInContext(sandbox);
  const copyTextStore = vm.runInContext("copyTextStore", sandbox);
  const pageJumpStore = vm.runInContext("pageJumpStore", sandbox);
  const findingsRenderSignatures = vm.runInContext("findingsRenderSignatures", sandbox);
  return { sandbox, doc, elementsById, openCalls, writtenClipboard, toastContainer, copyTextStore, pageJumpStore, findingsRenderSignatures };
}

const tests = [];
function test(name, fn) {
  tests.push({ name, fn });
}

test("1. Highlights exact matched_text in <mark> while keeping context_before and context_after secondary", () => {
  const { sandbox, doc } = createMockEnvironment();
  const container = doc.createElement("div");

  sandbox.renderFindingsPanel("proj_hl_1", {
    status: "completed",
    results: [{
      url: "https://example.com/pricing",
      page_title: "Pricing",
      status: "lorem_found",
      occurrences: 1,
      findings: [{
        occurrence_index: 1,
        matched_text: "Lorem Ipsum",
        normalized_text: "Lorem Ipsum",
        context_before: "Choose your plan:",
        context_after: "is placeholder copy.",
        context: "…Choose your plan: Lorem Ipsum is placeholder copy.…",
        url: "https://example.com/pricing",
      }],
    }],
  }, container);

  const marks = container.querySelectorAll((el) => el.tagName === "MARK");
  assert.strictEqual(marks.length, 1);
  assert.strictEqual(marks[0].className, "finding-mark");
  assert.strictEqual(marks[0].textContent, "Lorem Ipsum");

  const surrounding = container.querySelectorAll((el) => el.className === "finding-context-surrounding");
  assert.strictEqual(surrounding.length, 2);
  assert.strictEqual(surrounding[0].textContent, "…Choose your plan: ");
  assert.strictEqual(surrounding[1].textContent, " is placeholder copy.…");

  const ctxEls = container.querySelectorAll((el) => el.className === "finding-context");
  assert.strictEqual(ctxEls[0].textContent, "…Choose your plan: Lorem Ipsum is placeholder copy.…");
});

test("2. Uses matched_text as source of truth and preserves internal whitespace and line breaks", () => {
  const { sandbox, doc } = createMockEnvironment();
  const ctxEl = doc.createElement("div");

  const res = sandbox.renderFindingContextElement({
    matched_text: "Lorem\n   ipsum",
    normalized_text: "Lorem ipsum",
    context_before: "Hero banner:",
    context_after: "trailing text.",
    context: "Hero banner: Lorem ipsum trailing text.",
  }, ctxEl, doc);

  assert.strictEqual(res.highlighted, true);
  assert.strictEqual(res.matchedText, "Lorem\n   ipsum");

  const marks = ctxEl.querySelectorAll((el) => el.tagName === "MARK");
  assert.strictEqual(marks.length, 1);
  assert.strictEqual(marks[0].textContent, "Lorem\n   ipsum");
  assert.strictEqual(ctxEl.textContent, "Hero banner: Lorem\n   ipsum trailing text.");
});

test("3. Splits combined context accurately when context_before and context_after are absent", () => {
  const { sandbox, doc } = createMockEnvironment();
  const ctxEl = doc.createElement("div");

  const res = sandbox.renderFindingContextElement({
    matched_text: "dolor sit amet",
    context: "Heading before dolor sit amet footer after",
  }, ctxEl, doc);

  assert.strictEqual(res.highlighted, true);
  const marks = ctxEl.querySelectorAll((el) => el.tagName === "MARK");
  assert.strictEqual(marks.length, 1);
  assert.strictEqual(marks[0].textContent, "dolor sit amet");

  const surrounding = ctxEl.querySelectorAll((el) => el.className === "finding-context-surrounding");
  assert.strictEqual(surrounding.length, 2);
  assert.strictEqual(surrounding[0].textContent, "Heading before ");
  assert.strictEqual(surrounding[1].textContent, " footer after");
});

test("4. Handles Unicode, emoji, special punctuation, and HTML-like strings safely without XSS", () => {
  const { sandbox, doc } = createMockEnvironment();
  const container = doc.createElement("div");

  const maliciousMatch = '<script>alert("xss")</script> Lorem — 日本語 🚀';
  sandbox.renderFindingsPanel("proj_xss_hl", {
    status: "completed",
    results: [{
      url: "https://example.com/?x=1",
      page_title: '<img src=x onerror=alert(1)>Title',
      status: "lorem_found",
      occurrences: 1,
      findings: [{
        occurrence_index: 1,
        matched_text: maliciousMatch,
        context_before: '<svg onload="alert(1)"> & café:',
        context_after: 'end <b>tag</b> — €100',
        url: "https://example.com/?x=1",
      }],
    }],
  }, container);

  const injected = container.querySelectorAll(
    (el) => el.tagName === "SCRIPT" || el.tagName === "IMG" || el.tagName === "SVG" || el.tagName === "B"
  );
  assert.strictEqual(injected.length, 0, "Untrusted HTML strings must never become DOM elements");

  const marks = container.querySelectorAll((el) => el.tagName === "MARK");
  assert.strictEqual(marks.length, 1);
  assert.strictEqual(marks[0].textContent, maliciousMatch);
});

test("5. Missing or empty matched_text renders readable fallback without <mark> and preserves Page Jump fallback toast", () => {
  const { sandbox, doc, openCalls, toastContainer } = createMockEnvironment();
  const container = doc.createElement("div");

  sandbox.renderFindingsPanel("proj_empty_match", {
    status: "completed",
    results: [{
      url: "https://example.com/fallback-page",
      status: "lorem_found",
      occurrences: 1,
      findings: [{
        occurrence_index: 1,
        matched_text: "   ",
        context: "Surrounding section content without matched string",
        url: "https://example.com/fallback-page",
      }],
    }],
  }, container);

  const marks = container.querySelectorAll((el) => el.tagName === "MARK");
  assert.strictEqual(marks.length, 0, "Empty/whitespace matched_text must not render <mark>");

  const notes = container.querySelectorAll((el) => el.className === "finding-fallback-note");
  assert.strictEqual(notes.length, 1);

  const jumpBtns = container.querySelectorAll((el) => el.tagName === "BUTTON" && Boolean(el.dataset.jumpKey));
  assert.strictEqual(jumpBtns.length, 1);
  jumpBtns[0].dispatchEvent({ type: "click", preventDefault: () => { }, stopPropagation: () => { } });
  assert.strictEqual(openCalls.length, 1);
  assert.strictEqual(openCalls[0].url, "https://example.com/fallback-page");
  assert(toastContainer.children.length >= 1, "Fallback navigation without matched text should inform the user");
});

test("6. Unsafe destination URL keeps finding readable and copyable while blocking jump and explaining fallback", async () => {
  const { sandbox, doc, openCalls, writtenClipboard, toastContainer } = createMockEnvironment();
  const container = doc.createElement("div");

  sandbox.renderFindingsPanel("proj_unsafe_jump", {
    status: "completed",
    results: [{
      url: "javascript:alert(1)",
      status: "lorem_found",
      occurrences: 1,
      findings: [{
        occurrence_index: 1,
        matched_text: "Lorem ipsum",
        context_before: "Lead",
        context_after: "tail",
        url: "javascript:alert(1)",
      }],
    }],
  }, container);

  const marks = container.querySelectorAll((el) => el.tagName === "MARK");
  assert.strictEqual(marks.length, 1);
  assert.strictEqual(marks[0].textContent, "Lorem ipsum");

  const notes = container.querySelectorAll((el) => el.className === "finding-fallback-note");
  assert.strictEqual(notes.length, 1);

  const copyBtns = container.querySelectorAll((el) => el.tagName === "BUTTON" && Boolean(el.dataset.copyKey));
  const jumpBtns = container.querySelectorAll((el) => el.tagName === "BUTTON" && Boolean(el.dataset.jumpKey));
  assert.strictEqual(copyBtns.length, 1);
  assert.strictEqual(jumpBtns.length, 1);
  assert(jumpBtns[0].classList.contains("jump-btn-disabled"));

  jumpBtns[0].dispatchEvent({ type: "click", preventDefault: () => { }, stopPropagation: () => { } });
  assert.strictEqual(openCalls.length, 0);
  assert(toastContainer.children.length >= 1);

  copyBtns[0].dispatchEvent({ type: "click", preventDefault: () => { }, stopPropagation: () => { } });
  await new Promise((r) => setTimeout(r, 0));
  assert.strictEqual(writtenClipboard[0], "Lorem ipsum");
});

test("7. Legacy results retain plain summary rendering without <mark>, Copy Text, or Jump to Page buttons", () => {
  const { sandbox, doc } = createMockEnvironment();
  const container = doc.createElement("div");

  sandbox.renderFindingsPanel("proj_legacy", {
    status: "completed",
    results: [{
      url: "https://example.com/legacy",
      status: "lorem_found",
      occurrences: 3,
      details: "Lorem ipsum (3x)",
    }],
  }, container);

  assert.strictEqual(container.querySelectorAll((el) => el.tagName === "MARK").length, 0);
  assert.strictEqual(container.querySelectorAll((el) => el.tagName === "BUTTON").length, 0);
  const legacyRows = container.querySelectorAll((el) => el.getAttribute("data-legacy-result") === "true");
  assert.strictEqual(legacyRows.length, 1);
  assert.strictEqual(legacyRows[0].textContent, "Lorem ipsum (3x)");
});

test("8. Independent Copy Text and Page Jump buttons continue operating independently per finding", async () => {
  const { sandbox, doc, openCalls, writtenClipboard } = createMockEnvironment();
  const container = doc.createElement("div");
  let parentClicks = 0;
  container.addEventListener("click", () => { parentClicks++; });

  sandbox.renderFindingsPanel("proj_multi", {
    status: "completed",
    results: [{
      url: "https://example.com/multi",
      status: "lorem_found",
      occurrences: 2,
      findings: [
        { occurrence_index: 1, matched_text: "Lorem ipsum", context_before: "One", context_after: "two", url: "https://example.com/multi" },
        { occurrence_index: 2, matched_text: "dolor sit amet", context_before: "Three", context_after: "four", url: "https://example.com/multi" },
      ],
    }],
  }, container);

  const marks = container.querySelectorAll((el) => el.tagName === "MARK");
  assert.strictEqual(marks.length, 2);
  assert.strictEqual(marks[0].textContent, "Lorem ipsum");
  assert.strictEqual(marks[1].textContent, "dolor sit amet");

  const copyBtns = container.querySelectorAll((el) => el.tagName === "BUTTON" && Boolean(el.dataset.copyKey));
  const jumpBtns = container.querySelectorAll((el) => el.tagName === "BUTTON" && Boolean(el.dataset.jumpKey));

  copyBtns[1].dispatchEvent({ type: "click", preventDefault: () => { }, stopPropagation: () => { } });
  await new Promise((r) => setTimeout(r, 0));
  assert.deepStrictEqual(writtenClipboard, ["dolor sit amet"]);
  assert(copyBtns[1].classList.contains("copy-btn-ok"));
  assert(!copyBtns[0].classList.contains("copy-btn-ok"));

  jumpBtns[0].dispatchEvent({ type: "click", preventDefault: () => { }, stopPropagation: () => { } });
  assert.strictEqual(openCalls.length, 1);
  // Updated for Checkpoint 7: context_before ("One") and context_after ("two") are included in the Text Fragment.
  assert.strictEqual(openCalls[0].url, "https://example.com/multi#:~:text=One-,Lorem%20ipsum,-two");
  assert.strictEqual(parentClicks, 0);
});

test("9. Active-scan polling preserves unchanged panel state, updates on changes, cleans up on toggle close, and defines mobile wrap CSS", async () => {
  const { sandbox, doc, elementsById, copyTextStore, pageJumpStore, findingsRenderSignatures } = createMockEnvironment();
  const panelEl = doc.createElement("div");
  panelEl.style.display = "none";
  const btnEl = doc.createElement("button");
  const containerEl = doc.createElement("div");
  elementsById["findingspanel-p_poll"] = panelEl;
  elementsById["findbtn-p_poll"] = btnEl;
  elementsById["findings-p_poll"] = containerEl;

  let currentProject = {
    id: "p_poll",
    status: "checking",
    results: [{
      url: "https://example.com/1",
      status: "lorem_found",
      occurrences: 1,
      findings: [{ id: "f1", occurrence_index: 1, matched_text: "Lorem ipsum", context_before: "A", context_after: "B", url: "https://example.com/1" }],
    }],
  };
  sandbox.fetch = async () => ({
    ok: true,
    json: async () => ({ success: true, data: { project: currentProject } }),
  });

  // Open panel via toggleFindings
  sandbox.toggleFindings("p_poll");
  await new Promise((r) => setTimeout(r, 0));

  const firstCopyBtn = containerEl.querySelectorAll((el) => el.tagName === "BUTTON" && Boolean(el.dataset.copyKey))[0];
  assert(firstCopyBtn, "Expected copy button after opening findings");
  firstCopyBtn.classList.add("copy-btn-ok");

  // Re-poll with identical payload: must NOT wipe DOM / active button state
  await sandbox.loadFindings("p_poll");
  const sameBtn = containerEl.querySelectorAll((el) => el.tagName === "BUTTON" && Boolean(el.dataset.copyKey))[0];
  assert.strictEqual(sameBtn, firstCopyBtn);
  assert(sameBtn.classList.contains("copy-btn-ok"), "Unchanged poll must preserve active feedback state");

  // Re-poll when a second finding arrives: MUST update rendered DOM
  currentProject = {
    id: "p_poll",
    status: "completed",
    results: [{
      url: "https://example.com/1",
      status: "lorem_found",
      occurrences: 2,
      findings: [
        { id: "f1", occurrence_index: 1, matched_text: "Lorem ipsum", context_before: "A", context_after: "B", url: "https://example.com/1" },
        { id: "f2", occurrence_index: 2, matched_text: "dolor sit amet", context_before: "C", context_after: "D", url: "https://example.com/1" },
      ],
    }],
  };
  await sandbox.loadFindings("p_poll");
  assert.strictEqual(containerEl.querySelectorAll((el) => el.tagName === "MARK").length, 2);

  // Closing via toggleFindings cleans up per-project stores
  assert.strictEqual(copyTextStore.size, 2);
  assert.strictEqual(pageJumpStore.size, 2);
  assert.strictEqual(findingsRenderSignatures.size, 1);
  sandbox.toggleFindings("p_poll");
  assert.strictEqual(copyTextStore.size, 0);
  assert.strictEqual(pageJumpStore.size, 0);
  assert.strictEqual(findingsRenderSignatures.size, 0);

  // Verify responsive wrap rules exist in index.html CSS
  assert(html.includes("overflow-wrap: anywhere;"));
  assert(html.includes(".finding-item { flex-direction: column; align-items: stretch; }"));
});

(async function run() {
  let failed = 0;
  for (const t of tests) {
    try {
      await t.fn();
      console.log("PASS - " + t.name);
    } catch (err) {
      console.error("FAIL - " + t.name + ": " + (err && err.stack ? err.stack : err));
      failed++;
    }
  }
  console.log(`\n${tests.length} tests; ${failed} failed.`);
  process.exit(failed > 0 ? 1 : 0);
})();
