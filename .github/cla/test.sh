#!/usr/bin/env bash
# Offline test of the contributor agreement scripts: a local bare copy of this repository holds the
# signatures branch, and a stand-in for `gh api` answers from files and logs writes instead of sending them.
#   .github/cla/test.sh <plugin-checkout>
set -uo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
plugin_src="$(cd "$1" && pwd)"
t="$(mktemp -d)"
repo=drmn-ai/wp-doorman-ai
remote="$t/remotes/$repo.git"
export GIT_REMOTE_BASE="$t/remotes/" DRY_RUN=0 PATH="$t/bin:$PATH" FAKE_GH="$t/gh" CLA_REPO=$repo
export GITHUB_REPOSITORY=$repo GITHUB_STEP_SUMMARY=""
mkdir -p "$t/remotes/drmn-ai" "$t/bin" "$FAKE_GH"
git clone -q --bare "$plugin_src" "$remote"
cp "$here/fake-gh" "$t/bin/gh"
cla="$here/cla.sh"

answer() { # answer <path> <json>
	printf '%s\n' "$2" >"$FAKE_GH/$(sed 's|[/?&=]|_|g' <<<"$1").json"
}
pr() { # pr <number> <state> <author-login> <author-id> [merged]
	answer "repos/$repo/pulls/$1" "$(jq -n --argjson n "$1" --arg s "$2" --arg l "$3" --argjson id "$4" --arg m "${5:-}" \
		'{number: $n, state: $s, merged: ($m != ""), merged_at: (if $m != "" then "2026-12-11T00:00:00Z" else null end),
		  user: {login: $l, id: $id}, head: {sha: "aaaa\($n)", ref: "feature/\($n)"}, labels: []}')"
	answer "repos/$repo/issues/$1/comments" '[]'
}
commits() { # commits <number> <json-array>
	answer "repos/$repo/pulls/$1/commits" "$2"
}
by_login() { jq -n --arg l "$1" --argjson id "$2" '{author: {login: $l, id: $id}, commit: {author: {name: $l, email: "\($l)@example.com"}}}'; }
by_email() { jq -n --arg n "$1" --arg e "$2" '{author: null, commit: {author: {name: $n, email: $e}}}'; }
writes() { cat "$FAKE_GH/writes.log" 2>/dev/null; }
reset_writes() { rm -f "$FAKE_GH/writes.log"; }
signatures() { git -C "$remote" show "refs/heads/cla-signatures:signatures.json" 2>/dev/null; }

pass=0 fail=0
ok() { pass=$((pass + 1)); echo "ok   $1"; }
bad() { fail=$((fail + 1)); echo "FAIL $1"; [[ -n "${2:-}" ]] && echo "$2" | sed 's/^/     /'; }
expect() { # expect <name> <expected-exit> <text-in-output-or-writes> <command...>
	local name=$1 want=$2 text=$3 got output
	shift 3
	reset_writes
	output="$("$@" 2>&1)"
	got=$?
	output+=$'\n'"$(writes)"
	if [[ "$got" == "$want" && "$output" == *"$text"* ]]; then ok "$name"; else bad "$name (exit $got)" "$output"; fi
}
expect_no_write() { # expect_no_write <name> <text>
	if [[ "$(writes)" == *"$2"* ]]; then bad "$1" "$(writes)"; else ok "$1"; fi
}

# An outside contributor's pull request.
pr 12 open alice 501
commits 12 "[$(by_login alice 501)]"
expect "check: an outside contributor who hasn't signed fails the status" 0 "state=failure" "$cla" check 12
[[ "$(writes)" == *"POST repos/$repo/issues/12/comments"* && "$(writes)" == *"- @alice"* &&
	"$(writes)" == *"I have read the Contributor License Agreement and I hereby sign it"* ]] &&
	ok "check: and comments with who has to sign and the exact phrase" || bad "check: comment" "$(writes)"

# The owner's pull request with commits Claude Code made.
pr 13 open arnaudbud 9001
commits 13 "[$(by_email Claude noreply@anthropic.com), $(by_login arnaudbud 9001)]"
expect "check: the owner's pull request with Claude's commits passes" 0 "state=success" "$cla" check 13
expect_no_write "check: and gets no comment" "issues/13/comments"

# A bot's pull request.
pr 14 open 'dependabot[bot]' 49699333
commits 14 "[$(by_login 'dependabot[bot]' 49699333)]"
expect "check: a bot's pull request passes" 0 "state=success" "$cla" check 14

# A commit whose email isn't linked to any GitHub account, on the owner's pull request.
pr 15 open arnaudbud 9001
commits 15 "[$(by_email 'Bob Jones' bob@example.com)]"
expect "check: a commit from an unlinked email still needs a signature" 0 "Bob Jones (the commit email isn't linked" "$cla" check 15

# Signing.
expect "sign: any other comment records nothing" 0 "isn't the signing phrase" \
	env COMMENT_BODY="I have read the Contributor License Agreement, looks fine" COMMENTER=alice COMMENTER_ID=501 \
	COMMENT_URL=https://example.test/c/1 "$cla" sign 12
