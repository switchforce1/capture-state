# cheqGaps in CI

A GitHub Action, usable as a plain command line too, that runs a cheqGaps schedule through the
API, waits for its result and fails the job when the run fails, its checks fail or a regression appears.

## GitHub Action

Copy [example-workflow.yml](example-workflow.yml) to `.github/workflows/` of your repository and add two
secrets: `CHEQGAPS_URL` (your instance) and `CHEQGAPS_TOKEN` (a personal access token created in
cheqGaps, **Settings → API tokens**).

```yaml
- uses: tech-check-tools/cheqgaps-web/ci/github-action@main
  with:
    url: ${{ secrets.CHEQGAPS_URL }}
    token: ${{ secrets.CHEQGAPS_TOKEN }}
    schedule-id: 3f2b8c1e-6d4a-4f0b-9a57-1c2d3e4f5a6b
    fail-on: changes   # changes (default) | breaking | failures
    timeout: 900       # seconds
```

| Input | Default | |
| --- | --- | --- |
| `url` | | Base URL of the instance. |
| `token` | | Personal access token, from a secret. Masked in the log. |
| `schedule-id` | | The schedule to run: the UUID at the end of its page's address (the former numeric ids still work). To run a scenario or a web journey, use a schedule that targets it; it may stay disabled, so that it only runs when the pipeline asks. |
| `fail-on` | `changes` | What fails the job besides a failed run: `changes` (any significant difference, once the comparison rules are applied), `breaking` (breaking changes only: removed fields, changed types) or `failures` (only failed runs and checks). |
| `timeout` | `900` | Seconds to wait for the run. |
| `interval` | `10` | Seconds between two checks of the run. |

Outputs: `run-id`, `status`, `outcome` (`passed`, `changed`, `failed`) and `url` (the run in cheqGaps).
The job summary shows the run and the checks that failed.

## Command line

Node 20 or later, no dependency:

```bash
CHEQGAPS_TOKEN=cs_… node ci/github-action/cheqgaps-run.mjs \
  --url https://capture.example.com --schedule 3f2b8c1e-6d4a-4f0b-9a57-1c2d3e4f5a6b [--fail-on changes] [--timeout 900] [--interval 10]
```

Exit code: `0` passed, `1` failed or regression (as `--fail-on` asks), `2` could not run or follow the run
(configuration, access, API error, timeout). Pass the token through the environment rather than `--token`,
which stays in the shell history.

## API

It calls `POST /api/v1/schedules/{id}/run`, whose answer holds the queued `run`, then
`GET /api/v1/runs/{id}` until `done`: `outcome`, `status`, `changed_comparisons`, `breaking_changes`,
`failed_checks` and `failed_check_details`. The MCP tool `get_run` gives the same run. A run is refused
(409) while another one of the schedule is active, and (429) beyond 4 runs an hour.

Its tests: `node --test --test-reporter=tap ci/github-action/cheqgaps-run.test.mjs`.
