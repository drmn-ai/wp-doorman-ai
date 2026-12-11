#!/usr/bin/env bash
# Offline test of the sync scripts: local bare copies of both repositories, a stand-in for Claude Code,
# and no GitHub calls. Pull requests are printed, not opened.
#   .github/sync/test.sh <plugin-checkout> <server-checkout>
set -uo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
plugin_src="$(cd "$1" && pwd)" server_src="$(cd "$2" && pwd)"
t="$(mktemp -d)"
export GIT_REMOTE_BASE="$t/remotes/" DRY_RUN=1 PATH="$t/bin:$PATH" FAKE_GH="$t/gh"
mkdir -p "$t/remotes/drmn-ai" "$t/bin" "$FAKE_GH"
# Stand-in for `gh api` (the contributor agreement checks): no held pull requests unless a test adds one.
cp "$here/../cla/fake-gh" "$t/bin/gh"
held_list="$FAKE_GH/repos_drmn-ai_wp-doorman-ai_pulls_state_closed_per_page_100.json"
echo '[]' >"$held_list"
git clone -q --bare "$plugin_src" "$t/remotes/drmn-ai/wp-doorman-ai.git"
git clone -q --bare "$server_src" "$t/remotes/drmn-ai/doorman-server.git"
# The plugin's main as GitHub has it, not the local branch.
if git -C "$plugin_src" rev-parse -q --verify origin/main >/dev/null; then
	git -C "$t/remotes/drmn-ai/wp-doorman-ai.git" update-ref refs/heads/main "$(git -C "$plugin_src" rev-parse origin/main)"
fi

# Stand-in for Claude Code: FAKE_CLAUDE says what it does.
cat >"$t/bin/claude" <<'FAKE'
#!/usr/bin/env bash
prompt="$2"
out="$(grep -o '/[^ ]*/out/title.txt' <<<"$prompt" | head -n 1 | sed 's|/title.txt||')"
[[ -n "${GH_TOKEN:-}" ]] && { echo "fake claude: GH_TOKEN leaked into Claude's environment"; exit 9; }
case "$FAKE_CLAUDE" in
ts) printf '\n// Ported reply rule.\nexport const PORTED_RULE = true;\n' >>src/core/brain.ts
	echo "Keep replies to one question at a time" >"$out/title.txt"
	printf 'Before: the assistant could ask two questions at once.\n\nAfter: it asks one.\n' >"$out/body.md" ;;
php) printf '\n// <?php echo $wpdb->prefix;\n' >>src/core/brain.ts
	echo "Leaky port" >"$out/title.txt"; echo "Before: x. After: y." >"$out/body.md" ;;
key) printf '\nexport const K = 1;\n' >>src/core/brain.ts
	echo "Port with a key" >"$out/title.txt"; echo "Use xai-abcdefghijklmnopqrstuvwxyz0123 to test." >"$out/body.md" ;;
outside) mkdir -p .github/workflows && echo "on: push" >.github/workflows/evil.yml
	echo "Adds a workflow" >"$out/title.txt"; echo "Before: x. After: y." >"$out/body.md" ;;
skip) echo "The change only adds a WordPress admin notice; the server has no admin screens." >"$out/skip.md" ;;
phpport) printf '\n// Ported from the server.\n' >>src/Core/ChatBrain.php
	echo "Port the server change" >"$out/title.txt"; echo "Before: x. After: y." >"$out/body.md" ;;
esac
echo "fake claude: $FAKE_CLAUDE"
FAKE
chmod +x "$t/bin/claude"

fresh() {
	rm -rf "$t/plugin" "$t/server"
	(
		source "$here/common.sh"
		clone_repo drmn-ai/wp-doorman-ai "$t/plugin" sha256
		clone_repo drmn-ai/doorman-server "$t/server" sha1
	) 2>/dev/null
}
fixture() { # fixture <number> <head-ref> <files...>
	local d="$t/fx/$1"
	mkdir -p "$d"
	jq -n --argjson n "$1" --arg ref "$2" \
		'{number: $n, merged: true, merged_at: "2026-12-09T03:00:00Z", title: "Example change", body: "Example.", head: {ref: $ref}, labels: []}' >"$d/pr.json"
	shift 2
	printf '%s\n' "$@" >"$d/files.txt"
	echo "diff --git a/x b/x" >"$d/source.diff"
	echo "$d"
}
unsigned_fixture() { # unsigned_fixture <number> <files...>: a merged pull request from someone who hasn't signed
	local d
	d="$(fixture "$1" outsider/feature "${@:2}" | tail -n 1)"
	jq '.user = {login: "outsider", id: 4242}' "$d/pr.json" >"$d/pr.tmp" && mv "$d/pr.tmp" "$d/pr.json"
	echo '[{"author": {"login": "outsider", "id": 4242}, "commit": {"author": {"name": "Outsider", "email": "o@example.com"}}}]' >"$d/commits.json"
	echo "$d"
}
pass=0 fail=0
check() { # check <name> <expected-exit> <expected-text> <command...>
	local name=$1 want=$2 text=$3 got output
	shift 3
	output="$("$@" 2>&1)"
	got=$?
	if [[ "$got" == "$want" && "$output" == *"$text"* ]]; then
		pass=$((pass + 1)); echo "ok   $name"
	else
		fail=$((fail + 1)); echo "FAIL $name (exit $got)"; echo "$output" | sed 's/^/     /'
	fi
}
branch_exists() { git -C "$t/remotes/drmn-ai/$1.git" rev-parse -q --verify "refs/heads/$2" >/dev/null; }

