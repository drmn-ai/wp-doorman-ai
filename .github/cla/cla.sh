#!/usr/bin/env bash
# The contributor agreement (CLA.md) check for this repository.
#
#   cla.sh check <pr>                  Sets the "Contributor agreement" status on the pull request's latest
#                                      commit, and keeps one comment on it listing who still has to sign.
#   cla.sh sign <pr>                   Records the signature in the comment that started this run (COMMENT_BODY,
#                                      COMMENTER, COMMENTER_ID, COMMENT_URL), then checks the pull request again
#                                      and releases any held pull request that is now fully signed.
#   cla.sh guard <pr> [pr.json commits.json]
#                                      For the sync to doorman-server: exits 0 when everyone on the merged pull
#                                      request signed or is exempt, 3 when not. On 3 it labels the pull request
#                                      cla-hold and comments why it wasn't ported. The two files replace the
#                                      GitHub API in tests.
#   cla.sh held-widget                 Prints merged pull requests labeled cla-hold that changed the widget files.
#
# Signatures live in signatures.json on the cla-signatures branch of this repository, so nothing outside
# GitHub is involved. Who is exempt: logins ending in [bot], and the logins and commit emails in allowlist.txt.
set -euo pipefail
cla_here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=../sync/common.sh
source "$cla_here/../sync/common.sh"

REPO="${CLA_REPO:-${GITHUB_REPOSITORY:-$PLUGIN_REPO}}"
CLA_VERSION=1
SIGN_PHRASE="I have read the Contributor License Agreement and I hereby sign it"
SIGNATURES_BRANCH=cla-signatures
STATUS_CONTEXT="Contributor agreement"
HOLD_LABEL=cla-hold
CHECK_MARKER="<!-- doorman-cla -->"
HOLD_MARKER="<!-- doorman-cla-hold -->"
ALLOWLIST="${CLA_ALLOWLIST:-$cla_here/allowlist.txt}"
SERVER_URL="${GITHUB_SERVER_URL:-https://github.com}"
CLA_URL="$SERVER_URL/$REPO/blob/main/CLA.md"
CONTRIBUTING_URL="$SERVER_URL/$REPO/blob/main/CONTRIBUTING.md"

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

# Checks out the signatures branch into $work/sig (empty list when the branch doesn't exist yet).
sig_checkout() {
	local dir="$work/sig" heads
	rm -rf "$dir"
	git init -q --object-format="${CLA_OBJECT_FORMAT:-sha256}" -b "$SIGNATURES_BRANCH" "$dir"
	git -C "$dir" remote add origin "${GIT_REMOTE_BASE:-https://github.com/}${REPO}.git"
	git -C "$dir" config user.name "Doorman contributor agreement"
	git -C "$dir" config user.email "41898282+github-actions[bot]@users.noreply.github.com"
	# A failed lookup stops here, so a network or access problem never reads as "nobody signed".
	heads="$(git_with_token -C "$dir" ls-remote --heads origin "refs/heads/$SIGNATURES_BRANCH")"
	if [[ -n "$heads" ]]; then
		git_with_token -C "$dir" fetch -q --depth 1 origin "refs/heads/$SIGNATURES_BRANCH"
		git -C "$dir" reset -q --hard FETCH_HEAD
	fi
	[[ -f "$dir/signatures.json" ]] || echo '{"signatures": []}' >"$dir/signatures.json"
}

