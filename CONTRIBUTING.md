# Contributing to Doorman.ai for WordPress

Thank you for helping. Bug reports, fixes and new features are all welcome.

## Sign the contributor agreement once

Before your first pull request can be merged, you sign the [Contributor License Agreement](CLA.md). It takes
one comment:

1. Open your pull request. A bot comments that a signature is needed, and the **Contributor agreement** check
   stays red.
2. Read [CLA.md](CLA.md), then post this exact comment on the pull request:

   ```
   I have read the Contributor License Agreement and I hereby sign it
   ```

3. The check turns green. Your signature covers your later pull requests too.

Every commit author on the pull request signs, not only the person who opened it. If a commit's email isn't
linked to a GitHub account, add that email to your account (GitHub, Settings, Emails) or re-author the commit.

### Why there's an agreement

This plugin is licensed under GPL 2.0 or later. The same assistant also runs as
[doorman-server](https://github.com/drmn-ai/doorman-server), which is licensed under Apache 2.0, and changes
made here are ported there. Code licensed under the GPL can only be released under Apache 2.0 with its
author's permission. The agreement gives that permission, while you keep the copyright in your work.

Until everyone on a merged pull request has signed, it isn't ported to doorman-server. It's labeled
`cla-hold`, and the label comes off by itself once the last signature is in.

## Pull requests

- Keep each pull request to one change, and describe what a user sees before and after it.
- Run the tests before you push: `php tests/run.php`, `node tests/widget-links.test.mjs`, `node tests/widget-cart.test.mjs`, `node tests/widget-window.test.mjs`, `node tests/widget-voice.test.mjs`, and `node tests/widget-composer.test.mjs`. `scripts/build-zip.sh` checks that the plugin version strings match.
- Don't commit keys, tokens or site data.

Copyright (C) 2026 Arnaud Budkiewicz.
