#!/usr/bin/env bash
# Build doorman-ai.zip: one top-level doorman-ai/ folder, ready to upload in WordPress.
# The plugin header, the DOORMAN_AI_VERSION constant, and readme.txt's Stable tag must match.
# Pass the tag version (without the leading v) to require that match as well:
#   scripts/build-zip.sh 0.3.4
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"

header="$(php -r 'preg_match("/^[ \\t]*\\*[ \\t]*Version:[ \\t]*(\\S+)/m", file_get_contents("doorman-ai.php"), $m) || exit(1); echo $m[1];')"
constant="$(php -r 'preg_match("/define\\(\\s*\\x27DOORMAN_AI_VERSION\\x27\\s*,\\s*\\x27([^\\x27]+)\\x27/", file_get_contents("doorman-ai.php"), $m) || exit(1); echo $m[1];')"
stable="$(php -r 'preg_match("/^Stable tag:[ \\t]*(\\S+)/m", file_get_contents("readme.txt"), $m) || exit(1); echo $m[1];')"

if [[ "$header" != "$constant" || "$header" != "$stable" ]]; then
	echo "Version mismatch: plugin header ${header}, DOORMAN_AI_VERSION ${constant}, readme.txt Stable tag ${stable}" >&2
	exit 1
fi

if [[ $# -ge 1 && "$1" != "$header" ]]; then
	echo "Tag version ${1} does not match plugin version ${header}" >&2
	exit 1
fi

out="$root/doorman-ai.zip"
rm -f "$out"

# Runtime plugin, license, and readmes. Tests, docs, and the release tooling stay in the repository.
python3 - "$root" "$out" "$header" << 'PY'
import sys, zipfile
from pathlib import Path

root, out, version = Path(sys.argv[1]), Path(sys.argv[2]), sys.argv[3]
skip_dirs = {".git", ".github", "tests", "docs", "scripts", "node_modules", ".cursor", "vendor", ".phpunit.cache"}
skip_names = {".gitignore", ".gitattributes", ".DS_Store", "composer.json", "composer.lock", "phpunit.xml.dist"}

def allowed(path: Path) -> bool:
    rel = path.relative_to(root)
    if any(part in skip_dirs for part in rel.parts):
        return False
    if path.name in skip_names or path.suffix == ".zip":
        return False
    return True

count = 0
with zipfile.ZipFile(out, "w", compression=zipfile.ZIP_DEFLATED) as zf:
    for path in sorted(root.rglob("*")):
        if not path.is_file() or not allowed(path):
            continue
        rel = path.relative_to(root).as_posix()
        arc = f"doorman-ai/{rel}"
        zf.write(path, arc)
        count += 1
    names = zf.namelist()

forbidden = (".git/", ".github/", "tests/", "node_modules/", "docs/", "scripts/", "vendor/", ".phpunit.cache/")
forbidden_names = {"composer.json", "composer.lock", "phpunit.xml.dist"}
if not names:
    sys.exit("zip is empty")
for name in names:
    if name.startswith("/") or ".." in name.split("/"):
        sys.exit(f"unsafe zip entry: {name}")
    if not name.startswith("doorman-ai/"):
        sys.exit(f"entry outside doorman-ai/: {name}")
    rest = name[len("doorman-ai/"):]
    for prefix in forbidden:
        if rest.startswith(prefix) or f"/{prefix}" in "/" + rest:
            sys.exit(f"forbidden path in zip: {name}")
    if Path(rest).name in forbidden_names:
        sys.exit(f"forbidden path in zip: {name}")
header = zipfile.ZipFile(out).read("doorman-ai/doorman-ai.php").decode("utf-8")
stable = zipfile.ZipFile(out).read("doorman-ai/readme.txt").decode("utf-8")
if f"* Version:           {version}" not in header:
    sys.exit("plugin header version missing from zipped doorman-ai.php")
if f"Stable tag: {version}" not in stable:
    sys.exit("Stable tag missing from zipped readme.txt")
print(f"doorman-ai.zip {version}: {count} files, single top-level doorman-ai/")
PY
