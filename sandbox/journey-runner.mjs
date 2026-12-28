// Runs one web journey, written by a user, in the headless Chromium of the
// browser service (Playwright's WebSocket server). Started by
// App\Journey\JourneyRunner with Node's permission model, an empty environment
// and a time limit.
//
// Two modes:
// - "script": the user's JavaScript runs inside QuickJS compiled to WebAssembly
//   (asyncify build). It gets no network, file system, process, timer or module
//   loader: only the frozen `page` object below, whose calls are relayed to the
//   browser one at a time, and a memory limit, a stack limit and a deadline.
// - "agent": no user code. The runner describes the page, then waits on stdin
//   for the next action chosen by the AI (App\Journey\JourneyAgent), from a
//   closed list, until the server sends "end".
//
// Input on stdin, one JSON object per line:
//   first line: {mode, browserUrl, startUrl, script, cookies: {name: value}, headers: {name: value},
//                variables: {name: value}, secrets: [value], timeoutMs, actionTimeoutMs, memoryBytes, maxSteps,
//                storageState, exportStorage, extract: [{name, from: "text"|"value"|"attr"|"url", path}]}
//                blockedUrls: [{kind, value}], the addresses the page may not open nor load (blocked-urls.mjs)
//                heal: number of repairs allowed (script mode, see below)
//   then, in agent mode, one action per line: {action, id, value, key, url, direction, note} or {action: "end"}
// Output on stdout, one JSON event per line:
//   {type: "step", index, action, target, value, note, passed, error, url, title, screenshot,
//    selector, input, healed}
//   {type: "observe", url, title, text, elements: [{id, tag, ...}], heal}   (agent mode, or a repair)
// In agent mode, each step also gives a stable selector of the element acted on (`selector`, never the
// numbers of the page) and what the AI typed, chose, pressed or visited (`input`, before its {{variables}}
// are substituted): App\Journey\JourneyScriptConverter turns a passed test into code with them.
// Self-repair: in script mode with `heal` > 0, an action on an element that fails sends an "observe" event
// with `heal: {action, selector, error}`; the server answers with an action of the AI on an element of the
// page, which is then done in its place with the script's own value (step marked `healed`), or "end".
//   {type: "end", status: "passed"|"failed"|"error", error, storage, values: {name: value}}
// The values (read on the last page as `extract` asks, or handed on by the script's keep(name, value))
// go to the next steps of a scenario, in memory only: like the session, they are not masked.
import { createInterface } from 'node:readline';
import { newQuickJSAsyncWASMModuleFromVariant, shouldInterruptAfterDeadline } from 'quickjs-emscripten-core';
import variant from '@jitl/quickjs-wasmfile-release-asyncify';
import { chromium } from 'playwright-core';
import { isBlocked } from './blocked-urls.mjs';

const MAX_TEXT = 300;
const MAX_STACK_BYTES = 512 * 1024;
const MAX_WAIT_MS = 10000;
const MAX_PAGE_TEXT = 6000;
const MAX_ELEMENTS = 120;
const VIEWPORT = { width: 1280, height: 720 };
/** The values a journey hands on to the next steps of its scenario: how many, and how long each. */
const MAX_KEPT = 10;
const MAX_VALUE = 4096;
/** Actions on an element that the AI may repair, in script mode. */
const HEALABLE = ['click', 'fill', 'press', 'select', 'check', 'uncheck', 'hover', 'waitFor'];
/** Failures that another element would not fix. */
const NOT_HEALABLE = /^(too_many_steps|navigation_refused|url_blocked|unknown_variable|unknown_action|timeout)/;
/** Actions that change the page: each one is a step, with a screenshot. */
const STEP_ACTIONS = ['goto', 'click', 'fill', 'press', 'select', 'check', 'uncheck', 'hover', 'waitFor', 'wait', 'scroll', 'back'];