fresh
if cmp -s "$t/plugin/assets/widget.js" "$t/server/public/assets/widget.js"; then
	echo "note: widget.js already matches; the first check expects a difference"
fi
check "widget: plugin's newer widget opens a server pull request" 0 "pull request (dry run)" \
	"$here/widget.sh" to-server "$t/plugin" "$t/server"
git -C "$t/remotes/drmn-ai/doorman-server.git" update-ref refs/heads/main refs/heads/sync/widget-from-plugin
fresh
check "widget: after that merge, nothing syncs back" 0 "already the same" \
	"$here/widget.sh" to-plugin "$t/plugin" "$t/server"
check "widget: and nothing syncs forward again" 0 "already the same" \
	"$here/widget.sh" to-server "$t/plugin" "$t/server"

fresh
check "port: a plugin change becomes a server pull request" 0 "ported, pull request" \
	env FAKE_CLAUDE=ts PORT_FIXTURE_DIR="$(fixture 101 claude/reply-rule src/Core/ChatBrain.php)" \
	"$here/port.sh" to-server 101 "$t/plugin" "$t/server"
branch_exists doorman-server port/plugin-pr-101 && echo "     pushed port/plugin-pr-101"
fresh
check "port: the same pull request isn't ported twice" 0 "already exists" \
	env FAKE_CLAUDE=ts PORT_FIXTURE_DIR="$(fixture 101 claude/reply-rule src/Core/ChatBrain.php)" \
	"$here/port.sh" to-server 101 "$t/plugin" "$t/server"
fresh
check "port: PHP headed for the public server is held back" 1 "PHP from the private plugin" \
	env FAKE_CLAUDE=php PORT_FIXTURE_DIR="$(fixture 102 claude/x src/Core/ChatBrain.php)" \
	"$here/port.sh" to-server 102 "$t/plugin" "$t/server"
branch_exists doorman-server port/plugin-pr-102 && echo "     FAIL: port/plugin-pr-102 was pushed"
fresh
check "port: something that looks like a key is held back" 1 "looks like a key" \
	env FAKE_CLAUDE=key PORT_FIXTURE_DIR="$(fixture 103 claude/x src/Core/ChatBrain.php)" \
	"$here/port.sh" to-server 103 "$t/plugin" "$t/server"
fresh
check "port: files outside code and tests are held back" 1 "outside the allowed paths" \
	env FAKE_CLAUDE=outside PORT_FIXTURE_DIR="$(fixture 104 claude/x src/Core/ChatBrain.php)" \
	"$here/port.sh" to-server 104 "$t/plugin" "$t/server"
fresh
check "port: Claude can say nothing applies" 0 "nothing to port" \
	env FAKE_CLAUDE=skip PORT_FIXTURE_DIR="$(fixture 105 claude/x src/WordPress/Admin.php)" \
	"$here/port.sh" to-server 105 "$t/plugin" "$t/server"
check "port: a sync pull request is never ported back" 0 "opened by this sync" \
	env FAKE_CLAUDE=ts PORT_FIXTURE_DIR="$(fixture 106 port/server-pr-7 src/Core/ChatBrain.php)" \
	"$here/port.sh" to-server 106 "$t/plugin" "$t/server"
check "port: a widget-only change is left to the widget sync" 0 "nothing to port" \
	env FAKE_CLAUDE=ts PORT_FIXTURE_DIR="$(fixture 107 claude/x assets/widget.js)" \
	"$here/port.sh" to-server 107 "$t/plugin" "$t/server"
fresh
check "port: a change from someone who hasn't signed the contributor agreement is held" 0 "hasn't signed the contributor agreement" \
	env FAKE_CLAUDE=ts PORT_FIXTURE_DIR="$(unsigned_fixture 108 src/Core/ChatBrain.php)" \
	"$here/port.sh" to-server 108 "$t/plugin" "$t/server"
branch_exists doorman-server port/plugin-pr-108 && echo "     FAIL: port/plugin-pr-108 was pushed"
echo '[{"number": 108, "merged_at": "x", "labels": [{"name": "cla-hold"}]}]' >"$held_list"
echo '[{"filename": "assets/widget.js"}]' >"$FAKE_GH/repos_drmn-ai_wp-doorman-ai_pulls_108_files.json"
check "widget: a held widget change waits for the signature" 0 "Widget files not synced: #108" \
	"$here/widget.sh" to-server "$t/plugin" "$t/server"
echo '[]' >"$held_list"
fresh
check "port: a server change becomes a plugin pull request" 0 "ported, pull request" \
	env FAKE_CLAUDE=phpport PORT_FIXTURE_DIR="$(fixture 7 feature/x src/core/brain.ts)" \
	"$here/port.sh" to-plugin 7 "$t/plugin" "$t/server"
branch_exists wp-doorman-ai port/server-pr-7 && echo "     pushed port/server-pr-7"

echo "$pass passed, $fail failed"
rm -rf "$t"
[[ "$fail" == 0 ]]
