#!/usr/bin/env bash
# Compute a deterministic SHA-256 fingerprint for Rust-build-relevant inputs
# or Rust test files in the ImageSmartCrop repository.
#
# Usage:
#   bash .github/scripts/rust-fingerprint.sh [--source | --tests] [--root <dir>] [--verbose]
#
# Modes:
#   --source (default)  Hashes all inputs that can affect compiled smartcrop binaries:
#                       - rust/Cargo.toml, rust/Cargo.lock, rust/src/**, rust/build.rs
#                       - rust/.cargo/**, .cargo/**, rust-toolchain*, rust/rust-toolchain*
#                       - any embedded models/resources under rust/
#                         (everything under rust/ except rust/target/**, rust/tests/**, *.md)
#                       - the bounded RUST-BUILD-CONFIG block in .github/workflows/build.yml
#   --tests             Hashes all files under rust/tests/ (to detect test-only Rust changes).

set -euo pipefail

MODE="source"
ROOT_DIR=""
VERBOSE=0

while [[ $# -gt 0 ]]; do
  case "$1" in
    --source)
      MODE="source"
      shift
      ;;
    --tests)
      MODE="tests"
      shift
      ;;
    --root)
      ROOT_DIR="$2"
      shift 2
      ;;
    --verbose)
      VERBOSE=1
      shift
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

sha256_file() {
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "$1" | awk '{print $1}'
  else
    shasum -a 256 "$1" | awk '{print $1}'
  fi
}

sha256_stdin() {
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum | awk '{print $1}'
  else
    shasum -a 256 | awk '{print $1}'
  fi
}

cd "$ROOT_DIR"

MANIFEST_LINES=""

if [[ "$MODE" == "tests" ]]; then
  if [[ -d "rust/tests" ]]; then
    while IFS= read -r relpath; do
      [[ -z "$relpath" ]] && continue
      relpath="${relpath#./}"
      h="$(sha256_file "$relpath")"
      MANIFEST_LINES+="${h}  ${relpath}"$'\n'
    done < <(find rust/tests -type f ! -name '.DS_Store' | LC_ALL=C sort)
  fi
else
  # 1. Collect all Rust-build-relevant files deterministically.
  CANDIDATES=()

  if [[ -d "rust" ]]; then
    while IFS= read -r relpath; do
      [[ -z "$relpath" ]] && continue
      relpath="${relpath#./}"
      CANDIDATES+=("$relpath")
    done < <(
      find rust \
        \( -path 'rust/target' -o -path 'rust/target/*' -o -path 'rust/tests' -o -path 'rust/tests/*' \) -prune \
        -o -type f ! -name '*.md' ! -name '.DS_Store' -print \
      | LC_ALL=C sort
    )
  fi

  # 2. Top-level Cargo or Rust toolchain configs outside rust/ (if present).
  if [[ -d ".cargo" ]]; then
    while IFS= read -r relpath; do
      [[ -z "$relpath" ]] && continue
      relpath="${relpath#./}"
      CANDIDATES+=("$relpath")
    done < <(find .cargo -type f ! -name '.DS_Store' | LC_ALL=C sort)
  fi

  for topfile in rust-toolchain rust-toolchain.toml; do
    if [[ -f "$topfile" ]]; then
      CANDIDATES+=("$topfile")
    fi
  done

  if [[ ${#CANDIDATES[@]} -gt 0 ]]; then
    while IFS= read -r relpath; do
      [[ -z "$relpath" ]] && continue
      h="$(sha256_file "$relpath")"
      MANIFEST_LINES+="${h}  ${relpath}"$'\n'
    done < <(printf '%s\n' "${CANDIDATES[@]}" | LC_ALL=C sort -u)
  fi

  # 3. Extract the bounded Rust build config block from .github/workflows/build.yml.
  WORKFLOW_FILE=".github/workflows/build.yml"
  if [[ ! -f "$WORKFLOW_FILE" ]]; then
    echo "ERROR: Required workflow file not found: $WORKFLOW_FILE" >&2
    exit 1
  fi

  BUILD_BLOCK="$(awk '
    /# >>> RUST-BUILD-CONFIG-START/ { in_block = 1; found_start = 1; next }
    /# <<< RUST-BUILD-CONFIG-END/   { in_block = 0; found_end = 1; next }
    in_block { print }
    END {
      if (!found_start || !found_end) {
        exit 3
      }
    }
  ' "$WORKFLOW_FILE")" || {
    echo "ERROR: Missing RUST-BUILD-CONFIG markers in $WORKFLOW_FILE" >&2
    exit 1
  }

  BLOCK_HASH="$(printf '%s\n' "$BUILD_BLOCK" | sha256_stdin)"
  MANIFEST_LINES+="${BLOCK_HASH}  .github/workflows/build.yml#RUST-BUILD-CONFIG"$'\n'
fi

if [[ "$VERBOSE" -eq 1 ]]; then
  printf '%s' "$MANIFEST_LINES" >&2
fi

printf '%s' "$MANIFEST_LINES" | sha256_stdin