const PRELUDE = `
"use strict";
const __host = globalThis.__action;
const __call = (action, args) => {
  const result = JSON.parse(__host(JSON.stringify({ action, args })));
  if (result.error !== undefined) {
    throw new Error(result.error);
  }
  return result.value;
};
delete globalThis.__action;
const page = Object.freeze({
  goto: (url) => __call("goto", [String(url)]),
  click: (selector) => __call("click", [String(selector)]),
  fill: (selector, value) => __call("fill", [String(selector), String(value)]),
  press: (selector, key) => __call("press", [String(selector), String(key)]),
  select: (selector, value) => __call("select", [String(selector), String(value)]),
  check: (selector) => __call("check", [String(selector)]),
  uncheck: (selector) => __call("uncheck", [String(selector)]),
  hover: (selector) => __call("hover", [String(selector)]),
  waitFor: (selector) => __call("waitFor", [String(selector)]),
  wait: (ms) => __call("wait", [Number(ms)]),
  scroll: (direction) => __call("scroll", [direction === "up" ? "up" : "down"]),
  back: () => __call("back", []),
  text: (selector) => __call("text", [String(selector)]),
  value: (selector) => __call("value", [String(selector)]),
  attr: (selector, name) => __call("attr", [String(selector), String(name)]),
  exists: (selector) => __call("exists", [String(selector)]),
  count: (selector) => __call("count", [String(selector)]),
  url: () => __call("url", []),
  title: () => __call("title", []),
});
const keep = (name, value) => __call("keep", [String(name), String(value)]);
const step = (label) => __call("step", [String(label)]);
const assert = (condition, message) => {
  if (!condition) {
    throw new Error(message === undefined ? "assert() failed" : String(message));
  }
};
const expectText = (selector, expected) => {
  const text = page.text(selector);
  if (!text.includes(String(expected))) {
    throw new Error("expectText(" + JSON.stringify(String(selector)) + ", " + JSON.stringify(String(expected)) + "): " + JSON.stringify(text.slice(0, 120)));
  }
};
const console = Object.freeze({ log() {}, info() {}, warn() {}, error() {}, debug() {} });
`;

// Variables of the source's environment, {{name}} in the values typed, chosen or visited, and the
// secret ones among them: never written back, whatever the page or the user's code shows.
let VARIABLES = {};
let SECRETS = [];
const VARIABLE = /\{\{\s*([A-Za-z_][A-Za-z0-9_.-]{0,63})\s*\}\}/g;
const expand = (text) => String(text).replace(VARIABLE, (all, name) => {
  if (!Object.hasOwn(VARIABLES, name)) {
    throw new Error(`unknown_variable: ${name}`);
  }

  return VARIABLES[name];
});
const mask = (value) => {
  if (typeof value === 'string') {
    return SECRETS.reduce((text, secret) => text.split(secret).join('••••••'), value);
  }
  if (Array.isArray(value)) {
    return value.map(mask);
  }
  if (value !== null && typeof value === 'object') {
    return Object.fromEntries(Object.entries(value).map(([key, item]) => [key, mask(item)]));
  }

  return value;
};

const emit = (event) => {
  // The screenshot is an image, and the session goes on to the next step of a scenario as it is.
  const { screenshot, storage, values, ...rest } = event;
  const masked = mask(rest);
  if (values !== undefined) {
    masked.values = values;
  }
  if (screenshot !== undefined) {
    masked.screenshot = screenshot;
  }
  if (storage !== undefined) {
    masked.storage = storage;
  }
  process.stdout.write(`${JSON.stringify(masked)}\n`);
};

const shorten = (text, max = MAX_TEXT) => {
  const value = String(text ?? '').trim();

  return value.length > max ? `${value.slice(0, max - 1)}…` : value;
};

/** Playwright's messages hold a call log after the first line: the first line is enough. */
const errorMessage = (error) => shorten(String(error?.message ?? error).split('\n')[0].replace(/^\w+\.\w+: /, ''));

