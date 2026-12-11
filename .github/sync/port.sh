#!/usr/bin/env bash
# port.sh <to-server|to-plugin> <pull-request-number> <plugin-dir> <server-dir>
#
# Ports one merged pull request to the other repository with Claude Code, then opens a pull
# request there for review. Nothing is merged. Skips the pull request when:
#   - it isn't merged, or it came from a sync/ or port/ branch (this sync's own pull requests),
#   - it has the no-port label,
#   - (to the server) someone on it hasn't signed CLA.md: it's labeled cla-hold instead (see ../cla/README.md),
#   - it only touched files that never port (widget files, CI, docs, vendored libraries),
#   - a port/ branch for it already exists in the other repository,
#   - Claude decides nothing in it applies to the other repository (the reason goes to the run summary).
#
# Claude runs without GH_TOKEN and can only read, edit and run the target's tests. This script
# checks the result, commits, pushes and opens the pull request.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=common.sh
source "$here/common.sh"

direction=$1 number=$2
plugin_dir="$(cd "$3" && pwd)" server_dir="$(cd "$4" && pwd)"

case "$direction" in
to-server)
	source_repo=$PLUGIN_REPO source_dir=$plugin_dir source_name="the WordPress plugin (PHP)"
	target_repo=$SERVER_REPO target_dir=$server_dir target_name="doorman-server (TypeScript)"
	branch="port/plugin-pr-$number"
	never_port='^(assets/(widget|mic-worklet)\.js|\.github/|lib/|docs/|readme\.txt$|LICENSE$|scripts/build-zip\.sh$|.*\.(png|jpg|gif|svg|zip)$)'
	# The server is public: a port may only touch its code, tests and README.
	allowed_paths='^(src/|api/|test/|scripts/|README\.md$|\.env\.example$)'
	checks='npm run typecheck, then npm test'
	;;
to-plugin)
	source_repo=$SERVER_REPO source_dir=$server_dir source_name="doorman-server (TypeScript)"
	target_repo=$PLUGIN_REPO target_dir=$plugin_dir target_name="the WordPress plugin (PHP)"
	branch="port/server-pr-$number"
	never_port='^(public/assets/(widget|mic-worklet)\.js|\.github/|package-lock\.json$|LICENSE$|vercel\.json$|.*\.(png|jpg|gif|svg)$)'
	allowed_paths='^(src/|tests/|assets/|uninstall\.php$|doorman-ai\.php$|readme\.txt$|README\.md$|docs/)'
	checks='php tests/run.php, then node --test tests/*.test.mjs'
	;;
*)
	log "Usage: port.sh <to-server|to-plugin> <pull-request-number> <plugin-dir> <server-dir>"
	exit 2
	;;
esac

work="$(mktemp -d)"
meta="$work/pr.json"
# PORT_FIXTURE_DIR (tests only) holds pr.json, files.txt and source.diff in place of the GitHub API.
fixture="${PORT_FIXTURE_DIR:-}"
if [[ -n "$fixture" ]]; then
	cp "$fixture/pr.json" "$meta"
else
	gh api "repos/$source_repo/pulls/$number" >"$meta"
fi

if [[ "$(jq -r .merged "$meta")" != true ]]; then
	summary "#$number: not merged, so not ported."
	exit 0
fi
head_ref="$(jq -r .head.ref "$meta")"
if is_sync_branch "$head_ref"; then
	summary "#$number: opened by this sync ($head_ref), so not ported back."
	exit 0
fi
if jq -e '.labels | any(.name == "no-port")' "$meta" >/dev/null; then
	summary "#$number: labeled no-port, so not ported."
	exit 0
fi
# GPL code from the plugin moves to the Apache-licensed server only when its authors signed CLA.md.
if [[ "$direction" == to-server ]]; then
	cla_status=0
	if [[ -n "$fixture" ]]; then
		CLA_REPO=$PLUGIN_REPO "$here/../cla/cla.sh" guard "$number" "$meta" "$fixture/commits.json" || cla_status=$?
	else
		CLA_REPO=$PLUGIN_REPO "$here/../cla/cla.sh" guard "$number" || cla_status=$?
	fi
	if [[ "$cla_status" == 3 ]]; then
		exit 0
	elif [[ "$cla_status" != 0 ]]; then
		summary "#$number: not ported, because the contributor agreement check failed. See the run log."
		exit 1
	fi
fi

if [[ -n "$fixture" ]]; then
	cp "$fixture/files.txt" "$work/files.txt"
else
	gh api --paginate "repos/$source_repo/pulls/$number/files" --jq '.[].filename' >"$work/files.txt"
fi
if ! grep -Evq "$never_port" "$work/files.txt"; then
	summary "#$number: only widget, CI, docs or vendored files changed, so nothing to port."
	exit 0
fi
if remote_branch_exists "$target_dir" "$branch"; then
	summary "#$number: $branch already exists in $target_repo, so it was ported before."
	exit 0
fi

if [[ -n "$fixture" ]]; then
	cp "$fixture/source.diff" "$work/source.diff"
else
	gh api "repos/$source_repo/pulls/$number" -H 'Accept: application/vnd.github.diff' >"$work/source.diff"
fi
jq -r '"Title: \(.title)\nMerged: \(.merged_at)\n\n\(.body // "")"' "$meta" >"$work/source-pr.md"
mkdir -p "$work/out"

