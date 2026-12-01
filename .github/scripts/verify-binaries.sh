#!/usr/bin/env bash
# Verify completeness, portable SHA-256 checksums, and optional build-manifest
# consistency for all 4 ImageSmartCrop target platform binaries.
#
# Usage:
#   bash .github/scripts/verify-binaries.sh <bin-dir> \
#     [--manifest <path>] [--expected-fingerprint <sha256>] [--check-executable]

set -euo pipefail

if [[ $# -lt 1 ]]; then
  echo "Usage: $0 <bin-dir> [--manifest <path>] [--expected-fingerprint <sha256>] [--check-executable]" >&2
  exit 2
fi

BIN_DIR="$1"
shift

MANIFEST_PATH=""
EXPECTED_FP=""
CHECK_EXEC=0

while [[ $# -gt 0 ]]; do
  case "$1" in
    --manifest)
      MANIFEST_PATH="$2"
      shift 2
      ;;
    --expected-fingerprint)
      EXPECTED_FP="$2"
      shift 2
      ;;
    --check-executable)
      CHECK_EXEC=1
      shift
      ;;
    *)
      echo "Unknown option: $1" >&2
      exit 2
      ;;
  esac
done

ARTIFACTS=(
  "smartcrop-linux-x86_64"
  "smartcrop-linux-aarch64"
  "smartcrop-macos-x86_64"
  "smartcrop-macos-aarch64"
)

sha256_file() {
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "$1" | awk '{print $1}'
  else
    shasum -a 256 "$1" | awk '{print $1}'
  fi
}

file_size() {
  python3 -c "import os, sys; print(os.path.getsize(sys.argv[1]))" "$1"
}

if [[ ! -d "$BIN_DIR" ]]; then
  echo "ERROR: Binary directory not found: $BIN_DIR" >&2
  exit 1
fi

ACTUAL_HASHES=()
ACTUAL_SIZES=()

for idx in "${!ARTIFACTS[@]}"; do
  artifact="${ARTIFACTS[$idx]}"
  bin_path="${BIN_DIR}/${artifact}"
  sha_path="${BIN_DIR}/${artifact}.sha256"

  if [[ -L "$bin_path" ]]; then
    echo "ERROR: Binary must not be a symlink: $bin_path" >&2
    exit 1
  fi
  if [[ ! -f "$bin_path" || ! -s "$bin_path" ]]; then
    echo "ERROR: Missing or empty binary: $bin_path" >&2
    exit 1
  fi
  if [[ "$CHECK_EXEC" -eq 1 && ! -x "$bin_path" ]]; then
    echo "ERROR: Binary is not executable: $bin_path" >&2
    exit 1
  fi
  if [[ -L "$sha_path" || ! -f "$sha_path" ]]; then
    echo "ERROR: Missing checksum file: $sha_path" >&2
    exit 1
  fi

  # Verify strict portable relative-filename format: "<64-hex>  <artifact>"
  line_count="$(grep -c '[^[:space:]]' "$sha_path" || true)"
  if [[ "$line_count" -ne 1 ]]; then
    echo "ERROR: Checksum file must contain exactly one entry: $sha_path" >&2
    exit 1
  fi

  sha_line="$(tr -d '\r' < "$sha_path" | sed '/^[[:space:]]*$/d')"
  expected_regex="^[0-9a-f]{64}  ${artifact}$"
  if [[ ! "$sha_line" =~ $expected_regex ]]; then
    echo "ERROR: Non-portable or malformed checksum format in $sha_path: '$sha_line' (expected '<sha256>  ${artifact}')" >&2
    exit 1
  fi

  expected_hash="${sha_line%%  *}"
  actual_hash="$(sha256_file "$bin_path")"
  if [[ "$actual_hash" != "$expected_hash" ]]; then
    echo "ERROR: SHA-256 mismatch for $bin_path (expected $expected_hash, got $actual_hash)" >&2
    exit 1
  fi

  ACTUAL_HASHES[$idx]="$actual_hash"
  ACTUAL_SIZES[$idx]="$(file_size "$bin_path")"
done

if [[ -n "$MANIFEST_PATH" ]]; then
  if [[ ! -f "$MANIFEST_PATH" ]]; then
    echo "ERROR: Build manifest not found: $MANIFEST_PATH" >&2
    exit 1
  fi

  python3 - "$MANIFEST_PATH" "$EXPECTED_FP" \
    "${ARTIFACTS[0]}" "${ACTUAL_HASHES[0]}" "${ACTUAL_SIZES[0]}" \
    "${ARTIFACTS[1]}" "${ACTUAL_HASHES[1]}" "${ACTUAL_SIZES[1]}" \
    "${ARTIFACTS[2]}" "${ACTUAL_HASHES[2]}" "${ACTUAL_SIZES[2]}" \
    "${ARTIFACTS[3]}" "${ACTUAL_HASHES[3]}" "${ACTUAL_SIZES[3]}" <<'PY'
import json
import sys

manifest_path = sys.argv[1]
expected_fp = sys.argv[2]
triples = sys.argv[3:]

try:
    with open(manifest_path, "r", encoding="utf-8") as fh:
        data = json.load(fh)
except Exception as exc:
    sys.stderr.write(f"ERROR: Invalid JSON in manifest {manifest_path}: {exc}\n")
    sys.exit(1)

if not isinstance(data, dict):
    sys.stderr.write(f"ERROR: Manifest {manifest_path} must be a JSON object.\n")
    sys.exit(1)

manifest_fp = data.get("source_fingerprint")
if not isinstance(manifest_fp, str) or len(manifest_fp) != 64:
    sys.stderr.write(f"ERROR: Manifest {manifest_path} missing valid source_fingerprint.\n")
    sys.exit(1)

if expected_fp and manifest_fp != expected_fp:
    sys.stderr.write(
        f"ERROR: Rust source fingerprint mismatch (manifest={manifest_fp[:12]}, current={expected_fp[:12]}).\n"
    )
    sys.exit(1)

artifacts = data.get("artifacts")
if not isinstance(artifacts, dict):
    sys.stderr.write(f"ERROR: Manifest {manifest_path} missing artifacts object.\n")
    sys.exit(1)

for i in range(0, len(triples), 3):
    name, actual_sha, actual_size = triples[i], triples[i + 1], int(triples[i + 2])
    entry = artifacts.get(name)
    if not isinstance(entry, dict):
        sys.stderr.write(f"ERROR: Manifest missing entry for {name}.\n")
        sys.exit(1)
    if entry.get("sha256") != actual_sha:
        sys.stderr.write(
            f"ERROR: Manifest SHA-256 mismatch for {name} (manifest={entry.get('sha256')}, disk={actual_sha}).\n"
        )
        sys.exit(1)
    if entry.get("size") != actual_size:
        sys.stderr.write(
            f"ERROR: Manifest size mismatch for {name} (manifest={entry.get('size')}, disk={actual_size}).\n"
        )
        sys.exit(1)
PY
fi

echo "OK: Verified all 4 binaries and portable SHA-256 checksums in ${BIN_DIR}."