# unsigned <pr.json> <commits.json> <signatures.json>: a JSON array of the people on the pull request who
# haven't signed this version of the agreement and aren't exempt. Each is {login, id} or, for a commit whose
# email isn't linked to a GitHub account, {name, email}.
unsigned() {
	jq -n --slurpfile pr "$1" --slurpfile commits "$2" --slurpfile sig "$3" \
		--rawfile allow "$ALLOWLIST" --arg v "$CLA_VERSION" '
		($allow | split("\n") | map(sub("#.*$"; "") | gsub("^\\s+|\\s+$"; "") | ascii_downcase)
			| map(select(. != ""))) as $allow
		| ($sig[0].signatures // [] | map(select((.cla_version | tostring) == $v))) as $signed
		| def allowed($x): ($x | ascii_downcase) as $y | any($allow[]; . == $y);
		  def exempt: if .login then (.login | endswith("[bot]")) or allowed(.login)
		              else allowed(.email // "") end;
		  def signed: . as $p | .login and any($signed[];
		              (.id != null and .id == $p.id) or ((.login | ascii_downcase) == ($p.login | ascii_downcase)));
		[ ($pr[0].user // empty | {login, id}),
		  (($commits | add // []) | .[] |
		   if .author.login then {login: .author.login, id: .author.id}
		   else {name: .commit.author.name, email: .commit.author.email} end) ]
		| unique_by(if .login then "l:" + (.login | ascii_downcase) else "e:" + (.email // "" | ascii_downcase) end)
		| map(select((exempt or signed) | not))'
}

# Fetches the pull request and its commits into $work, unless test files are given.
load_pr() {
	local number=$1 pr_file=${2:-} commits_file=${3:-}
	if [[ -n "$pr_file" ]]; then
		cp "$pr_file" "$work/pr.json"
		if [[ -n "$commits_file" && -f "$commits_file" ]]; then cp "$commits_file" "$work/commits.json"; else echo '[]' >"$work/commits.json"; fi
	else
		gh api "repos/$REPO/pulls/$number" >"$work/pr.json"
		gh api --paginate "repos/$REPO/pulls/$number/commits" >"$work/commits.json"
	fi
}

# One line per person, for comments and summaries.
people_lines() { # <unsigned.json> <prefix>
	jq -r --arg p "$2" '.[] | if .login then "\($p)@\(.login)"
		else "\($p)\(.name // "Someone") (the commit email isn'"'"'t linked to a GitHub account: add that email to your GitHub account, or re-author the commit, then sign)" end' "$1"
}
people_inline() { # <unsigned.json>
	jq -r 'map(if .login then "@" + .login else (.name // "someone") end) | join(", ")' "$1"
}

# upsert_comment <pr> <marker> <body-file|""> : updates the comment that carries the marker, or posts one.
# With an empty body file it only updates an existing comment, and posts nothing new.
upsert_comment() {
	local number=$1 marker=$2 body=$3 update_only=${4:-0} id
	id="$(gh api --paginate "repos/$REPO/issues/$number/comments" \
		--jq ".[] | select(.body | contains(\"$marker\")) | .id" | head -n 1)"
	if [[ -n "$id" ]]; then
		gh api -X PATCH "repos/$REPO/issues/comments/$id" -F body=@"$body" >/dev/null
	elif [[ "$update_only" != 1 ]]; then
		gh api -X POST "repos/$REPO/issues/$number/comments" -F body=@"$body" >/dev/null
	fi
}

cmd_check() {
	local number=$1 sha count
	load_pr "$number"
	if [[ "$(jq -r .state "$work/pr.json")" != open ]]; then
		log "#$number is closed, so there is nothing to check."
		return 0
	fi
	sig_checkout
	unsigned "$work/pr.json" "$work/commits.json" "$work/sig/signatures.json" >"$work/unsigned.json"
	sha="$(jq -r .head.sha "$work/pr.json")"
	count="$(jq length "$work/unsigned.json")"
	if [[ "$count" == 0 ]]; then
		gh api -X POST "repos/$REPO/statuses/$sha" -f state=success -f context="$STATUS_CONTEXT" \
			-f description="Everyone on this pull request has signed" -f target_url="$CLA_URL" >/dev/null
		{
			echo "$CHECK_MARKER"
			echo "Everyone on this pull request has signed the [Contributor License Agreement]($CLA_URL). Thank you."
		} >"$work/comment.md"
		# Pull requests that never needed a signature get no comment.
		upsert_comment "$number" "$CHECK_MARKER" "$work/comment.md" 1
		summary "#$number: everyone has signed or is exempt."
		return 0
	fi
	gh api -X POST "repos/$REPO/statuses/$sha" -f state=failure -f context="$STATUS_CONTEXT" \
		-f description="$count contributor(s) still need to sign the agreement" -f target_url="$CLA_URL" >/dev/null
	{
		echo "$CHECK_MARKER"
		echo "Thank you for your pull request. Before it can be merged, each person below needs to sign the"
		echo "[Contributor License Agreement]($CLA_URL) once:"
		echo
		people_lines "$work/unsigned.json" "- "
		echo
		echo "To sign, read the agreement, then post this exact comment on this pull request:"
		echo
		echo '```'
		echo "$SIGN_PHRASE"
		echo '```'
		echo
		echo "You sign once, and it covers your later pull requests to this repository. [CONTRIBUTING.md]($CONTRIBUTING_URL)"
		echo "explains why it's needed."
	} >"$work/comment.md"
	upsert_comment "$number" "$CHECK_MARKER" "$work/comment.md"
	summary "#$number: still to sign: $(people_inline "$work/unsigned.json")."
}

# True when the comment is the signing phrase, allowing quoting, a final period and other spacing or case.
is_signature() {
	local body
	body="$(printf '%s' "$1" | tr '\r\n' '  ' | sed -E 's/`//g; s/^[[:space:]>]*//; s/[[:space:].]*$//; s/[[:space:]]+/ /g')"
	[[ "${body,,}" == "${SIGN_PHRASE,,}" ]]
}

cmd_sign() {
	local number=$1 attempt now
	: "${COMMENT_BODY:?}" "${COMMENTER:?}" "${COMMENTER_ID:?}" "${COMMENT_URL:?}"
	if ! is_signature "$COMMENT_BODY"; then
		log "The comment isn't the signing phrase, so nothing was recorded."
		return 0
	fi
	now="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
	for attempt in 1 2 3 4 5; do
		sig_checkout
		if jq -e --argjson id "$COMMENTER_ID" --arg v "$CLA_VERSION" \
			'.signatures | any((.id == $id) and ((.cla_version | tostring) == $v))' "$work/sig/signatures.json" >/dev/null; then
			summary "@$COMMENTER had already signed version $CLA_VERSION."
			break
		fi
		jq --arg login "$COMMENTER" --argjson id "$COMMENTER_ID" --arg v "$CLA_VERSION" --arg at "$now" \
			--argjson pr "$number" --arg url "$COMMENT_URL" --arg repo "$REPO" \
			'.signatures += [{login: $login, id: $id, cla_version: $v, signed_at: $at, repo: $repo, pull_request: $pr, comment_url: $url}]' \
			"$work/sig/signatures.json" >"$work/sig/next.json"
		mv "$work/sig/next.json" "$work/sig/signatures.json"
		git -C "$work/sig" add signatures.json
		git -C "$work/sig" commit -q -m "Record @$COMMENTER's signature of the contributor agreement (version $CLA_VERSION)" \
			-m "Signed in $COMMENT_URL"
		if [[ "$DRY_RUN" == 1 && "${GIT_REMOTE_BASE:-https://github.com/}" == https://github.com/ ]]; then
			log "DRY RUN: would record @$COMMENTER's signature"
			break
		fi
		# No force: if another signature landed first, fetch it and try again.
		if git_with_token -C "$work/sig" push -q origin "HEAD:refs/heads/$SIGNATURES_BRANCH"; then
			summary "Recorded @$COMMENTER's signature (version $CLA_VERSION)."
			break
		fi
		if [[ "$attempt" == 5 ]]; then
			summary "Couldn't record @$COMMENTER's signature after 5 tries."
			return 1
		fi
		sleep $((attempt * 2))
	done
	cmd_check "$number"
	release_holds
}

cmd_guard() {
	local number=$1
	load_pr "$number" "${2:-}" "${3:-}"
	sig_checkout
	unsigned "$work/pr.json" "$work/commits.json" "$work/sig/signatures.json" >"$work/unsigned.json"
	if [[ "$(jq length "$work/unsigned.json")" == 0 ]]; then
		return 0
	fi
	local verb="hasn't"
	[[ "$(jq length "$work/unsigned.json")" == 1 ]] || verb="haven't"
	summary "#$number: not ported to doorman-server, because $(people_inline "$work/unsigned.json") $verb signed the contributor agreement. It's labeled $HOLD_LABEL until they do."
	{
		echo "$HOLD_MARKER"
		echo "This pull request wasn't copied or ported to doorman-server, because these contributors haven't signed the"
		echo "[Contributor License Agreement]($CLA_URL) yet:"
		echo
		people_lines "$work/unsigned.json" "- "
		echo
		echo "doorman-server is licensed under Apache 2.0, and code licensed under the GPL can only move there with"
		echo "its author's permission, which the agreement gives. Once everyone above has signed (by commenting"
		echo "\`$SIGN_PHRASE\` on any pull request here), the $HOLD_LABEL label comes off, and the port can be run"
		echo "from the Actions tab: **Sync to doorman-server**, **Run workflow**, with pull request number $number."
		echo
		echo "If this pull request changed the widget files, the widget sync to doorman-server also waits until then."
	} >"$work/hold.md"
	if [[ "$DRY_RUN" == 1 ]]; then
		log "DRY RUN: would label #$number $HOLD_LABEL and comment:"
		cat "$work/hold.md" >&2
		return 3
	fi
	gh api -X POST "repos/$REPO/issues/$number/labels" -f "labels[]=$HOLD_LABEL" >/dev/null ||
		log "Couldn't label #$number $HOLD_LABEL."
	upsert_comment "$number" "$HOLD_MARKER" "$work/hold.md" || log "Couldn't comment on #$number."
	return 3
}

# Merged pull requests labeled cla-hold.
held_prs() {
	gh api --paginate "repos/$REPO/pulls?state=closed&per_page=100" \
		--jq ".[] | select(.merged_at != null and any(.labels[]; .name == \"$HOLD_LABEL\")) | .number"
}

# A failed lookup stops with an error, so it never reads as "nothing is held".
cmd_held_widget() {
	local number list files
	list="$(held_prs)"
	for number in $list; do
		files="$(gh api --paginate "repos/$REPO/pulls/$number/files" --jq '.[].filename')"
		if grep -Eq '^assets/(widget|mic-worklet)\.js$' <<<"$files"; then
			echo "$number"
		fi
	done
}

# After a signature: takes the label off every held pull request whose people have now all signed.
release_holds() {
	local number
	for number in $(held_prs); do
		load_pr "$number"
		unsigned "$work/pr.json" "$work/commits.json" "$work/sig/signatures.json" >"$work/unsigned.json"
		[[ "$(jq length "$work/unsigned.json")" == 0 ]] || continue
		gh api -X DELETE "repos/$REPO/issues/$number/labels/$HOLD_LABEL" >/dev/null || true
		{
			echo "$HOLD_MARKER"
			echo "Everyone on this pull request has now signed the [Contributor License Agreement]($CLA_URL), and the"
			echo "$HOLD_LABEL label is off. To port it to doorman-server, open the Actions tab, pick **Sync to"
			echo "doorman-server**, and press **Run workflow** with pull request number $number."
		} >"$work/hold.md"
		upsert_comment "$number" "$HOLD_MARKER" "$work/hold.md" || true
		summary "#$number: everyone has signed now, so $HOLD_LABEL came off."
	done
}

case "${1:-}" in
check) cmd_check "$2" ;;
sign) cmd_sign "$2" ;;
guard) cmd_guard "$2" "${3:-}" "${4:-}" ;;
held-widget) cmd_held_widget ;;
*)
	log "Usage: cla.sh <check|sign|guard|held-widget> [pull-request-number]"
	exit 2
	;;
esac
