#!/usr/bin/env bash
# poll-server.sh <plugin-dir> <server-dir> [server-pull-request-number]
#
# doorman-server is public, so it holds no token for this private repository and runs no sync of its
# own. Instead this repository looks at it on a schedule: every pull request merged into its main
# since the last successful run (or the one given) gets a port, and the widget files are synced when
# one of those pull requests changed them.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=common.sh
source "$here/common.sh"

plugin_dir="$(cd "$1" && pwd)" server_dir="$(cd "$2" && pwd)" only=${3:-}
work="$(mktemp -d)"

if [[ -n "$only" ]]; then
	gh api "repos/$SERVER_REPO/pulls/$only" | jq -s '.' >"$work/prs.json"
else
	since="${SINCE:-}"
	if [[ -z "$since" ]]; then
		# RUNS_TOKEN is this run's own GITHUB_TOKEN, which can read this repository's runs.
		since="$(GH_TOKEN="${RUNS_TOKEN:-$GH_TOKEN}" gh api \
			"repos/$PLUGIN_REPO/actions/workflows/sync-from-server.yml/runs?status=success&per_page=1" \
			--jq '.workflow_runs[0].run_started_at // empty' 2>/dev/null || true)"
		if [[ -z "$since" ]]; then
			since="$(date -u -d '-1 day' +%FT%TZ)"
		else
			# A little overlap, in case a merge landed while that run was starting.
			since="$(date -u -d "$since - 15 minutes" +%FT%TZ)"
		fi
	fi
	log "Looking for doorman-server pull requests merged since $since"
	gh api "repos/$SERVER_REPO/pulls?state=closed&base=main&sort=updated&direction=desc&per_page=50" |
		jq --arg since "$since" '[.[] | select(.merged_at != null and .merged_at > $since)] | sort_by(.merged_at)' \
			>"$work/prs.json"
fi

count="$(jq length "$work/prs.json")"
summary "doorman-server pull requests to look at: $count"
widget_changed=0 failed=0
if [[ "$count" -gt 0 && "$DRY_RUN" != 1 ]] && ! command -v claude >/dev/null; then
	npm install -g --no-audit --no-fund "@anthropic-ai/claude-code@${CLAUDE_CODE_VERSION:-2.1.332}"
fi
for number in $(jq -r '.[].number' "$work/prs.json"); do
	head_ref="$(jq -r --argjson n "$number" '.[] | select(.number == $n) | .head.ref' "$work/prs.json")"
	if ! is_sync_branch "$head_ref"; then
		files="$(gh api --paginate "repos/$SERVER_REPO/pulls/$number/files" --jq '.[].filename')"
		if grep -Eq '^public/assets/(widget|mic-worklet)\.js$' <<<"$files"; then
			widget_changed=1
		fi
	fi
	if ! "$here/port.sh" to-plugin "$number" "$plugin_dir" "$server_dir"; then
		failed=1
	fi
	# Start the next port from a clean main.
	git -C "$plugin_dir" checkout -q main && git -C "$plugin_dir" reset -q --hard origin/main && git -C "$plugin_dir" clean -qfd
done

if [[ "$widget_changed" == 1 ]]; then
	"$here/widget.sh" to-plugin "$plugin_dir" "$server_dir"
fi
exit "$failed"