const lines = createInterface({ input: process.stdin, crlfDelay: Infinity })[Symbol.asyncIterator]();
const nextLine = async () => {
  const { value, done } = await lines.next();

  return done ? null : JSON.parse(value);
};

class Journey {
  constructor(page, config) {
    this.page = page;
    this.config = config;
    this.index = 0;
    /** Whether the last failure is already a step. */
    this.recorded = false;
    /** The values handed on by keep(), by name. */
    this.kept = {};
    /** Repairs left, see heal(). */
    this.heals = Math.max(0, Number(config.heal) || 0);
    /** Whether the page went to a blocked address: the journey ends there, even if its code catches the error. */
    this.blocked = false;
  }

  /** The values the scenario asks for, read on the page as it is now, then those kept. */
  async extract(extractions) {
    if (this.blocked) {
      return {};
    }
    const values = {};
    for (const { name, from, path } of Array.isArray(extractions) ? extractions : []) {
      try {
        let value = null;
        if (from === 'url') {
          value = this.page.url();
        } else {
          const at = String(path).lastIndexOf('@');
          const selector = from === 'attr' ? String(path).slice(0, at) : String(path);
          // An element missing is not waited for: the journey has ended.
          if ((await this.page.locator(selector).count()) > 0) {
            value = await this.read(from, from === 'attr' ? [selector, String(path).slice(at + 1)] : [selector]);
          }
        }
        if (value !== null && value !== undefined) {
          values[String(name)] = String(value).slice(0, MAX_VALUE);
        }
      } catch {
        // Missing: the scenario reports it.
      }
    }

    return { ...this.kept, ...values };
  }

  /** Same origin as the source or another web page: no file, data or browser URL. */
  resolve(url) {
    let target;
    try {
      target = new URL(url, this.page.url() === 'about:blank' ? this.config.startUrl : this.page.url());
    } catch {
      throw new Error('navigation_refused');
    }
    if (!['http:', 'https:'].includes(target.protocol)) {
      throw new Error('navigation_refused');
    }
    if (isBlocked(this.config.blockedUrls, target.href)) {
      this.blocked = true;
      throw new Error('url_blocked');
    }

    return target.href;
  }

  locator(selector) {
    return this.page.locator(selector).first();
  }

  /** Values typed in a password field are not recorded. */
  async shownValue(locator, value) {
    try {
      return (await locator.getAttribute('type', { timeout: 1000 })) === 'password' ? '••••••' : shorten(value, 120);
    } catch {
      return shorten(value, 120);
    }
  }

  async screenshot() {
    if (this.blocked) {
      return null;
    }
    try {
      return (await this.page.screenshot({ type: 'jpeg', quality: 55, timeout: 5000 })).toString('base64');
    } catch {
      return null;
    }
  }

  async step(action, target, value, passed, error, note = null, extra = {}) {
    this.index += 1;
    emit({
      ...extra,
      type: 'step',
      index: this.index,
      action,
      target: target === null ? null : shorten(target, 200),
      value,
      note: note === null ? null : shorten(note),
      passed,
      error,
      url: shorten(this.page.url(), 500),
      title: this.blocked ? '' : shorten(await this.page.title().catch(() => ''), 200),
      screenshot: action === 'step' ? null : await this.screenshot(),
    });
  }

  refuseBlocked() {
    if (this.blocked) {
      throw new Error('url_blocked');
    }
  }

  /** Runs one action; the value of a reading action is returned. */
  async perform(action, args) {
    this.refuseBlocked();
    try {
      return await this.act(action, args);
    } finally {
      // Rather than the browser's own error, or the success of a click that left for a blocked address.
      this.refuseBlocked();
    }
  }

