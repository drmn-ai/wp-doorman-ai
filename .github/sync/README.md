# Keeping the plugin and doorman-server in sync

The WordPress plugin (this repository, private, PHP) and [doorman-server](https://github.com/drmn-ai/doorman-server)
(public, TypeScript) run the same assistant. Two workflows here keep them in step. Each one only **opens a pull
request** in the other repository; nothing is merged by itself.

| When | Workflow | What it opens |
| --- | --- | --- |
| A push to this repository's `main` changes `assets/widget.js` or `assets/mic-worklet.js` | `sync-to-server.yml` | `sync/widget-from-plugin` in doorman-server, with the two files copied as they are |
| A pull request is merged into this repository's `main` | `sync-to-server.yml` | `port/plugin-pr-N` in doorman-server, with Claude Code's TypeScript port of the shared behavior |
| Every three hours, for pull requests merged into doorman-server's `main` since the last good run | `sync-from-server.yml` | `port/server-pr-N` here, with Claude Code's PHP port, and `sync/widget-from-server` when one of them changed the widget files |

Both workflows also have a **Run workflow** button on the Actions tab: give a pull request number to port that
one, or leave it empty (to server: compare the widget files; from server: everything since the last good run).

## Why all of it runs here

doorman-server is public. Its Actions logs are public, and a token stored there would be one step from this
private code. So doorman-server holds no secret and runs no sync workflow. This repository reads it (it's
public) and writes to it through a GitHub App token. Claude's run logs stay in this private repository.

## What stops loops and leaks

- The widget sync does nothing when the files already match, so merging a sync pull request syncs nothing back.
- A pull request from a `sync/` or `port/` branch is never ported. Neither is one labeled `no-port`, one that
  only changed widget, CI, docs or vendored files, or one whose `port/` branch already exists.
- A pull request whose author or commit authors haven't signed the contributor agreement (`CLA.md`) isn't
  ported to doorman-server, because GPL code can only move to the Apache-licensed server with its author's
  permission. It's labeled `cla-hold` with a comment saying why, and while a held pull request touched the
  widget files, the widget sync to the server waits too. The label comes off when the last person signs.
  Ports from the server to here aren't checked: Apache 2.0 code can be used in this GPL plugin.
  See `.github/cla/README.md`.
- Claude Code runs without the GitHub token. It may read both checkouts, edit the target, and run the target's
  checks (`npm run typecheck` and `npm test` on the server; `php tests/run.php` and the widget tests here). It
  can't commit, push or reach GitHub; `port.sh` does that after its checks.
- Before anything is pushed to the public server, `port.sh` holds the port back if it adds PHP from this
  repository, something that looks like a key or token, or files outside `src/`, `api/`, `test/`, `scripts/`,
  `README.md` and `.env.example`. Claude is also told the server is public and to describe behavior, not this
  repository's code. A held-back port fails the run, and the run's summary says why.
- Ported pull requests in doorman-server name the source as `drmn-ai/wp-doorman-ai#N`. That link opens only for
  people with access to this repository.

## Setup (once)

1. **GitHub App.** In the drmn-ai organization, create an app (Settings, Developer settings, GitHub Apps), for
   example "Doorman sync". No webhook. Repository permissions: **Contents: Read and write** and **Pull
   requests: Read and write**. Install it on **wp-doorman-ai and doorman-server only**, and generate a private key.
2. **In this repository** (Settings, Secrets and variables, Actions):
   - variable `DOORMAN_SYNC_APP_ID`: the app's ID,
   - secret `DOORMAN_SYNC_APP_PRIVATE_KEY`: the private key file's contents,
   - one secret for Claude Code: `CLAUDE_CODE_OAUTH_TOKEN`, the token `claude setup-token` prints (runs on
     your Claude plan), or `ANTHROPIC_API_KEY`, a key from the Anthropic Console (billed per use).
     With neither, the widget sync still works and each port fails with that reason in the run summary.
3. **Nothing in doorman-server.**
4. Optional: a `no-port` label in both repositories, for changes that should stay on one side.

Until `DOORMAN_SYNC_APP_ID` is set, both workflows skip, so merging them changes nothing.

## Cost

`sync-from-server.yml` runs eight times a day, about a minute each when nothing was merged (about 240 private
Actions minutes a month). Change its `cron` line to look more or less often. Each port also runs Claude Code once, on
your Claude plan or API credit, capped at 80 turns (`PORT_MAX_TURNS`).

## Testing the scripts

`.github/sync/test.sh <plugin-checkout> <doorman-server-checkout>` runs the scripts against local copies of
both repositories with stand-ins for Claude Code and `gh`, and opens nothing on GitHub.
