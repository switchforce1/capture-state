#!/usr/bin/env node
// Runs a cheqGaps schedule and waits for its result, for a CI pipeline.
//
// As a GitHub Action (action.yml): the inputs come as INPUT_* variables; the outputs and a summary of
// the run are written to GITHUB_OUTPUT and GITHUB_STEP_SUMMARY.
// As a command line:
//   CHEQGAPS_TOKEN=cs_… node cheqgaps-run.mjs --url https://capture.example.com --schedule 12 \
//     [--fail-on changes|breaking|failures] [--timeout 900] [--interval 10]
//
// It queues the run (POST /api/v1/schedules/{id}/run), then reads it (GET /api/v1/runs/{id}) until it is done.
// Exit code: 0 when the run passed, 1 when it failed, failed its checks or, as --fail-on asks, changed;
// 2 when it could not be run or followed (configuration, access, API error, timeout).
// No dependency: Node 20 or later, for fetch.
import { appendFileSync } from 'node:fs';
import { pathToFileURL } from 'node:url';

export const EXIT_PASSED = 0;
export const EXIT_FAILED = 1;
export const EXIT_ERROR = 2;
const FAIL_ON = ['changes', 'breaking', 'failures'];

class UsageError extends Error {}

/** The options, from the action's inputs or the command line, which wins. */
export const options = (argv, env) => {
  const input = (name) => env[`INPUT_${name.toUpperCase()}`] ?? '';
  const values = {
    url: input('url'),
    token: input('token') || env.CHEQGAPS_TOKEN || '',
    schedule: input('schedule-id'),
    failOn: input('fail-on') || 'changes',
    timeout: input('timeout') || '900',
    interval: input('interval') || '10',
  };
  const names = { '--url': 'url', '--token': 'token', '--schedule': 'schedule', '--fail-on': 'failOn', '--timeout': 'timeout', '--interval': 'interval' };
  for (let i = 0; i < argv.length; i += 1) {
    const [flag, inline] = argv[i].split(/=(.*)/s, 2);
    if (!(flag in names)) {
      throw new UsageError(`Unknown option ${flag}.`);
    }
    const value = inline ?? argv[++i];
    if (value === undefined) {
      throw new UsageError(`Missing value for ${flag}.`);
    }
    values[names[flag]] = value;
  }
  const url = values.url.trim().replace(/\/+$/, '');
  if (!/^https?:\/\/[^\s/]+/i.test(url)) {
    throw new UsageError('Give the instance URL with --url (input url), such as https://capture.example.com.');
  }
  if (!values.token.trim()) {
    throw new UsageError('Give an access token in CHEQGAPS_TOKEN (input token).');
  }
  // Its UUID, or the number it was known by before.
  if (!/^([1-9]\d*|[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12})$/.test(String(values.schedule).trim())) {
    throw new UsageError('Give the schedule id with --schedule (input schedule-id).');
  }
  if (!FAIL_ON.includes(values.failOn)) {
    throw new UsageError(`--fail-on must be one of ${FAIL_ON.join(', ')}.`);
  }
  const timeout = Number(values.timeout);
  const interval = Number(values.interval);
  if (!(timeout > 0) || !(interval > 0)) {
    throw new UsageError('--timeout and --interval are numbers of seconds above 0.');
  }

  return { url, token: values.token.trim(), schedule: String(values.schedule).trim(), failOn: values.failOn, timeout, interval };
};

/** Whether the run fails the job, as --fail-on asks. */
export const fails = (run, failOn) => {
  if (run.outcome === 'failed') {
    return true;
  }
  if (failOn === 'changes') {
    return run.outcome === 'changed';
  }
  if (failOn === 'breaking') {
    return (run.breaking_changes ?? 0) > 0;
  }

  return false;
};

/** The run as a Markdown summary. */
export const summary = (run, failed) => {
  const lines = [
    `### ${failed ? '❌' : '✅'} cheqGaps: ${run.schedule?.name ?? 'schedule'} (run ${run.id})`,
    '',
    `| Status | Outcome | Changed comparisons | Breaking changes | Failed checks |`,
    `| --- | --- | --- | --- | --- |`,
    `| ${run.status} | ${run.outcome} | ${run.changed_comparisons ?? '–'} | ${run.breaking_changes ?? '–'} | ${run.failed_checks ?? 0} |`,
  ];
  if (run.message) {
    lines.push('', `> ${String(run.message).replace(/\s*\n\s*/g, ' ')}`);
  }
  if (Array.isArray(run.failed_check_details) && run.failed_check_details.length > 0) {
    lines.push('', '| Source | Rule | Actual | Reason |', '| --- | --- | --- | --- |');
    const cell = (value) => String(value ?? '').replace(/\|/g, '\\|').replace(/\s*\n\s*/g, ' ');
    for (const check of run.failed_check_details) {
      const rule = [check.kind, check.target, check.path, check.operator, check.value].filter((part) => part !== null && part !== undefined && part !== '').join(' ');
      lines.push(`| ${cell(check.source)} | ${cell(rule)} | ${cell(check.actual)} | ${cell(check.reason)} |`);
    }
  }
  if (run.url) {
    lines.push('', `[Open the run in cheqGaps](${run.url})`);
  }

  return `${lines.join('\n')}\n`;
};

