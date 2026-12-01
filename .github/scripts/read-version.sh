#!/usr/bin/env bash
# Extract and validate the ProcessWire module version from ImageSmartCrop.info.php.
#
# Usage:
#   bash .github/scripts/read-version.sh [--root <dir>]

set -euo pipefail

ROOT_DIR=""
while [[ $# -gt 0 ]]; do
  case "$1" in
    --root)
      ROOT_DIR="$2"
      shift 2
      ;;
    *)
      echo "Unknown option: $1" >&2
      exit 2
      ;;
  esac
done

if [[ -z "$ROOT_DIR" ]]; then
  SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
  ROOT_DIR="$(cd "${SCRIPT_DIR}/../.." && pwd)"
else
  ROOT_DIR="$(cd "$ROOT_DIR" && pwd)"
fi

INFO_FILE="${ROOT_DIR}/ImageSmartCrop.info.php"
if [[ ! -f "$INFO_FILE" ]]; then
  echo "ERROR: Module info file not found: $INFO_FILE" >&2
  exit 1
fi

python3 - "$INFO_FILE" <<'PY'
import re
import sys

path = sys.argv[1]
content = open(path, "r", encoding="utf-8").read()
match = re.search(r"['\"]version['\"]\s*=>\s*['\"]([^'\"]+)['\"]", content)
if not match:
    sys.stderr.write(f"ERROR: Could not find 'version' field in {path}\n")
    sys.exit(1)

version = match.group(1).strip()
if not re.fullmatch(r"[0-9]+\.[0-9]+\.[0-9]+(?:[.-][0-9A-Za-z.-]+)?", version):
    sys.stderr.write(f"ERROR: Invalid semantic version '{version}' in {path}\n")
    sys.exit(1)

print(version)
PY
