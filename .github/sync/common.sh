# Shared helpers for the sync workflows. Sourced by widget.sh, port.sh and poll-server.sh.
#
# Every write to GitHub goes through the token in GH_TOKEN (the Doorman sync GitHub App's
# installation token). Clones never store it: each fetch and push passes it on the command line.
# DRY_RUN=1 prints what would be pushed or opened and writes nothing to GitHub. GIT_REMOTE_BASE points
# the clones at local bare repositories for a test (pushes then go there).
set -euo pipefail

PLUGIN_REPO="${PLUGIN_REPO:-drmn-ai/wp-doorman-ai}"
SERVER_REPO="${SERVER_REPO:-drmn-ai/doorman-server}"
DRY_RUN="${DRY_RUN:-0}"
WIDGET_FILES=(widget.js mic-worklet.js)

log() { printf '%s\n' "$*" >&2; }

# Adds a line to the run's summary page, when there is one.
summary() {
	if [[ -n "${GITHUB_STEP_SUMMARY:-}" ]]; then
		printf '%s\n' "$*" >>"$GITHUB_STEP_SUMMARY"
	fi
	log "$*"
}

git_auth() {
	if [[ -n "${GH_TOKEN:-}" && "${GIT_REMOTE_BASE:-https://github.com/}" == https://github.com/ ]]; then
		printf -- '-c\nhttp.https://github.com/.extraheader=AUTHORIZATION: basic %s\n' \
			"$(printf 'x-access-token:%s' "$GH_TOKEN" | base64 -w 0)"
	fi
}

# git with the token for this one command, if a token is set.
git_with_token() {
	local -a auth=()
	mapfile -t auth < <(git_auth)
	git "${auth[@]}" "$@"
}

# clone_repo <owner/repo> <dir> <sha1|sha256>: the last 50 commits of main, checked out on main.
# The plugin repository stores objects as SHA-256, which actions/checkout can't fetch.
clone_repo() {
	local repo=$1 dir=$2 format=$3
	git init -q --object-format="$format" -b main "$dir"
	git -C "$dir" remote add origin "${GIT_REMOTE_BASE:-https://github.com/}${repo}.git"
	git_with_token -C "$dir" fetch -q --depth 50 origin "refs/heads/main:refs/remotes/origin/main"
	git -C "$dir" checkout -q -B main origin/main
	git -C "$dir" config user.name "Doorman sync"
	git -C "$dir" config user.email "doorman-sync@users.noreply.github.com"
}

remote_branch_exists() {
	local dir=$1 branch=$2
	[[ -n "$(git_with_token -C "$dir" ls-remote --heads origin "refs/heads/$branch")" ]]
}

# push_branch <dir> <branch>: replaces the branch with this checkout's HEAD.
push_branch() {
	local dir=$1 branch=$2
	if [[ "$DRY_RUN" == 1 && "${GIT_REMOTE_BASE:-https://github.com/}" == https://github.com/ ]]; then
		log "DRY RUN: would push $(git -C "$dir" rev-parse --short HEAD) to $branch"
		return
	fi
	git_with_token -C "$dir" push -q --force origin "HEAD:refs/heads/$branch"
}

# open_pr <owner/repo> <branch> <title> <body-file>: opens a pull request into main, or updates the
# title and description of the one already open from that branch. Prints its URL.
open_pr() {
	local repo=$1 branch=$2 title=$3 body=$4 number
	if [[ "$DRY_RUN" == 1 ]]; then
		log "DRY RUN: would open a pull request in $repo from $branch: $title"
		log "----- description -----"
		cat "$body" >&2
		log "-----------------------"
		echo "(dry run)"
		return
	fi
	number="$(gh api "repos/$repo/pulls?state=open&head=${repo%%/*}:$branch" --jq '.[0].number // empty')"
	if [[ -n "$number" ]]; then
		gh api -X PATCH "repos/$repo/pulls/$number" -f title="$title" -F body=@"$body" --jq .html_url
	else
		gh api -X POST "repos/$repo/pulls" -f title="$title" -f head="$branch" -f base=main \
			-F body=@"$body" --jq .html_url
	fi
}

# True when a branch name belongs to a pull request this sync opened, so merging it starts no
# new sync and no port, and the two repositories can't loop.
is_sync_branch() {
	case "$1" in
	sync/* | port/*) return 0 ;;
	*) return 1 ;;
	esac
}