  async act(action, args) {
    const timeout = this.config.actionTimeoutMs;
    const [selector, second] = args;
    switch (action) {
      case 'goto':
        await this.page.goto(this.resolve(expand(selector)), { timeout: timeout * 2, waitUntil: 'load' });
        return [selector, null];
      case 'click':
        await this.locator(selector).click({ timeout });
        return [selector, null];
      case 'fill': {
        const locator = this.locator(selector);
        await locator.fill(expand(second), { timeout });
        // As written: {{password}} rather than its value.
        return [selector, await this.shownValue(locator, second)];
      }
      case 'press':
        await this.locator(selector).press(expand(second), { timeout });
        return [selector, shorten(second, 40)];
      case 'select':
        await this.locator(selector).selectOption(expand(second), { timeout });
        return [selector, shorten(second, 120)];
      case 'check':
        await this.locator(selector).check({ timeout });
        return [selector, null];
      case 'uncheck':
        await this.locator(selector).uncheck({ timeout });
        return [selector, null];
      case 'hover':
        await this.locator(selector).hover({ timeout });
        return [selector, null];
      case 'waitFor':
        await this.locator(selector).waitFor({ state: 'visible', timeout: timeout * 2 });
        return [selector, null];
      case 'wait': {
        const ms = Math.max(0, Math.min(MAX_WAIT_MS, Number(selector) || 0));
        await this.page.waitForTimeout(ms);
        return [null, String(ms)];
      }
      case 'scroll':
        await this.page.mouse.wheel(0, selector === 'up' ? -VIEWPORT.height : VIEWPORT.height);
        await this.page.waitForTimeout(300);
        return [selector === 'up' ? 'up' : 'down', null];
      case 'back':
        await this.page.goBack({ timeout: timeout * 2, waitUntil: 'load' });
        return [null, null];
      default:
        throw new Error(`unknown_action: ${action}`);
    }
  }

  async read(action, args) {
    this.refuseBlocked();
    const timeout = this.config.actionTimeoutMs;
    const [selector, name] = args;
    switch (action) {
      case 'text':
        return (await this.locator(selector).innerText({ timeout })).trim();
      case 'value':
        return await this.locator(selector).inputValue({ timeout });
      case 'attr':
        return await this.locator(selector).getAttribute(name, { timeout });
      case 'exists':
        return (await this.page.locator(selector).count()) > 0;
      case 'count':
        return await this.page.locator(selector).count();
      case 'url':
        return this.page.url();
      case 'title':
        return await this.page.title();
      default:
        throw new Error(`unknown_action: ${action}`);
    }
  }

  checkSteps() {
    if (this.index >= this.config.maxSteps) {
      throw new Error('too_many_steps');
    }
  }

  /** One call of the user's code: a step, a marker or a reading. */
  async call(action, args) {
    if (action === 'keep') {
      const name = String(args[0] ?? '');
      if (!/^[A-Za-z_][A-Za-z0-9_-]{0,23}$/.test(name)) {
        throw new Error(`invalid_value_name: ${shorten(name, 40)}`);
      }
      if (Object.keys(this.kept).length >= MAX_KEPT && !Object.hasOwn(this.kept, name)) {
        throw new Error('too_many_values');
      }
      this.kept[name] = String(args[1] ?? '').slice(0, MAX_VALUE);

      return null;
    }
    if (action === 'step') {
      this.checkSteps();
      await this.step('step', String(args[0] ?? ''), null, true, null);

      return null;
    }
    if (!STEP_ACTIONS.includes(action)) {
      return await this.read(action, args);
    }
    this.checkSteps();
    let target;
    let value;
    try {
      [target, value] = await this.perform(action, args);
    } catch (error) {
      if (await this.heal(action, args, error)) {
        this.recorded = false;

        return null;
      }
      // Recorded here, with the page as it is: the script stops on it unless it catches it.
      await this.step(action, action === 'wait' ? null : args[0] ?? null, null, false, errorMessage(error));
      this.recorded = true;
      throw error;
    }
    this.recorded = false;
    await this.step(action, target, value, true, null);

    return null;
  }