const sleep = (seconds) => new Promise((resolve) => setTimeout(resolve, seconds * 1000));

/**
 * @param {string[]} argv the command line arguments
 * @param {Record<string, string|undefined>} env the environment
 * @param {{log: (line: string) => void, fetch?: typeof fetch, sleep?: (seconds: number) => Promise<void>}} io
 * @returns {Promise<number>} the exit code
 */
export const main = async (argv, env, io = { log: (line) => process.stdout.write(`${line}\n`) }) => {
  const doFetch = io.fetch ?? fetch;
  const wait = io.sleep ?? sleep;
  let config;
  try {
    config = options(argv, env);
  } catch (error) {
    io.log(`Error: ${error.message}`);

    return EXIT_ERROR;
  }
  if (env.GITHUB_ACTIONS === 'true') {
    // Never shown in the job's log, even if echoed by mistake.
    io.log(`::add-mask::${config.token}`);
  }
  const call = async (method, path) => {
    const response = await doFetch(`${config.url}/api/v1${path}`, {
      method,
      headers: { Authorization: `Bearer ${config.token}`, Accept: 'application/json', 'User-Agent': 'cheqgaps-ci' },
    });
    const body = await response.json().catch(() => null);

    return { status: response.status, body };
  };
  const apiError = (response) => response.body?.error?.message ?? `HTTP ${response.status}`;
  const output = (name, value) => {
    if (env.GITHUB_OUTPUT) {
      appendFileSync(env.GITHUB_OUTPUT, `${name}=${String(value ?? '').replace(/\r?\n/g, ' ')}\n`);
    }
  };

  let started;
  try {
    started = await call('POST', `/schedules/${config.schedule}/run`);
  } catch (error) {
    io.log(`Error: cannot reach ${config.url}: ${error.message}`);

    return EXIT_ERROR;
  }
  if (started.status !== 202 || !started.body?.data?.run?.id) {
    io.log(`Error: the schedule ${config.schedule} could not be run: ${apiError(started)}`);

    return EXIT_ERROR;
  }
  let run = started.body.data.run;
  io.log(`cheqGaps: run ${run.id} of "${run.schedule?.name ?? config.schedule}" queued, ${run.url ?? ''}`.trim());
  output('run-id', run.id);
  output('url', run.url);

  const deadline = Date.now() + config.timeout * 1000;
  let status = run.status;
  while (!run.done) {
    if (Date.now() >= deadline) {
      io.log(`Error: run ${run.id} still ${run.status} after ${config.timeout} s.`);

      return EXIT_ERROR;
    }
    await wait(config.interval);
    let response;
    try {
      response = await call('GET', `/runs/${run.id}`);
    } catch (error) {
      // A network hiccup: asked again at the next interval, until the deadline.
      io.log(`Warning: ${error.message}`);
      continue;
    }
    if (response.status === 429 || response.status >= 500) {
      io.log(`Warning: ${apiError(response)}, asked again.`);
      continue;
    }
    if (response.status !== 200 || !response.body?.data) {
      io.log(`Error: run ${run.id} cannot be read: ${apiError(response)}`);

      return EXIT_ERROR;
    }
    run = response.body.data;
    if (run.status !== status) {
      status = run.status;
      io.log(`cheqGaps: run ${run.id} ${status}`);
    }
  }

  const failed = fails(run, config.failOn);
  output('status', run.status);
  output('outcome', run.outcome);
  const text = summary(run, failed);
  if (env.GITHUB_STEP_SUMMARY) {
    appendFileSync(env.GITHUB_STEP_SUMMARY, text);
  }
  io.log(text);
  if (failed) {
    const reason = run.outcome === 'failed' ? `the run ended ${run.status}` : `${run.changed_comparisons ?? 0} comparison(s) changed, ${run.breaking_changes ?? 0} breaking change(s)`;
    io.log(env.GITHUB_ACTIONS === 'true' ? `::error title=cheqGaps::${reason}` : `Failed: ${reason}`);

    return EXIT_FAILED;
  }

  return EXIT_PASSED;
};

if (import.meta.url === pathToFileURL(process.argv[1] ?? '').href) {
  process.exitCode = await main(process.argv.slice(2), process.env);
}
