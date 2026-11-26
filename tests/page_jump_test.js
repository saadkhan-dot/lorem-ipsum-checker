/**
 * Automated tests for Phase 4, Checkpoint 3 (Page Jump Functionality) in index.html.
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
      const out = [];
      for (const c of this.children) {
        if (predicate(c)) out.push(c);
        if (typeof c.querySelectorAll === "function") {
          out.push(...c.querySelectorAll(predicate));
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

  const doc = {
    documentElement: new MockElement("html"),
    body,
    createElement: (tag) => new MockElement(tag),
    createTextNode: (t) => new MockTextNode(t),
    getElementById: (id) => {
      if (id === "toast-container") return toastContainer;
      if (id === "checkForm") return checkForm;
      return null;
    },
    querySelectorAll: () => [],
    addEventListener: () => {},
  };

  const openCalls = [];
  const win = {
    addEventListener: () => {},
    scrollTo: () => {},
    open: (url, target, features) => {
      openCalls.push({ url, target, features });
      // Real browsers return null when noopener is specified
      return null;
    },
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
    window: win,
    document: doc,
    navigator: {},
    fetch: async () => ({ ok: true, json: async () => ({ success: true, data: { projects: [], logs: [] } }) }),
  };

  vm.createContext(sandbox);
  new vm.Script(scriptCode, { filename: "index.html" }).runInContext(sandbox);
  const pageJumpStore = vm.runInContext("pageJumpStore", sandbox);
  return { sandbox, doc, win, openCalls, toastContainer, pageJumpStore };
}

const tests = [];
function test(name, fn) {
  tests.push({ name, fn });
}

test("1. Accepts http and https URLs and builds valid #:~:text= fragment URLs", () => {
  const { sandbox } = createMockEnvironment();

  const httpsRes = sandbox.buildPageJumpUrl("https://example.com:8443/about/team", "Lorem ipsum");
  assert.strictEqual(httpsRes.ok, true);
  assert.strictEqual(httpsRes.hasTextFragment, true);
  assert.strictEqual(httpsRes.url, "https://example.com:8443/about/team#:~:text=Lorem%20ipsum");

  const httpRes = sandbox.buildPageJumpUrl("http://staging.example.org/pricing", "dolor sit amet");
  assert.strictEqual(httpRes.ok, true);
  assert.strictEqual(httpRes.hasTextFragment, true);
  assert.strictEqual(httpRes.url, "http://staging.example.org/pricing#:~:text=dolor%20sit%20amet");
});

test("2. Preserves query parameters, existing hash fragments, and replaces prior :~: directives cleanly", () => {
  const { sandbox } = createMockEnvironment();

  const withQuery = sandbox.buildPageJumpUrl(
    "https://example.com/search?plan=pro&sort=asc&q=hello%20world",
    "Lorem ipsum"
  );
  assert.strictEqual(withQuery.ok, true);
  assert.strictEqual(
    withQuery.url,
    "https://example.com/search?plan=pro&sort=asc&q=hello%20world#:~:text=Lorem%20ipsum"
  );

  const withHash = sandbox.buildPageJumpUrl(
    "https://example.com/docs?v=2#section-details",
    "consectetur adipiscing"
  );
  assert.strictEqual(withHash.ok, true);
  assert.strictEqual(
    withHash.url,
    "https://example.com/docs?v=2#section-details:~:text=consectetur%20adipiscing"
  );

  const withExistingDirective = sandbox.buildPageJumpUrl(
    "https://example.com/docs#intro:~:text=old%20target",
    "magna aliqua"
  );
  assert.strictEqual(withExistingDirective.ok, true);
  assert.strictEqual(
    withExistingDirective.url,
    "https://example.com/docs#intro:~:text=magna%20aliqua"
  );
});

test("3. Rejects unsafe protocols and malformed/missing/relative URLs", () => {
  const { sandbox } = createMockEnvironment();

  const invalidInputs = [
    ["", "missing_url"],
    ["   ", "missing_url"],
    [null, "missing_url"],
    [undefined, "missing_url"],
    ["javascript:alert(1)", "unsafe_protocol"],
    ["  JAVASCRIPT:alert(document.cookie)", "unsafe_protocol"],
    ["data:text/html,<script>alert(1)</script>", "unsafe_protocol"],
    ["vbscript:msgbox(1)", "unsafe_protocol"],
    ["file:///etc/passwd", "unsafe_protocol"],
    ["ftp://example.com/file.html", "unsafe_protocol"],
    ["mailto:test@example.com", "unsafe_protocol"],
    ["blob:https://example.com/123", "unsafe_protocol"],
    ["/relative/path/page.html", "invalid_url"],
    ["not a valid url", "invalid_url"],
    ["http://", "invalid_url"],
    ["https://example.com/\ninjected", "invalid_url"],
  ];

  for (const [badUrl, expectedReason] of invalidInputs) {
    const res = sandbox.buildPageJumpUrl(badUrl, "Lorem ipsum");
    assert.strictEqual(res.ok, false, `Expected rejection for ${String(badUrl)}`);
    assert.strictEqual(res.url, null);
    assert.strictEqual(res.reason, expectedReason, `Unexpected reason for ${String(badUrl)}: ${res.reason}`);
  }
});

test("4. Properly encodes whitespace, Unicode, punctuation, hyphens, and URL-reserved characters", () => {
  const { sandbox } = createMockEnvironment();

  const whitespaceRes = sandbox.buildPageJumpUrl("https://example.com/p", "  Lorem\n\t  ipsum  ");
  assert.strictEqual(whitespaceRes.ok, true);
  assert.strictEqual(whitespaceRes.targetText, "Lorem ipsum");
  assert.strictEqual(whitespaceRes.url, "https://example.com/p#:~:text=Lorem%20ipsum");

  const specialChars = "elit, sed-do & test?a=1#h/x: café 日本語 🚀";
  const specialRes = sandbox.buildPageJumpUrl("https://example.com/p", specialChars);
  assert.strictEqual(specialRes.ok, true);
  const expectedEncoded = encodeURIComponent(specialChars).replace(/-/g, "%2D");
  assert.strictEqual(specialRes.url, "https://example.com/p#:~:text=" + expectedEncoded);
  // Ensure comma, ampersand, hyphen, and URL delimiters never remain raw inside text=
  const fragmentValue = specialRes.url.split(":~:text=")[1];
  assert(!fragmentValue.includes(","), "Comma must be percent-encoded");
  assert(!fragmentValue.includes("&"), "Ampersand must be percent-encoded");
  assert(!fragmentValue.includes("-"), "Hyphen must be percent-encoded as %2D");
  assert(!fragmentValue.includes("#"), "Hash must be percent-encoded");
  assert(!fragmentValue.includes("?"), "Question mark must be percent-encoded");
});

test("5. Missing or empty matched_text opens validated URL gracefully without #:~:text=", () => {
  const { sandbox, openCalls } = createMockEnvironment();

  for (const emptyText of ["", "   \n\t  ", null, undefined]) {
    const res = sandbox.buildPageJumpUrl("https://example.com/clean-ish?tab=2", emptyText);
    assert.strictEqual(res.ok, true);
    assert.strictEqual(res.hasTextFragment, false);
    assert.strictEqual(res.url, "https://example.com/clean-ish?tab=2");
  }

  const clickRes = sandbox.handleJumpToPageClick(null, {
    url: "https://example.com/clean-ish?tab=2",
    matchedText: "",
  });
  assert.strictEqual(clickRes.ok, true);
  assert.strictEqual(clickRes.opened, true);
  assert.strictEqual(clickRes.hasTextFragment, false);
  assert.strictEqual(openCalls.length, 1);
  assert.strictEqual(openCalls[0].url, "https://example.com/clean-ish?tab=2");
  assert.strictEqual(openCalls[0].target, "_blank");
  assert.strictEqual(openCalls[0].features, "noopener,noreferrer");
});

test("6. Render Jump to Page buttons independently with event isolation, noopener new tab, and XSS safety", () => {
  const { sandbox, doc, openCalls, toastContainer, pageJumpStore } = createMockEnvironment();
  const container = doc.createElement("div");

  let bubbled = false;
  container.addEventListener("click", () => { bubbled = true; });

  sandbox.renderFindingsPanel("proj_jump", {
    status: "completed",
    results: [
      {
        url: "https://example.com/page-a?lang=en",
        page_title: '<svg onload="alert(1)">Page A',
        status: "lorem_found",
        occurrences: 2,
        findings: [
          {
            occurrence_index: 1,
            matched_text: "Lorem ipsum",
            context: "Header Lorem ipsum text",
            url: "https://example.com/page-a?lang=en",
          },
          {
            occurrence_index: 2,
            matched_text: "dolor sit amet",
            context: "Footer dolor sit amet end",
            url: "https://example.com/page-b#pricing",
          },
        ],
      },
      {
        url: "javascript:alert(1)",
        page_title: "Unsafe Page",
        status: "lorem_found",
        occurrences: 1,
        findings: [
          {
            occurrence_index: 1,
            matched_text: "Lorem ipsum",
            context: "Unsafe link finding",
            url: "javascript:alert(1)",
          },
        ],
      },
    ],
  }, container);

  const injectedEls = container.querySelectorAll((el) => el.tagName === "SCRIPT" || el.tagName === "SVG" || el.tagName === "IMG");
  assert.strictEqual(injectedEls.length, 0, "Untrusted inputs must never create HTML elements");

  const jumpButtons = container.querySelectorAll((el) => el.tagName === "BUTTON" && Boolean(el.dataset.jumpKey));
  assert.strictEqual(jumpButtons.length, 3);

  // Verify no inline onclick attribute was attached
  for (const btn of jumpButtons) {
    assert.strictEqual(btn.getAttribute("onclick"), null);
  }

  // Click first finding Jump button
  let prev1 = false;
  let stop1 = false;
  jumpButtons[0].dispatchEvent({
    type: "click",
    preventDefault: () => { prev1 = true; },
    stopPropagation: () => { stop1 = true; },
  });
  assert.strictEqual(prev1, true);
  assert.strictEqual(stop1, true);
  assert.strictEqual(bubbled, false);
  assert.strictEqual(openCalls.length, 1);
  assert.strictEqual(openCalls[0].url, "https://example.com/page-a?lang=en#:~:text=Lorem%20ipsum");
  assert.strictEqual(openCalls[0].target, "_blank");
  assert.strictEqual(openCalls[0].features, "noopener,noreferrer");

  // Click second finding Jump button independently
  jumpButtons[1].dispatchEvent({
    type: "click",
    preventDefault: () => {},
    stopPropagation: () => {},
  });
  assert.strictEqual(openCalls.length, 2);
  assert.strictEqual(openCalls[1].url, "https://example.com/page-b#pricing:~:text=dolor%20sit%20amet");

  // Third finding has unsafe javascript: URL -> flagged disabled visually and blocked on click
  assert.strictEqual(jumpButtons[2].classList.contains("jump-btn-disabled"), true);
  assert.strictEqual(jumpButtons[2].getAttribute("aria-disabled"), "true");
  jumpButtons[2].dispatchEvent({
    type: "click",
    preventDefault: () => {},
    stopPropagation: () => {},
  });
  assert.strictEqual(openCalls.length, 2, "Unsafe URL must never call window.open");
  assert(toastContainer.children.length >= 1, "Unsafe URL click must display feedback toast");

  // Re-rendering clears stale store entries cleanly
  assert.strictEqual(pageJumpStore.size, 3);
  sandbox.renderFindingsPanel("proj_jump", { status: "completed", results: [] }, container);
  assert.strictEqual(pageJumpStore.size, 0);
});

test("7. Legacy results without findings[] retain existing rendering without fabricated Jump buttons", () => {
  const { sandbox, doc } = createMockEnvironment();
  const container = doc.createElement("div");

  sandbox.renderFindingsPanel("proj_legacy", {
    status: "completed",
    results: [{
      url: "https://example.com/legacy",
      status: "lorem_found",
      occurrences: 2,
      details: "Lorem ipsum (2x)",
    }],
  }, container);

  const jumpButtons = container.querySelectorAll((el) => el.tagName === "BUTTON" && Boolean(el.dataset.jumpKey));
  assert.strictEqual(jumpButtons.length, 0);
  const legacyRows = container.querySelectorAll((el) => el.getAttribute("data-legacy-result") === "true");
  assert.strictEqual(legacyRows.length, 1);
  assert.strictEqual(legacyRows[0].textContent, "Lorem ipsum (2x)");
});

function parseTextFragmentDirective(url) {
  const idx = url.indexOf(":~:text=");
  assert(idx >= 0, "Expected :~:text= directive in " + url);
  const raw = url.slice(idx + ":~:text=".length);
  let rest = raw;
  let prefix = null;
  let suffix = null;
  const prefixSep = rest.indexOf("-,");
  if (prefixSep >= 0) {
    prefix = decodeURIComponent(rest.slice(0, prefixSep));
    rest = rest.slice(prefixSep + 2);
  }
  const suffixSep = rest.indexOf(",-");
  if (suffixSep >= 0) {
    suffix = decodeURIComponent(rest.slice(suffixSep + 2));
    rest = rest.slice(0, suffixSep);
  }
  const text = decodeURIComponent(rest);
  return { raw, prefix, text, suffix };
}

test("8. Context-aware Text Fragments: prefix-only, suffix-only, and prefix+suffix targeting", () => {
  const { sandbox } = createMockEnvironment();

  const prefixOnly = sandbox.buildPageJumpUrl("https://example.com/p", "Lorem Ipsum", {
    contextBefore: "Introduction paragraph",
    contextAfter: "",
  });
  assert.strictEqual(prefixOnly.ok, true);
  assert.strictEqual(prefixOnly.url, "https://example.com/p#:~:text=Introduction%20paragraph-,Lorem%20Ipsum");
  assert.deepStrictEqual(parseTextFragmentDirective(prefixOnly.url), {
    raw: "Introduction%20paragraph-,Lorem%20Ipsum",
    prefix: "Introduction paragraph",
    text: "Lorem Ipsum",
    suffix: null,
  });

  const suffixOnly = sandbox.buildPageJumpUrl("https://example.com/p", "Lorem Ipsum", {
    contextBefore: "",
    contextAfter: "continues with details",
  });
  assert.strictEqual(suffixOnly.ok, true);
  assert.strictEqual(suffixOnly.url, "https://example.com/p#:~:text=Lorem%20Ipsum,-continues%20with%20details");
  assert.deepStrictEqual(parseTextFragmentDirective(suffixOnly.url), {
    raw: "Lorem%20Ipsum,-continues%20with%20details",
    prefix: null,
    text: "Lorem Ipsum",
    suffix: "continues with details",
  });

  const both = sandbox.buildPageJumpUrl("https://example.com/p", "Lorem Ipsum", {
    contextBefore: "Introduction paragraph",
    contextAfter: "continues with details",
  });
  assert.strictEqual(both.ok, true);
  assert.strictEqual(
    both.url,
    "https://example.com/p#:~:text=Introduction%20paragraph-,Lorem%20Ipsum,-continues%20with%20details"
  );
  assert.deepStrictEqual(parseTextFragmentDirective(both.url), {
    raw: "Introduction%20paragraph-,Lorem%20Ipsum,-continues%20with%20details",
    prefix: "Introduction paragraph",
    text: "Lorem Ipsum",
    suffix: "continues with details",
  });
});

test("9. Duplicate occurrences with different contexts produce distinct targeted fragments", () => {
  const { sandbox, doc, openCalls } = createMockEnvironment();
  const container = doc.createElement("div");

  sandbox.renderFindingsPanel("proj_dup", {
    status: "completed",
    results: [{
      url: "https://example.com/guide",
      page_title: "Guide",
      status: "lorem_found",
      occurrences: 2,
      findings: [
        {
          occurrence_index: 1,
          same_text_index: 1,
          matched_text: "Lorem Ipsum",
          context_before: "Introduction paragraph",
          context_after: "continues with overview",
          context: "Introduction paragraph Lorem Ipsum continues with overview",
          url: "https://example.com/guide",
        },
        {
          occurrence_index: 2,
          same_text_index: 2,
          matched_text: "Lorem Ipsum",
          context_before: "Features overview",
          context_after: "explains the service",
          context: "Features overview Lorem Ipsum explains the service",
          url: "https://example.com/guide",
        },
      ],
    }],
  }, container);

  const jumpButtons = container.querySelectorAll((el) => el.tagName === "BUTTON" && Boolean(el.dataset.jumpKey));
  assert.strictEqual(jumpButtons.length, 2);

  jumpButtons[0].dispatchEvent({ type: "click", preventDefault: () => {}, stopPropagation: () => {} });
  jumpButtons[1].dispatchEvent({ type: "click", preventDefault: () => {}, stopPropagation: () => {} });
  assert.strictEqual(openCalls.length, 2);
  assert.notStrictEqual(openCalls[0].url, openCalls[1].url);

  const p1 = parseTextFragmentDirective(openCalls[0].url);
  const p2 = parseTextFragmentDirective(openCalls[1].url);
  assert.strictEqual(p1.text, "Lorem Ipsum");
  assert.strictEqual(p2.text, "Lorem Ipsum");
  assert.strictEqual(p1.prefix, "Introduction paragraph");
  assert.strictEqual(p1.suffix, "continues with overview");
  assert.strictEqual(p2.prefix, "Features overview");
  assert.strictEqual(p2.suffix, "explains the service");
});

test("10. Context never replaces matched_text, empty/punctuation-only context falls back gracefully, and long contexts are bounded", () => {
  const { sandbox } = createMockEnvironment();

  const emptyCtx = sandbox.buildPageJumpUrl("https://example.com/p", "Lorem Ipsum", {
    contextBefore: "   ",
    contextAfter: "...",
  });
  assert.strictEqual(emptyCtx.url, "https://example.com/p#:~:text=Lorem%20Ipsum");
  assert.deepStrictEqual(parseTextFragmentDirective(emptyCtx.url), {
    raw: "Lorem%20Ipsum",
    prefix: null,
    text: "Lorem Ipsum",
    suffix: null,
  });

  const longBefore = "WordOne WordTwo WordThree WordFour WordFive WordSix";
  const longAfter = "AlphaBeta GammaDelta EpsilonZeta EtaTheta IotaKappa";
  const bounded = sandbox.buildPageJumpUrl("https://example.com/p", "Lorem Ipsum", {
    contextBefore: longBefore,
    contextAfter: longAfter,
  });
  const parsed = parseTextFragmentDirective(bounded.url);
  assert.strictEqual(parsed.text, "Lorem Ipsum");
  assert(parsed.prefix && parsed.prefix.length <= 32, "Prefix must be <= 32 chars, got " + parsed.prefix.length);
  assert(parsed.suffix && parsed.suffix.length <= 32, "Suffix must be <= 32 chars, got " + parsed.suffix.length);
  // Prefix must come from the end of context_before on a word boundary; suffix from start of context_after
  assert(longBefore.endsWith(parsed.prefix), "Prefix should end at match boundary: " + parsed.prefix);
  assert(longAfter.startsWith(parsed.suffix), "Suffix should start at match boundary: " + parsed.suffix);
  assert(!parsed.prefix.startsWith("ord"), "Prefix must not start mid-word");
  assert(!parsed.suffix.endsWith("E"), "Suffix must not end mid-word");
});

test("11. Encodes punctuation, commas, hyphens, and Unicode safely without corrupting separators", () => {
  const { sandbox } = createMockEnvironment();

  const res = sandbox.buildPageJumpUrl("https://example.com/doc?a=1#sec:~:text=old", "elit, sed-do", {
    contextBefore: "Café, pre-text:",
    contextAfter: "post-text, 日本語 🚀",
  });
  assert.strictEqual(res.ok, true);
  assert(res.url.startsWith("https://example.com/doc?a=1#sec:~:text="));
  // Only one :~:text=, one -,, and one ,- separator in the directive
  const directive = res.url.split(":~:text=")[1];
  assert.strictEqual(directive.split("-,").length, 2, "Must have exactly one -, separator");
  assert.strictEqual(directive.split(",-").length, 2, "Must have exactly one ,- separator");

  const parsed = parseTextFragmentDirective(res.url);
  assert.strictEqual(parsed.prefix, "Café, pre-text:");
  assert.strictEqual(parsed.text, "elit, sed-do");
  assert.strictEqual(parsed.suffix, "post-text, 日本語 🚀");
});

(async function run() {
  let passed = 0;
  let failed = 0;
  for (const t of tests) {
    try {
      await t.fn();
      console.log("PASS - " + t.name);
      passed++;
    } catch (err) {
      console.error("FAIL - " + t.name + ": " + (err && err.stack ? err.stack : err));
      failed++;
    }
  }
  console.log(`\n${tests.length} tests; ${failed} failed.`);
  process.exit(failed > 0 ? 1 : 0);
})();