  /**
   * Asks the AI for the element to use in place of the one the script named, when the action failed on it:
   * done with the script's own value, then recorded as repaired. False when it cannot be repaired.
   */
  async heal(action, args, error) {
    const message = errorMessage(error);
    if (this.heals <= 0 || !HEALABLE.includes(action) || NOT_HEALABLE.test(message)) {
      return false;
    }
    this.heals -= 1;
    const selector = String(args[0] ?? '');
    await this.observe({ heal: { action, selector: shorten(selector, 200), error: message } });
    const command = await nextLine();
    const id = Number.isInteger(command?.id) ? command.id : null;
    if (command === null || command.action === 'end' || id === null) {
      return false;
    }
    const replacement = `[data-cs-id="${id}"]`;
    const stable = await this.stableSelector(id);
    try {
      // The script's value, never the AI's: only the element changes.
      const [, value] = await this.perform(action, [replacement, ...args.slice(1)]);
      await this.step(action, command.label ? shorten(command.label, 80) : stable, value, true, null,
        typeof command.note === 'string' ? command.note : null, { selector: stable, healed: shorten(selector, 200) });

      return true;
    } catch {
      return false;
    }
  }

  /**
   * A selector of the element numbered `id` that still finds it on a later visit, unlike the number:
   * a test id, an id, a name, a label or its text when one alone matches, else its path from the nearest
   * ancestor with an id. Null when the element is gone.
   */
  async stableSelector(id) {
    try {
      return await this.page.evaluate((number) => {
        const element = document.querySelector(`[data-cs-id="${number}"]`);
        if (element === null) {
          return null;
        }
        const unique = (selector) => {
          try {
            return document.querySelectorAll(selector).length === 1;
          } catch {
            return false;
          }
        };
        const quote = (value) => JSON.stringify(String(value));
        const tag = element.tagName.toLowerCase();
        // Generated ids (long numbers, hashes) change from one visit to the next.
        const stableValue = (value) => typeof value === 'string' && value !== '' && value.length <= 80
          && !/\d{4,}|[0-9a-f]{8,}|^:r|^ember|^react|^mui-/i.test(value);
        for (const name of ['data-testid', 'data-test', 'data-cy', 'data-qa']) {
          const value = element.getAttribute(name);
          if (stableValue(value) && unique(`[${name}=${quote(value)}]`)) {
            return `[${name}=${quote(value)}]`;
          }
        }
        if (stableValue(element.id) && unique(`#${CSS.escape(element.id)}`)) {
          return `#${CSS.escape(element.id)}`;
        }
        for (const name of ['name', 'aria-label', 'placeholder', 'title', 'href', 'value']) {
          const value = element.getAttribute(name);
          if (stableValue(value) && !(name === 'value' && tag !== 'input' && tag !== 'button') && unique(`${tag}[${name}=${quote(value)}]`)) {
            return `${tag}[${name}=${quote(value)}]`;
          }
        }
        const text = String(element.innerText ?? '').replace(/\s+/g, ' ').trim();
        if (text !== '' && text.length <= 60) {
          const same = [...document.querySelectorAll(tag)].filter((other) => String(other.innerText ?? '').replace(/\s+/g, ' ').trim() === text);
          if (same.length === 1) {
            // Playwright's exact text match.
            return `${tag}:text-is(${quote(text)})`;
          }
        }
        const steps = [];
        for (let node = element; node !== null && node !== document.documentElement; node = node.parentElement) {
          if (node !== element && stableValue(node.id) && unique(`#${CSS.escape(node.id)}`)) {
            steps.unshift(`#${CSS.escape(node.id)}`);
            break;
          }
          const name = node.tagName.toLowerCase();
          const siblings = node.parentElement === null ? [] : [...node.parentElement.children].filter((other) => other.tagName === node.tagName);
          steps.unshift(siblings.length > 1 ? `${name}:nth-of-type(${siblings.indexOf(node) + 1})` : name);
        }

        return steps.join(' > ');
      }, id);
    } catch {
      return null;
    }
  }

