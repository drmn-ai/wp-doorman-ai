#!/usr/bin/env bash
# widget.sh <to-server|to-plugin> <plugin-dir> <server-dir>
#
# Copies widget.js and mic-worklet.js from one checkout's main to the other and opens (or updates)
# one pull request with them. Does nothing when the files already match, which is what stops a
# merged sync pull request from starting a sync back.
#   plugin: assets/<file>    server: public/assets/<file>
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=common.sh
source "$here/common.sh"

direction=$1
plugin_dir="$(cd "$2" && pwd)" server_dir="$(cd "$3" && pwd)"

case "$direction" in
to-server)
	from_dir=$plugin_dir from_prefix=assets
	to_dir=$server_dir to_prefix=public/assets to_repo=$SERVER_REPO
	branch=sync/widget-from-plugin
	from_name="the WordPress plugin"
	;;
to-plugin)
	from_dir=$server_dir from_prefix=public/assets
	to_dir=$plugin_dir to_prefix=assets to_repo=$PLUGIN_REPO
	branch=sync/widget-from-server
	from_name="doorman-server"
	;;
*)
	log "Usage: widget.sh <to-server|to-plugin> <plugin-dir> <server-dir>"
	exit 2
	;;
esac

# A widget change from someone who hasn't signed CLA.md stays out of the Apache-licensed server, and the
# widget sync copies whole files, so it waits while any such pull request is held.
if [[ "$direction" == to-server ]]; then
	held="$(CLA_REPO=$PLUGIN_REPO "$here/../cla/cla.sh" held-widget)"
	if [[ -n "$held" ]]; then
		summary "Widget files not synced: $(printf '#%s ' $held)changed them, and someone on it hasn't signed the contributor agreement (label cla-hold)."
		exit 0
	fi
fi

changed=()
for file in "${WIDGET_FILES[@]}"; do
	if ! cmp -s "$from_dir/$from_prefix/$file" "$to_dir/$to_prefix/$file"; then
		cp "$from_dir/$from_prefix/$file" "$to_dir/$to_prefix/$file"
		changed+=("$file")
	fi
done

if [[ ${#changed[@]} -eq 0 ]]; then
	summary "Widget files: already the same in both repositories, so no pull request."
	exit 0
fi

source_commit="$(git -C "$from_dir" rev-parse --short=12 HEAD)"
git -C "$to_dir" add -- "${changed[@]/#/$to_prefix/}"
git -C "$to_dir" commit -q -m "Sync widget files from $from_name" \
	-m "Copied ${changed[*]} from $from_name's main branch at $source_commit."
push_branch "$to_dir" "$branch"

body="$(mktemp)"
{
	echo "Before: \`${changed[*]}\` in this repository differed from $from_name's main branch."
	echo
	echo "After: they match $from_name at commit \`$source_commit\`."
	echo
	echo "The sync workflow copied the files as they are. Look at the diff before you merge: it replaces"
	echo "whatever this repository had, including a change here that hasn't reached $from_name yet."
	echo "Merging starts no sync back, because the files then match."
} >"$body"
url="$(open_pr "$to_repo" "$branch" "Sync widget files from $from_name" "$body")"
summary "Widget files: ${changed[*]} differed, pull request $url"