[[ -z "$(signatures)" ]] && ok "sign: and no signatures branch exists yet" || bad "sign: branch exists" "$(signatures)"

answer "repos/$repo/issues/12/comments" '[{"id": 77, "body": "<!-- doorman-cla -->\nThank you"}]'
answer "repos/$repo/pulls?state=closed&per_page=100" '[]'
expect "sign: the phrase, quoted, with a period, records the signature" 0 "Recorded @alice's signature" \
	env COMMENT_BODY="> I have read the contributor license agreement and I hereby sign it." COMMENTER=alice COMMENTER_ID=501 \
	COMMENT_URL=https://example.test/c/2 "$cla" sign 12
[[ "$(signatures | jq -r '.signatures[0] | "\(.login) \(.id) \(.cla_version) \(.pull_request)"')" == "alice 501 1 12" ]] &&
	ok "sign: signatures.json on the cla-signatures branch has alice" || bad "sign: signatures.json" "$(signatures)"
[[ "$(writes)" == *"state=success"* && "$(writes)" == *"PATCH repos/$repo/issues/comments/77"* ]] &&
	ok "sign: the status turns green and the comment says thank you" || bad "sign: recheck" "$(writes)"

before="$(git -C "$remote" rev-parse refs/heads/cla-signatures)"
expect "sign: signing twice is fine" 0 "had already signed" \
	env COMMENT_BODY="I have read the Contributor License Agreement and I hereby sign it" COMMENTER=alice COMMENTER_ID=501 \
	COMMENT_URL=https://example.test/c/3 "$cla" sign 12
[[ "$(git -C "$remote" rev-parse refs/heads/cla-signatures)" == "$before" ]] && ok "sign: and adds no second record" || bad "sign: second record"

# A signature matches by account id, so a renamed account stays signed.
pr 16 open alice-renamed 501
commits 16 "[$(by_login alice-renamed 501)]"
expect "check: a renamed account still counts as signed" 0 "state=success" "$cla" check 16

# The sync guard.
pr 20 closed carol 777 merged
commits 20 "[$(by_login carol 777)]"
expect "guard: a merged pull request from someone unsigned is held" 3 "signed the contributor agreement" "$cla" guard 20
[[ "$(writes)" == *"POST repos/$repo/issues/20/labels"*"labels[]=cla-hold"* && "$(writes)" == *"<!-- doorman-cla-hold -->"* ]] &&
	ok "guard: it's labeled cla-hold and gets a comment saying why" || bad "guard: label and comment" "$(writes)"
expect "guard: dry run writes nothing" 3 "DRY RUN: would label #20" env DRY_RUN=1 "$cla" guard 20
expect_no_write "guard: (no write)" "labels"

pr 21 closed alice 501 merged
commits 21 "[$(by_login alice 501), $(by_email Claude noreply@anthropic.com)]"
expect "guard: a merged pull request from someone who signed passes" 0 "" "$cla" guard 21
expect_no_write "guard: and isn't labeled" "labels"

# Held pull requests and the widget.
pr 22 closed dave 888 merged
answer "repos/$repo/pulls?state=closed&per_page=100" \
	'[{"number": 20, "merged_at": "x", "labels": [{"name": "cla-hold"}]},
	  {"number": 22, "merged_at": "x", "labels": [{"name": "cla-hold"}]},
	  {"number": 21, "merged_at": "x", "labels": []}]'
answer "repos/$repo/pulls/20/files" '[{"filename": "assets/widget.js"}, {"filename": "src/Core/ChatBrain.php"}]'
answer "repos/$repo/pulls/22/files" '[{"filename": "src/Core/ChatBrain.php"}]'
expect "held-widget: lists the held pull request that changed the widget" 0 "20" "$cla" held-widget
[[ "$("$cla" held-widget 2>/dev/null)" == 20 ]] && ok "held-widget: and only that one" || bad "held-widget: list" "$("$cla" held-widget 2>&1)"
rm "$FAKE_GH/repos_drmn-ai_wp-doorman-ai_pulls_20_files.json"
expect "held-widget: a failed lookup is an error, not \"nothing held\"" 1 "no answer" "$cla" held-widget

# Signing releases held pull requests that are now fully signed.
answer "repos/$repo/pulls/20/files" '[{"filename": "assets/widget.js"}]'
commits 22 "[$(by_login dave 888)]"
expect "sign: carol signs, and her held pull request is released" 0 "#20: everyone has signed now" \
	env COMMENT_BODY="I have read the Contributor License Agreement and I hereby sign it" COMMENTER=carol COMMENTER_ID=777 \
	COMMENT_URL=https://example.test/c/4 "$cla" sign 12
[[ "$(writes)" == *"DELETE repos/$repo/issues/20/labels/cla-hold"* ]] && ok "sign: the cla-hold label comes off #20" || bad "release" "$(writes)"
expect_no_write "sign: dave's #22 stays held" "issues/22/labels"

echo "$pass passed, $fail failed"
rm -rf "$t"
[[ "$fail" == 0 ]]