  /** The page as the AI sees it: visible text and numbered interactive elements. */
  async observe(extra = {}) {
    const state = await this.page.evaluate(({ maxElements, maxText }) => {
      const visible = (element) => {
        const box = element.getBoundingClientRect();
        const style = window.getComputedStyle(element);

        return box.width > 0 && box.height > 0 && style.visibility !== 'hidden' && style.display !== 'none';
      };
      const clip = (text, max) => {
        const value = String(text ?? '').replace(/\s+/g, ' ').trim();

        return value === '' ? undefined : value.slice(0, max);
      };
      document.querySelectorAll('[data-cs-id]').forEach((element) => element.removeAttribute('data-cs-id'));
      const selector = 'a[href], button, input:not([type=hidden]), select, textarea, summary, [contenteditable="true"],'
        + ' [role=button], [role=link], [role=checkbox], [role=radio], [role=tab], [role=menuitem], [role=option], [role=switch]';
      const elements = [...document.querySelectorAll(selector)].filter(visible).slice(0, maxElements).map((element, index) => {
        element.setAttribute('data-cs-id', String(index + 1));
        const tag = element.tagName.toLowerCase();
        const type = element.getAttribute('type') ?? undefined;
        const item = {
          id: index + 1,
          tag,
          type,
          role: element.getAttribute('role') ?? undefined,
          text: clip(element.innerText, 80),
          label: clip(element.labels?.[0]?.innerText ?? element.getAttribute('aria-label') ?? element.getAttribute('placeholder') ?? element.getAttribute('title') ?? element.getAttribute('name'), 80),
          href: tag === 'a' ? clip(element.getAttribute('href'), 160) : undefined,
        };
        if ((tag === 'input' || tag === 'textarea') && type !== 'password' && element.value) {
          item.value = clip(element.value, 60);
        }
        if (type === 'checkbox' || type === 'radio') {
          item.checked = element.checked;
        }
        if (tag === 'select') {
          item.options = [...element.options].slice(0, 20).map((option) => clip(option.text, 40)).filter(Boolean);
          item.value = clip(element.selectedOptions[0]?.text, 40);
        }
        if (element.disabled) {
          item.disabled = true;
        }

        return item;
      });

      return { text: String(document.body?.innerText ?? '').replace(/[ \t]+/g, ' ').replace(/\n{3,}/g, '\n\n').trim().slice(0, maxText), elements };
    }, { maxElements: MAX_ELEMENTS, maxText: MAX_PAGE_TEXT });

    emit({ type: 'observe', url: this.page.url(), title: await this.page.title().catch(() => ''), ...state, ...extra });
  }
}

/** The user's script, in QuickJS: every page call waits for the browser. */
const runScript = async (journey, config, deadline) => {
  const QuickJS = await newQuickJSAsyncWASMModuleFromVariant(variant);
  const runtime = QuickJS.newRuntime();
  runtime.setMemoryLimit(config.memoryBytes);
  runtime.setMaxStackSize(MAX_STACK_BYTES);
  runtime.setInterruptHandler(shouldInterruptAfterDeadline(deadline));
  const vm = runtime.newContext();
  try {
    const action = vm.newAsyncifiedFunction('__action', async (handle) => {
      let request;
      try {
        request = JSON.parse(vm.getString(handle));
      } catch {
        return vm.newString(JSON.stringify({ error: 'invalid call' }));
      }
      try {
        const value = await journey.call(String(request.action), Array.isArray(request.args) ? request.args : []);

        return vm.newString(JSON.stringify({ value: value ?? null }));
      } catch (error) {
        return vm.newString(JSON.stringify({ error: errorMessage(error) }));
      }
    });
    vm.setProp(vm.global, '__action', action);
    action.dispose();

    const source = `${PRELUDE}
(function (page, step, assert, expectText, console, keep) {
"use strict";
${config.script}
}).call(undefined, page, step, assert, expectText, console, keep);`;
    const result = await vm.evalCodeAsync(source, 'journey.js', { type: 'global', strict: true });
    if (result.error) {
      const error = vm.dump(result.error);
      result.error.dispose();
      const message = typeof error === 'object' && error !== null ? (error.message ?? error.name ?? String(error)) : String(error);

      return /interrupted/i.test(message) ? 'timeout' : shorten(message);
    }
    result.value.dispose();

    return null;
  } finally {
    try {
      vm.dispose();
      runtime.dispose();
    } catch {
      // A runtime that ran out of memory may not free cleanly; the process ends anyway.
    }
  }
};

