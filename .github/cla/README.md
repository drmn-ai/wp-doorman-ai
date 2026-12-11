# The contributor agreement check

Outside contributors sign [CLA.md](../../CLA.md) once, by commenting on a pull request. It lets their GPL
contributions to this plugin also be released under Apache 2.0, so the sync can port them to doorman-server.
Everything runs in this repository with its own `GITHUB_TOKEN`; there is no outside service or account.

| When | What happens |
| --- | --- |
| A pull request is opened or updated | `cla.yml` sets the **Contributor agreement** status on its latest commit. If someone hasn't signed, it fails and one comment lists who, with the exact phrase to post. Pull requests that need nothing get no comment. |
| Someone comments `I have read the Contributor License Agreement and I hereby sign it` | `cla.yml` adds them to `signatures.json` on the `cla-signatures` branch, checks the pull request again, and releases any held pull request that is now fully signed. |
| A pull request is merged | `sync-to-server.yml` checks it before porting. If someone on it hasn't signed, nothing goes to doorman-server: the pull request is labeled `cla-hold` and gets a comment saying why. While a held pull request changed the widget files, the widget sync to the server waits too, since it copies whole files. |
| The last person on a held pull request signs | The `cla-hold` label comes off and a comment says how to run the port (Actions, **Sync to doorman-server**, **Run workflow**, with the pull request number). |

Who has to sign: the pull request's author and every commit author. A commit whose email isn't linked to a
GitHub account needs the author to link it or re-author the commit. A signature is matched by GitHub account
id, so a renamed account stays signed.

Who never signs: logins ending in `[bot]`, and the logins and commit emails in [allowlist.txt](allowlist.txt)
(the copyright holder, Claude Code's commits, the sync app's commits, GitHub's merge commits). Commits by
Claude Code are exempt only as commits: the person who opened the pull request still has to sign.

Ports from doorman-server to this plugin aren't checked. doorman-server's contributions come in under Apache
2.0, and Apache 2.0 code can be used in this GPL 2.0-or-later plugin (under GPL 3).

If the agreement changes in a way that matters, raise `CLA_VERSION` in `cla.sh` and the version line in
CLA.md. Everyone then signs again.

## Setup (once, in GitHub)

Nothing needs a secret. These settings are yours to set:

1. **Have a lawyer review CLA.md** before accepting outside contributions. It's a plain-language draft.
2. **Make the check required** (needs rulesets on private repositories, which GitHub offers on the Team plan
   and above). In this repository: Settings, Rules, Rulesets, New ruleset, New branch ruleset. Name it, set
   Enforcement to Active, under Target branches pick Add target, Include default branch. Tick **Require status
   checks to pass**, press Add checks, and pick **Contributor agreement**. It's listed once the check has run
   on one pull request. Press Create.
3. **Protect the signatures** (optional, same plan). Another branch ruleset on the branch name
   `cla-signatures`, with **Restrict deletions** and **Block force pushes** ticked. The workflow's ordinary
   pushes still work.
4. **Pull requests from forks.** If contributors work from forks and the check doesn't appear on their pull
   requests, open Settings, Actions, General, and under Fork pull request workflows tick **Run workflows from
   fork pull requests**. Leave "Send secrets" unticked; this check uses no secret.

The Doorman sync app needs no new permission: labeling and commenting on pull requests is part of **Pull
requests: Read and write**.

## Testing

`.github/cla/test.sh <plugin-checkout>` runs the check, signing, guard and release against a local copy of
this repository, with a stand-in for `gh` that answers from files and logs writes instead of sending them.
`.github/sync/test.sh` covers the guard inside the sync scripts.
