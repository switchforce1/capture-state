// node --test ci/github-action: the command line against a simulated API.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { EXIT_ERROR, EXIT_FAILED, EXIT_PASSED, fails, main } from './cheqgaps-run.mjs';

const run = (fields) => ({ id: 7, schedule: { id: 12, name: 'Recette' }, status: 'success', outcome: 'passed', done: true, changed_comparisons: 0, breaking_changes: 0, failed_checks: 0, url: 'https://cs.test/admin/capture-schedule/12#run-7', ...fields });

/** A fetch answering the run, then each state of `states` in turn. */
const api = (states, started = { status: 202, body: { data: { status: 'queued', run: run({ status: 'queued', outcome: 'pending', done: false }) } } }) => {
  const calls = [];
  const fetch = async (url, init) => {
    calls.push([init.method, url, init.headers.Authorization]);
    const answer = init.method === 'POST' ? started : states.shift();
    return { status: answer.status, json: async () => answer.body };
  };
  return { fetch, calls };
};
const io = (fetch) => {
  const lines = [];
  return { lines, io: { log: (line) => lines.push(line), fetch, sleep: async () => {} } };
};
const ARGS = ['--url', 'https://cs.test/', '--schedule', '12'];
const ENV = { CHEQGAPS_TOKEN: 'cs_secret' };

test('passes when the run passes, after following it', async () => {
  const { fetch, calls } = api([
    { status: 200, body: { data: run({ status: 'running', outcome: 'pending', done: false }) } },
    { status: 503, body: null },
    { status: 200, body: { data: run() } },
  ]);
  const out = io(fetch);
  assert.equal(await main(ARGS, ENV, out.io), EXIT_PASSED);
  assert.deepEqual(calls.map(([method, url]) => `${method} ${url}`), [
    'POST https://cs.test/api/v1/schedules/12/run',
    'GET https://cs.test/api/v1/runs/7',
    'GET https://cs.test/api/v1/runs/7',
    'GET https://cs.test/api/v1/runs/7',
  ]);
  assert.equal(calls[0][2], 'Bearer cs_secret');
  assert.ok(out.lines.some((line) => line.includes('✅ cheqGaps: Recette (run 7)')));
});

test('takes and follows UUIDs', async () => {
  const schedule = '0b9f6a3e-5c1d-4e2f-9a7b-3c4d5e6f7a8b';
  const id = '5d2c1b0a-9f8e-4d7c-8b6a-5f4e3d2c1b0a';
  const { fetch, calls } = api([{ status: 200, body: { data: run({ id }) } }], { status: 202, body: { data: { run: run({ id, status: 'queued', done: false }) } } });
  assert.equal(await main(['--url', 'https://cs.test', '--schedule', schedule], ENV, io(fetch).io), EXIT_PASSED);
  assert.equal(calls[0][1], `https://cs.test/api/v1/schedules/${schedule}/run`);
  assert.equal(calls.length, 2);
  assert.ok(calls.slice(1).every(([, url]) => url === `https://cs.test/api/v1/runs/${id}`));
});

test('fails on failed checks, with their details', async () => {
  const failedRun = run({ status: 'checks_failed', outcome: 'failed', failed_checks: 1, failed_check_details: [{ source: 'Produits', kind: 'path', target: 'content', path: 'items[0].price', operator: 'gte', value: '0.01', actual: '0', reason: null }] });
  const out = io(api([{ status: 200, body: { data: failedRun } }]).fetch);
  assert.equal(await main(ARGS, ENV, out.io), EXIT_FAILED);
  const text = out.lines.join('\n');
  assert.match(text, /\| Produits \| path content items\[0\]\.price gte 0\.01 \| 0 \|/);
  assert.match(text, /Failed: the run ended checks_failed/);
});

test('fails on a regression as --fail-on asks', () => {
  const changed = run({ outcome: 'changed', changed_comparisons: 2, breaking_changes: 0 });
  const breaking = run({ outcome: 'changed', changed_comparisons: 1, breaking_changes: 1 });
  assert.equal(fails(changed, 'changes'), true);
  assert.equal(fails(changed, 'breaking'), false);
  assert.equal(fails(breaking, 'breaking'), true);
  assert.equal(fails(breaking, 'failures'), false);
  assert.equal(fails(run({ outcome: 'failed', status: 'failed' }), 'failures'), true);
});

test('writes the outputs and the summary of a GitHub job, and masks the token', async () => {
  const dir = mkdtempSync(join(tmpdir(), 'cs-action-'));
  const env = { GITHUB_ACTIONS: 'true', GITHUB_OUTPUT: join(dir, 'output'), GITHUB_STEP_SUMMARY: join(dir, 'summary'), INPUT_URL: 'https://cs.test', INPUT_TOKEN: 'cs_secret', 'INPUT_SCHEDULE-ID': '12', 'INPUT_FAIL-ON': 'changes' };
  writeFileSync(env.GITHUB_OUTPUT, '');
  const out = io(api([{ status: 200, body: { data: run({ outcome: 'changed', changed_comparisons: 1 }) } }]).fetch);
  assert.equal(await main([], env, out.io), EXIT_FAILED);
  assert.equal(out.lines[0], '::add-mask::cs_secret');
  assert.ok(out.lines.some((line) => line.startsWith('::error title=cheqGaps::1 comparison(s) changed')));
  assert.equal(readFileSync(env.GITHUB_OUTPUT, 'utf8'), 'run-id=7\nurl=https://cs.test/admin/capture-schedule/12#run-7\nstatus=success\noutcome=changed\n');
  assert.match(readFileSync(env.GITHUB_STEP_SUMMARY, 'utf8'), /^### ❌ cheqGaps: Recette \(run 7\)/);
});

test('cannot run or follow: exit code 2', async () => {
  // Refused: a run is already active.
  let out = io(api([], { status: 409, body: { error: { code: 'schedule_already_active', message: 'Une exécution est déjà en cours.' } } }).fetch);
  assert.equal(await main(ARGS, ENV, out.io), EXIT_ERROR);
  assert.match(out.lines.join('\n'), /could not be run: Une exécution est déjà en cours\./);
  // The run disappears (another user's, deleted).
  out = io(api([{ status: 404, body: { error: { message: 'Ressource introuvable (run).' } } }]).fetch);
  assert.equal(await main(ARGS, ENV, out.io), EXIT_ERROR);
  // Too long.
  out = io(api(Array.from({ length: 5 }, () => ({ status: 200, body: { data: run({ status: 'running', outcome: 'pending', done: false }) } }))).fetch);
  assert.equal(await main([...ARGS, '--timeout', '0.000001'], ENV, out.io), EXIT_ERROR);
  assert.match(out.lines.join('\n'), /still running after/);
  // Configuration.
  for (const argv of [['--schedule', '12'], ['--url', 'https://cs.test'], ['--url', 'ftp://cs.test', '--schedule', '1'], [...ARGS, '--fail-on', 'never'], [...ARGS, '--bogus', '1']]) {
    out = io(api([]).fetch);
    assert.equal(await main(argv, ENV, out.io), EXIT_ERROR, argv.join(' '));
  }
  out = io(api([]).fetch);
  assert.equal(await main(ARGS, {}, out.io), EXIT_ERROR, 'no token');
});