/** The AI's actions, one per line on stdin, until "end". */
const runAgent = async (journey) => {
  for (;;) {
    await journey.observe();
    const command = await nextLine();
    if (command === null || command.action === 'end') {
      return;
    }
    const note = typeof command.note === 'string' ? command.note : null;
    const id = Number.isInteger(command.id) ? command.id : null;
    const selector = id === null ? null : `[data-cs-id="${id}"]`;
    const args = {
      goto: [String(command.url ?? '')],
      scroll: [command.direction === 'up' ? 'up' : 'down'],
      wait: [Number(command.ms ?? 1000)],
      back: [],
      press: [selector ?? 'body', String(command.key ?? 'Enter')],
      fill: [selector, String(command.value ?? '')],
      select: [selector, String(command.value ?? '')],
    }[command.action] ?? [selector];
    const label = command.label ? shorten(command.label, 80) : null;
    // Read before acting: a click may leave the page. What the AI typed is kept with its {{variables}}.
    const extra = {
      selector: id === null ? null : await journey.stableSelector(id),
      input: { goto: command.url, fill: command.value, select: command.value, press: command.key, scroll: command.direction, wait: command.ms }[command.action] ?? null,
    };
    if (extra.input !== null && extra.input !== undefined) {
      extra.input = String(extra.input).slice(0, 1000);
    }
    try {
      journey.checkSteps();
      if (!STEP_ACTIONS.includes(command.action) || (args[0] === null && !['back'].includes(command.action))) {
        throw new Error(`unknown_action: ${command.action}`);
      }
      const [target, value] = await journey.perform(command.action, args);
      await journey.step(command.action, label ?? target, value, true, null, note, extra);
    } catch (error) {
      const message = errorMessage(error);
      if (message === 'too_many_steps') {
        throw error;
      }
      if (message === 'url_blocked') {
        await journey.step(command.action, label ?? args[0] ?? null, null, false, message, note);
        throw error;
      }
      // The AI sees the failure on the next turn and may try something else.
      await journey.step(command.action, label ?? args[0] ?? null, null, false, message, note);
    }
  }
};

/** The size of the session a journey hands on to the next step of its scenario. */
const MAX_STORAGE_BYTES = 1024 * 1024;

const isStorageState = (value) => value !== null && typeof value === 'object'
  && Array.isArray(value.cookies) && Array.isArray(value.origins);

