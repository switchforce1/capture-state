// Runs the JavaScript verifications of one capture, written by users, inside
// QuickJS compiled to WebAssembly: the code gets no network, no file system,
// no process, no timers and no module loader, only the capture it checks.
// Started by App\Check\JavaScriptSandbox with Node's permission model on top,
// an empty environment and a time limit; each rule also gets its own runtime
// with a memory limit, a stack limit and a deadline.
//
// Input on stdin: {"capture": {status, headers, content}, "rules": ["code", ...], "timeoutMs": n, "memoryBytes": n}
// Output on stdout: {"results": [{"passed": bool, "reason": string|null}, ...]}, one per rule, in order.
import { newQuickJSWASMModuleFromVariant, shouldInterruptAfterDeadline } from 'quickjs-emscripten-core';
import variant from '@jitl/quickjs-wasmfile-release-sync';

const MAX_REASON = 300;
const MAX_STACK_BYTES = 256 * 1024;

// The user's code is the body of a function called with the capture. It passes
// unless it throws or returns false; assert() throws with its message.
const PRELUDE = `
"use strict";
const capture = JSON.parse(__captureJson);
delete globalThis.__captureJson;
const deepFreeze = (value) => {
  if (value && typeof value === "object" && !Object.isFrozen(value)) {
    Object.freeze(value);
    Object.values(value).forEach(deepFreeze);
  }
  return value;
};
deepFreeze(capture);
const assert = (condition, message) => {
  if (!condition) {
    throw new Error(message === undefined ? "assert() failed" : String(message));
  }
};
const header = (name) => {
  const values = capture.headers[String(name).toLowerCase()];
  return values === undefined ? undefined : values.join(", ");
};
const console = Object.freeze({ log() {}, info() {}, warn() {}, error() {}, debug() {} });
`;

const readStdin = async () => {
  const chunks = [];
  for await (const chunk of process.stdin) {
    chunks.push(chunk);
  }

  return Buffer.concat(chunks).toString('utf8');
};

const shorten = (text) => {
  const value = String(text ?? '').trim();

  return value.length > MAX_REASON ? `${value.slice(0, MAX_REASON - 1)}…` : value;
};

const runRule = (QuickJS, captureJson, code, timeoutMs, memoryBytes) => {
  const runtime = QuickJS.newRuntime();
  runtime.setMemoryLimit(memoryBytes);
  runtime.setMaxStackSize(MAX_STACK_BYTES);
  runtime.setInterruptHandler(shouldInterruptAfterDeadline(Date.now() + timeoutMs));
  const vm = runtime.newContext();
  try {
    const json = vm.newString(captureJson);
    vm.setProp(vm.global, '__captureJson', json);
    json.dispose();

    const source = `${PRELUDE}
(function (capture, status, headers, content, assert, header, console) {
"use strict";
${code}
}).call(undefined, capture, capture.status, capture.headers, capture.content, assert, header, console);`;
    const result = vm.evalCode(source, 'check.js', { type: 'global', strict: true });
    if (result.error) {
      const error = vm.dump(result.error);
      result.error.dispose();
      const message = typeof error === 'object' && error !== null
        ? [error.name, error.message].filter(Boolean).join(': ')
        : String(error);

      return { passed: false, reason: shorten(/interrupted/i.test(message) ? 'timeout' : message) };
    }
    // Only false fails. An object, a promise included, passes: asynchronous code is not awaited.
    const value = vm.typeof(result.value) === 'boolean' ? vm.dump(result.value) : null;
    result.value.dispose();

    return value === false ? { passed: false, reason: 'false' } : { passed: true, reason: null };
  } catch (error) {
    // Raised by the host, not by QuickJS: the WebAssembly instance may be damaged.
    return { passed: false, reason: shorten(error?.message ?? error), broken: true };
  } finally {
    try {
      vm.dispose();
      runtime.dispose();
    } catch {
      // A runtime that ran out of memory may not free cleanly; the process ends anyway.
    }
  }
};

const main = async () => {
  const input = JSON.parse(await readStdin());
  const rules = Array.isArray(input.rules) ? input.rules : [];
  const timeoutMs = Number.isInteger(input.timeoutMs) ? input.timeoutMs : 1000;
  const memoryBytes = Number.isInteger(input.memoryBytes) ? input.memoryBytes : 32 * 1024 * 1024;
  const captureJson = JSON.stringify(input.capture ?? null);
  let QuickJS = await newQuickJSWASMModuleFromVariant(variant);

  const results = [];
  for (const code of rules) {
    const { broken, ...result } = runRule(QuickJS, captureJson, String(code), timeoutMs, memoryBytes);
    results.push(result);
    if (broken) {
      // A fresh instance for the next rules.
      QuickJS = await newQuickJSWASMModuleFromVariant(variant);
    }
  }
  process.stdout.write(JSON.stringify({ results }));
};

main().catch((error) => {
  process.stderr.write(String(error?.message ?? error));
  process.exit(1);
});