prompt="$(sed \
	-e "s|{{SOURCE}}|$source_name|g" \
	-e "s|{{TARGET}}|$target_name|g" \
	-e "s|{{SOURCE_DIR}}|$source_dir|g" \
	-e "s|{{WORK}}|$work|g" \
	-e "s|{{CHECKS}}|$checks|g" \
	"$here/port-prompt.md")"
if [[ "$direction" == to-server ]]; then
	prompt+=$'\n\n'"$(cat "$here/port-prompt-public.md")"
fi

if [[ "$DRY_RUN" == 1 ]] && ! command -v claude >/dev/null; then
	log "DRY RUN: would run Claude Code in $target_dir with this prompt:"
	printf '%s\n' "$prompt" >&2
	exit 0
fi

# Claude Code signs in with CLAUDE_CODE_OAUTH_TOKEN (from `claude setup-token`, on a Claude plan) or
# ANTHROPIC_API_KEY (Anthropic Console, billed per use). An empty one is dropped so it can't shadow the other.
[[ -z "${CLAUDE_CODE_OAUTH_TOKEN:-}" ]] && unset CLAUDE_CODE_OAUTH_TOKEN
[[ -z "${ANTHROPIC_API_KEY:-}" ]] && unset ANTHROPIC_API_KEY
if [[ "$DRY_RUN" != 1 && -z "${CLAUDE_CODE_OAUTH_TOKEN:-}${ANTHROPIC_API_KEY:-}" ]]; then
	summary "#$number: not ported, because neither CLAUDE_CODE_OAUTH_TOKEN nor ANTHROPIC_API_KEY is set."
	exit 1
fi

# The App token stays out of Claude's environment. The run log stays in this private repository.
(
	cd "$target_dir"
	env -u GH_TOKEN -u GITHUB_TOKEN claude -p "$prompt" \
		--add-dir "$source_dir" --add-dir "$work" \
		--allowedTools "Read,Glob,Grep,Edit,Write,Bash(npm run typecheck),Bash(npm test:*),Bash(php tests/run.php),Bash(php -l:*),Bash(node --test:*),Bash(git diff:*),Bash(git status)" \
		--max-turns "${PORT_MAX_TURNS:-80}"
) | tee "$work/claude.log"

if [[ -f "$work/out/skip.md" ]]; then
	summary "#$number: nothing to port. $(head -c 600 "$work/out/skip.md")"
	git -C "$target_dir" reset -q --hard && git -C "$target_dir" clean -qfd
	exit 0
fi
if [[ ! -s "$work/out/title.txt" || ! -s "$work/out/body.md" ]]; then
	summary "#$number: Claude wrote no title and description, so no pull request. See the run log."
	exit 1
fi

# The widget files move only through the widget sync.
for file in "${WIDGET_FILES[@]}"; do
	git -C "$target_dir" checkout -q -- "public/assets/$file" 2>/dev/null || true
	git -C "$target_dir" checkout -q -- "assets/$file" 2>/dev/null || true
done
git -C "$target_dir" add -A
if git -C "$target_dir" diff --cached --quiet; then
	summary "#$number: Claude changed no files, so no pull request."
	exit 0
fi

# Checks before anything leaves this runner.
problems=()
outside="$(git -C "$target_dir" diff --cached --name-only | grep -Ev "$allowed_paths" || true)"
[[ -n "$outside" ]] && problems+=("files outside the allowed paths: $(echo "$outside" | tr '\n' ' ')")
added="$(git -C "$target_dir" diff --cached -U0 | grep '^+' | grep -v '^+++' || true)"
secret_pattern='(-----BEGIN [A-Z ]*PRIVATE KEY|ghp_[A-Za-z0-9]{20,}|github_pat_|gh[su]_[A-Za-z0-9]{20,}|sk-ant-|xai-[A-Za-z0-9]{20,}|sk-[A-Za-z0-9]{32,})'
if grep -Eq "$secret_pattern" <<<"$added" || grep -Eq "$secret_pattern" "$work/out/body.md" "$work/out/title.txt"; then
	problems+=("something that looks like a key or token")
fi
if [[ "$direction" == to-server ]]; then
	# The plugin is private: no PHP from it in the public server, its code or its pull request.
	php_pattern='(<\?php|\$wpdb|\$this->|function [A-Za-z_]+\( *\$|wp_[a-z_]+\(|```php)'
	if grep -Eq "$php_pattern" <<<"$added" || grep -Eq "$php_pattern" "$work/out/body.md"; then
		problems+=("PHP from the private plugin")
	fi
fi
if [[ ${#problems[@]} -gt 0 ]]; then
	summary "#$number: port held back, nothing pushed. Found ${problems[*]}."
	exit 1
fi

title="$(head -n 1 "$work/out/title.txt" | cut -c 1-120)"
git -C "$target_dir" commit -q -m "$title" -m "Ported from $source_repo#$number by the sync workflow."
push_branch "$target_dir" "$branch"

body="$work/body.md"
{
	cat "$work/out/body.md"
	echo
	echo "---"
	echo "Ported from $source_repo#$number by the sync workflow with Claude Code. Review it like any"
	echo "other change: nothing merges by itself, and merging it starts no port back."
} >"$body"
url="$(open_pr "$target_repo" "$branch" "$title" "$body")"
summary "#$number: ported, pull request $url"