const main = async () => {
  const config = await nextLine();
  VARIABLES = config.variables && typeof config.variables === 'object' ? config.variables : {};
  // The longest first, so that a secret containing another is masked whole.
  SECRETS = (Array.isArray(config.secrets) ? config.secrets : []).map(String).filter((secret) => secret.length >= 4).sort((a, b) => b.length - a.length);
  if (config === null) {
    throw new Error('no configuration');
  }
  const deadline = Date.now() + config.timeoutMs;
  const timer = setTimeout(() => {
    emit({ type: 'end', status: 'error', error: 'timeout' });
    process.exit(0);
  }, config.timeoutMs + 2000);

  let browser;
  try {
    browser = await chromium.connect(config.browserUrl, { timeout: 15000 });
  } catch {
    emit({ type: 'end', status: 'error', error: 'browser_unavailable' });
    process.exit(0);
  }

  let status = 'passed';
  let error = null;
  let context = null;
  let storage = null;
  let journey = null;
  /** Whether a request opens a document in the page of the journey, not in a frame nor another window. */
  const leadsThePage = (request) => {
    try {
      return request.isNavigationRequest() && journey !== null && request.frame() === journey.page.mainFrame();
    } catch {
      return false;
    }
  };
  let values = {};
  try {
    // In a scenario with a shared session, the cookies and local storage left by the previous journey.
    const contextOptions = { viewport: VIEWPORT, acceptDownloads: false, serviceWorkers: 'block' };
    if (isStorageState(config.storageState)) {
      contextOptions.storageState = config.storageState;
    }
    context = await browser.newContext(contextOptions);
    const startUrl = new URL(config.startUrl);
    const cookies = Object.entries(config.cookies ?? {}).map(([name, value]) => ({ name, value: String(value), url: startUrl.href }));
    if (cookies.length > 0) {
      await context.addCookies(cookies);
    }
    const headers = Object.fromEntries(Object.entries(config.headers ?? {}).map(([name, value]) => [name.toLowerCase(), String(value)]));
    const rules = Array.isArray(config.blockedUrls) ? config.blockedUrls : [];
    if (Object.keys(headers).length > 0 || rules.length > 0) {
      // The source's headers go to its own origin only, never to the other sites the page loads.
      await context.route('**/*', (route, request) => {
        if (isBlocked(rules, request.url())) {
          if (leadsThePage(request)) {
            journey.blocked = true;
          }

          return route.abort('blockedbyclient');
        }
        let origin = null;
        try {
          origin = new URL(request.url()).origin;
        } catch {
          // Not an http(s) URL.
        }

        return origin === startUrl.origin ? route.continue({ headers: { ...request.headers(), ...headers } }) : route.continue();
      });
    }
    const page = await context.newPage();
    page.on('dialog', (dialog) => dialog.dismiss().catch(() => {}));
    journey = new Journey(page, config);
    if (rules.length > 0) {
      // Playwright does not route the redirects, only reports them: the page leaves at once, nothing is read.
      page.on('request', (request) => {
        if (request.redirectedFrom() !== null && leadsThePage(request) && isBlocked(rules, request.url())) {
          journey.blocked = true;
          page.goto('about:blank').catch(() => {});
        }
      });
    }

    try {
      await journey.call('goto', [startUrl.href]);
    } catch (failure) {
      await journey.step('goto', startUrl.href, null, false, errorMessage(failure));
      throw failure;
    }

    if (config.mode === 'agent') {
      await runAgent(journey);
    } else {
      const failure = await runScript(journey, config, deadline);
      if (failure !== null) {
        status = 'failed';
        error = failure;
        if (failure !== 'timeout' && !journey.recorded) {
          await journey.step('error', null, null, false, failure);
        }
      }
    }
  } catch (failure) {
    status = 'failed';
    error = errorMessage(failure);
  } finally {
    clearTimeout(timer);
    if (journey?.blocked === true) {
      status = 'failed';
      error = 'url_blocked';
    }
    if (journey !== null) {
      values = await journey.extract(config.extract).catch(() => ({ ...journey.kept }));
    }
    if (config.exportStorage === true && context !== null) {
      storage = await context.storageState().catch(() => null);
      // Too big to pass on: the next step starts without it.
      if (storage !== null && JSON.stringify(storage).length > MAX_STORAGE_BYTES) {
        storage = null;
      }
    }
    await browser.close().catch(() => {});
  }

  emit({ type: 'end', status, error, values, ...(config.exportStorage === true ? { storage } : {}) });
};

main().then(() => process.exit(0)).catch((failure) => {
  emit({ type: 'end', status: 'error', error: errorMessage(failure) });
  process.exit(1);
});
