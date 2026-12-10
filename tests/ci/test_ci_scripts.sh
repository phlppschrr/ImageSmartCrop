#!/usr/bin/env bash
# Automated verification suite for ImageSmartCrop CI scripts, change detection,
# binary verification, workflow security invariants, and .gitattributes archive export.

set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP_BASE="$(mktemp -d "${TMPDIR:-/tmp}/imagesmartcrop_ci_test.XXXXXX")"
trap 'rm -rf "$TMP_BASE"' EXIT

PASSED=0
FAILED=0

pass() {
  PASSED=$((PASSED + 1))
}

fail() {
  FAILED=$((FAILED + 1))
  echo "FAIL: $1" >&2
}

assert_eq() {
  local expected="$1"
  local actual="$2"
  local msg="$3"
  if [[ "$expected" == "$actual" ]]; then
    pass
  else
    fail "$msg (expected '$expected', got '$actual')"
  fi
}

assert_neq() {
  local unexpected="$1"
  local actual="$2"
  local msg="$3"
  if [[ "$unexpected" != "$actual" ]]; then
    pass
  else
    fail "$msg (value unexpectedly remained '$actual')"
  fi
}

assert_ok() {
  local msg="$1"
  shift
  if "$@" >/dev/null 2>&1; then
    pass
  else
    fail "$msg"
  fi
}

assert_fail() {
  local msg="$1"
  shift
  if "$@" >/dev/null 2>&1; then
    fail "$msg (command unexpectedly succeeded)"
  else
    pass
  fi
}

# ---------------------------------------------------------------------------
# 1. Bash syntax check on CI helper scripts & module version extraction
# ---------------------------------------------------------------------------
assert_ok "rust-fingerprint.sh valid bash syntax" bash -n "${REPO_ROOT}/.github/scripts/rust-fingerprint.sh"
assert_ok "verify-binaries.sh valid bash syntax" bash -n "${REPO_ROOT}/.github/scripts/verify-binaries.sh"
assert_ok "read-version.sh valid bash syntax" bash -n "${REPO_ROOT}/.github/scripts/read-version.sh"

MOD_VER="$(bash "${REPO_ROOT}/.github/scripts/read-version.sh" --root "$REPO_ROOT")"
assert_ok "read-version.sh returns valid semver (${MOD_VER})" test -n "$MOD_VER"
if [[ "$MOD_VER" =~ ^[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?$ ]]; then
  pass
else
  fail "read-version.sh output is not a valid semver: '${MOD_VER}'"
fi

# ---------------------------------------------------------------------------
# 2. Deterministic change detection tests (rust-fingerprint.sh)
# ---------------------------------------------------------------------------
MOCK_REPO="${TMP_BASE}/repo"
mkdir -p "$MOCK_REPO"
cp -R "${REPO_ROOT}/rust" "${MOCK_REPO}/rust"
rm -rf "${MOCK_REPO}/rust/target"
mkdir -p "${MOCK_REPO}/.github/workflows" "${MOCK_REPO}/.github/scripts" "${MOCK_REPO}/bin" "${MOCK_REPO}/LICENSES" "${MOCK_REPO}/tests/php" "${MOCK_REPO}/docs"
cp "${REPO_ROOT}/.github/workflows/build.yml" "${MOCK_REPO}/.github/workflows/build.yml"
cp "${REPO_ROOT}/.github/scripts/rust-fingerprint.sh" "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh"
cp "${REPO_ROOT}/.github/scripts/verify-binaries.sh" "${MOCK_REPO}/.github/scripts/verify-binaries.sh"
cp "${REPO_ROOT}/.github/scripts/read-version.sh" "${MOCK_REPO}/.github/scripts/read-version.sh"
cp "${REPO_ROOT}/ImageSmartCrop.info.php" "${MOCK_REPO}/"
cp "${REPO_ROOT}/ImageSmartCrop.module.php" "${MOCK_REPO}/"
cp "${REPO_ROOT}/ImageSmartCropConfig.php" "${MOCK_REPO}/"
cp "${REPO_ROOT}/SmartCropRunner.php" "${MOCK_REPO}/"
cp "${REPO_ROOT}/README.md" "${MOCK_REPO}/"
cp "${REPO_ROOT}/API.md" "${MOCK_REPO}/"
cp "${REPO_ROOT}/bin/.htaccess" "${MOCK_REPO}/bin/"
cp "${REPO_ROOT}/bin/README.md" "${MOCK_REPO}/bin/"
cp "${REPO_ROOT}/LICENSES/MIT" "${MOCK_REPO}/LICENSES/"
cp "${REPO_ROOT}/LICENSES/AGPL-3.0" "${MOCK_REPO}/LICENSES/"
cp "${REPO_ROOT}/LICENSES/THIRD-PARTY-NOTICES.md" "${MOCK_REPO}/LICENSES/"
cp "${REPO_ROOT}/.gitattributes" "${MOCK_REPO}/"
cp "${REPO_ROOT}/.gitignore" "${MOCK_REPO}/"
cp "${REPO_ROOT}/tests/php/run_tests.php" "${MOCK_REPO}/tests/php/"
cp "${REPO_ROOT}/docs/BUILD.md" "${MOCK_REPO}/docs/"

BASE_FP="$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --source --root "$MOCK_REPO")"
BASE_FP_2="$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --source --root "$MOCK_REPO")"
BASE_TEST_FP="$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --tests --root "$MOCK_REPO")"

assert_eq "$BASE_FP" "$BASE_FP_2" "source fingerprint is deterministic across repeated calls"
assert_eq 64 "${#BASE_FP}" "source fingerprint is a 64-char SHA-256 hex digest"

# Non-Rust changes MUST NOT change source_fingerprint or test_fingerprint
echo "// php edit" >> "${MOCK_REPO}/ImageSmartCrop.module.php"
echo "// php test edit" >> "${MOCK_REPO}/tests/php/run_tests.php"
echo "readme edit" >> "${MOCK_REPO}/README.md"
echo "api docs edit" >> "${MOCK_REPO}/API.md"
echo "docs edit" >> "${MOCK_REPO}/docs/BUILD.md"
echo "license edit" >> "${MOCK_REPO}/LICENSES/MIT"
echo "# unrelated workflow comment" >> "${MOCK_REPO}/.github/workflows/build.yml"

AFTER_NON_RUST_FP="$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --source --root "$MOCK_REPO")"
AFTER_NON_RUST_TEST_FP="$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --tests --root "$MOCK_REPO")"
assert_eq "$BASE_FP" "$AFTER_NON_RUST_FP" "PHP, PHP-test, README, API.md, docs, license, and non-Rust workflow edits do NOT change source_fingerprint"
assert_eq "$BASE_TEST_FP" "$AFTER_NON_RUST_TEST_FP" "non-Rust edits do NOT change test_fingerprint"

# Rust test-only edit changes test_fingerprint WITHOUT changing source_fingerprint
echo "// test edit" >> "${MOCK_REPO}/rust/tests/integration.rs"
FP_AFTER_RUST_TEST="$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --source --root "$MOCK_REPO")"
TFP_AFTER_RUST_TEST="$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --tests --root "$MOCK_REPO")"
assert_eq "$BASE_FP" "$FP_AFTER_RUST_TEST" "rust/tests edit does NOT change binary source_fingerprint"
assert_neq "$BASE_TEST_FP" "$TFP_AFTER_RUST_TEST" "rust/tests edit DOES change test_fingerprint"

# Rust source edit DOES change source_fingerprint
cp "${MOCK_REPO}/rust/src/lib.rs" "${TMP_BASE}/lib.rs.bak"
echo "// src change" >> "${MOCK_REPO}/rust/src/lib.rs"
FP_SRC="$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --source --root "$MOCK_REPO")"
assert_neq "$BASE_FP" "$FP_SRC" "rust/src edit changes source_fingerprint"
mv "${TMP_BASE}/lib.rs.bak" "${MOCK_REPO}/rust/src/lib.rs"

# Cargo.toml edit DOES change source_fingerprint
cp "${MOCK_REPO}/rust/Cargo.toml" "${TMP_BASE}/Cargo.toml.bak"
echo "# cargo edit" >> "${MOCK_REPO}/rust/Cargo.toml"
FP_TOML="$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --source --root "$MOCK_REPO")"
assert_neq "$BASE_FP" "$FP_TOML" "rust/Cargo.toml edit changes source_fingerprint"
mv "${TMP_BASE}/Cargo.toml.bak" "${MOCK_REPO}/rust/Cargo.toml"

# Cargo.lock edit DOES change source_fingerprint
cp "${MOCK_REPO}/rust/Cargo.lock" "${TMP_BASE}/Cargo.lock.bak"
echo "# lock edit" >> "${MOCK_REPO}/rust/Cargo.lock"
FP_LOCK="$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --source --root "$MOCK_REPO")"
assert_neq "$BASE_FP" "$FP_LOCK" "rust/Cargo.lock edit changes source_fingerprint"
mv "${TMP_BASE}/Cargo.lock.bak" "${MOCK_REPO}/rust/Cargo.lock"

# Adding rust/build.rs, rust/.cargo/config.toml, rust-toolchain.toml DOES change source_fingerprint
echo 'fn main() {}' > "${MOCK_REPO}/rust/build.rs"
assert_neq "$BASE_FP" "$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --source --root "$MOCK_REPO")" "adding rust/build.rs changes source_fingerprint"
rm "${MOCK_REPO}/rust/build.rs"

mkdir -p "${MOCK_REPO}/rust/.cargo"
echo '[build]' > "${MOCK_REPO}/rust/.cargo/config.toml"
assert_neq "$BASE_FP" "$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --source --root "$MOCK_REPO")" "adding rust/.cargo/config.toml changes source_fingerprint"
rm -rf "${MOCK_REPO}/rust/.cargo"

echo '[toolchain]' > "${MOCK_REPO}/rust-toolchain.toml"
assert_neq "$BASE_FP" "$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --source --root "$MOCK_REPO")" "adding root rust-toolchain.toml changes source_fingerprint"
rm "${MOCK_REPO}/rust-toolchain.toml"

# Editing inside RUST-BUILD-CONFIG block in build.yml DOES change source_fingerprint
cp "${MOCK_REPO}/.github/workflows/build.yml" "${TMP_BASE}/build.yml.bak"
python3 - "${MOCK_REPO}/.github/workflows/build.yml" <<'PY'
import sys
p = sys.argv[1]
txt = open(p, "r", encoding="utf-8").read()
txt = txt.replace("cargo build --release --locked", "RUSTFLAGS='-C opt-level=3' cargo build --release --locked", 1)
open(p, "w", encoding="utf-8").write(txt)
PY
assert_neq "$BASE_FP" "$(bash "${MOCK_REPO}/.github/scripts/rust-fingerprint.sh" --source --root "$MOCK_REPO")" "editing RUST-BUILD-CONFIG in build.yml changes source_fingerprint"
mv "${TMP_BASE}/build.yml.bak" "${MOCK_REPO}/.github/workflows/build.yml"

# ---------------------------------------------------------------------------
# 3. Binary & manifest integrity verification tests (verify-binaries.sh)
# ---------------------------------------------------------------------------
BIN_TEST_DIR="${TMP_BASE}/bin_verify"
mkdir -p "$BIN_TEST_DIR"

# Empty bin/ must fail
assert_fail "verify-binaries rejects missing binaries" bash "${REPO_ROOT}/.github/scripts/verify-binaries.sh" "$BIN_TEST_DIR"

ARTIFACTS=(
  "smartcrop-linux-x86_64"
  "smartcrop-linux-aarch64"
  "smartcrop-macos-x86_64"
  "smartcrop-macos-aarch64"
)

for art in "${ARTIFACTS[@]}"; do
  printf 'ELF-or-MachO-payload-%s\n' "$art" > "${BIN_TEST_DIR}/${art}"
  chmod 0755 "${BIN_TEST_DIR}/${art}"
  (cd "$BIN_TEST_DIR" && sha256sum "$art" > "${art}.sha256")
done

assert_ok "verify-binaries accepts valid 4-binary set with portable checksums" \
  bash "${REPO_ROOT}/.github/scripts/verify-binaries.sh" "$BIN_TEST_DIR" --check-executable

# Generate matching build manifest
python3 - "$BIN_TEST_DIR" "$BASE_FP" "$BASE_TEST_FP" > "${TMP_BASE}/manifest.json" <<'PY'
import hashlib, json, os, sys
d, fp, tfp = sys.argv[1:4]
arts = {}
for name in ["smartcrop-linux-x86_64", "smartcrop-linux-aarch64", "smartcrop-macos-x86_64", "smartcrop-macos-aarch64"]:
    p = os.path.join(d, name)
    arts[name] = {"target": "t", "sha256": hashlib.sha256(open(p, "rb").read()).hexdigest(), "size": os.path.getsize(p)}
print(json.dumps({"schema_version": 1, "source_fingerprint": fp, "test_fingerprint": tfp, "artifacts": arts}))
PY

assert_ok "verify-binaries accepts valid manifest + expected fingerprint" \
  bash "${REPO_ROOT}/.github/scripts/verify-binaries.sh" "$BIN_TEST_DIR" \
  --manifest "${TMP_BASE}/manifest.json" --expected-fingerprint "$BASE_FP" --check-executable

# Wrong expected fingerprint -> must fail
assert_fail "verify-binaries rejects stale source fingerprint" \
  bash "${REPO_ROOT}/.github/scripts/verify-binaries.sh" "$BIN_TEST_DIR" \
  --manifest "${TMP_BASE}/manifest.json" --expected-fingerprint "0000000000000000000000000000000000000000000000000000000000000000"

# Non-portable checksum path prefix (e.g. dist-bin/...) -> must fail
cp "${BIN_TEST_DIR}/smartcrop-linux-x86_64.sha256" "${TMP_BASE}/sha.bak"
sed 's|  smartcrop-linux-x86_64|  dist-bin/smartcrop-linux-x86_64|' "${TMP_BASE}/sha.bak" > "${BIN_TEST_DIR}/smartcrop-linux-x86_64.sha256"
assert_fail "verify-binaries rejects non-portable path prefix in .sha256" \
  bash "${REPO_ROOT}/.github/scripts/verify-binaries.sh" "$BIN_TEST_DIR"
mv "${TMP_BASE}/sha.bak" "${BIN_TEST_DIR}/smartcrop-linux-x86_64.sha256"

# Corrupted binary byte -> must fail
cp "${BIN_TEST_DIR}/smartcrop-macos-aarch64" "${TMP_BASE}/mac.bak"
echo "corrupt" >> "${BIN_TEST_DIR}/smartcrop-macos-aarch64"
assert_fail "verify-binaries detects corrupted binary" \
  bash "${REPO_ROOT}/.github/scripts/verify-binaries.sh" "$BIN_TEST_DIR"
mv "${TMP_BASE}/mac.bak" "${BIN_TEST_DIR}/smartcrop-macos-aarch64"

# Symlink binary -> must fail
mv "${BIN_TEST_DIR}/smartcrop-macos-x86_64" "${TMP_BASE}/macx64.real"
ln -s "${TMP_BASE}/macx64.real" "${BIN_TEST_DIR}/smartcrop-macos-x86_64"
assert_fail "verify-binaries rejects symlinked binary" \
  bash "${REPO_ROOT}/.github/scripts/verify-binaries.sh" "$BIN_TEST_DIR"
rm "${BIN_TEST_DIR}/smartcrop-macos-x86_64"
mv "${TMP_BASE}/macx64.real" "${BIN_TEST_DIR}/smartcrop-macos-x86_64"

# ---------------------------------------------------------------------------
# 4. .gitignore, .gitattributes & release archive packaging verification
# ---------------------------------------------------------------------------
# An ignore rule does not remove previously tracked binaries from a real checkout.
assert_fail "source repository contains no legacy release binary" git -C "$REPO_ROOT" ls-files --error-unmatch -- 'bin/smartcrop-*'

# Copy dummy binaries into mock repo bin/ to confirm .gitignore prevents tracking them!
for art in "${ARTIFACTS[@]}"; do
  cp "${BIN_TEST_DIR}/${art}" "${MOCK_REPO}/bin/${art}"
  cp "${BIN_TEST_DIR}/${art}.sha256" "${MOCK_REPO}/bin/${art}.sha256"
  chmod 0755 "${MOCK_REPO}/bin/${art}"
done

(
  cd "$MOCK_REPO"
  git init -q
  git config user.name "Test"
  git config user.email "test@example.com"
  git add .
  git commit -q -m "test archive"
)

# Confirm bin/smartcrop-* are ignored by Git while bin/.htaccess & bin/README.md are tracked
assert_ok ".gitignore ignores bin/smartcrop-linux-x86_64" git -C "$MOCK_REPO" check-ignore -q "bin/smartcrop-linux-x86_64"
assert_ok ".gitignore ignores bin/smartcrop-linux-x86_64.sha256" git -C "$MOCK_REPO" check-ignore -q "bin/smartcrop-linux-x86_64.sha256"
assert_fail ".gitignore does NOT ignore bin/.htaccess" git -C "$MOCK_REPO" check-ignore -q "bin/.htaccess"
assert_fail ".gitignore does NOT ignore bin/README.md" git -C "$MOCK_REPO" check-ignore -q "bin/README.md"

# Stage release ZIP the same way build.yml does: git archive + inject all 4 verified binaries
RELEASE_STAGE="${TMP_BASE}/release-stage"
mkdir -p "$RELEASE_STAGE"
git -C "$MOCK_REPO" archive --format=tar --prefix=ImageSmartCrop/ HEAD | tar -x -C "$RELEASE_STAGE"

# Confirm raw git archive does NOT contain binaries
if [[ -e "${RELEASE_STAGE}/ImageSmartCrop/bin/smartcrop-linux-x86_64" ]]; then
  fail "raw git archive unexpectedly contained tracked binary"
else
  pass
fi

# Inject verified release binaries + checksums and verify complete module ZIP
for art in "${ARTIFACTS[@]}"; do
  cp "${BIN_TEST_DIR}/${art}" "${RELEASE_STAGE}/ImageSmartCrop/bin/${art}"
  cp "${BIN_TEST_DIR}/${art}.sha256" "${RELEASE_STAGE}/ImageSmartCrop/bin/${art}.sha256"
  chmod 0755 "${RELEASE_STAGE}/ImageSmartCrop/bin/${art}"
done

assert_ok "release stage passes verify-binaries --check-executable" \
  bash "${REPO_ROOT}/.github/scripts/verify-binaries.sh" "${RELEASE_STAGE}/ImageSmartCrop/bin" --check-executable

python3 - "$RELEASE_STAGE" "${TMP_BASE}/ImageSmartCrop-module.zip" <<'PY'
import os, sys, zipfile
stage_dir, out_zip = sys.argv[1:3]
with zipfile.ZipFile(out_zip, "w", zipfile.ZIP_DEFLATED) as zf:
    for root, _, files in os.walk(stage_dir):
        for fn in sorted(files):
            full = os.path.join(root, fn)
            rel = os.path.relpath(full, stage_dir)
            zf.write(full, rel)
PY

EXPORT_LIST="$(python3 -c 'import zipfile, sys; print("\n".join(sorted(zipfile.ZipFile(sys.argv[1]).namelist())))' "${TMP_BASE}/ImageSmartCrop-module.zip")"

for must_have in \
  "ImageSmartCrop/ImageSmartCrop.info.php" \
  "ImageSmartCrop/ImageSmartCrop.module.php" \
  "ImageSmartCrop/ImageSmartCropConfig.php" \
  "ImageSmartCrop/SmartCropRunner.php" \
  "ImageSmartCrop/README.md" \
  "ImageSmartCrop/API.md" \
  "ImageSmartCrop/bin/.htaccess" \
  "ImageSmartCrop/bin/README.md" \
  "ImageSmartCrop/bin/smartcrop-linux-x86_64" \
  "ImageSmartCrop/bin/smartcrop-linux-x86_64.sha256" \
  "ImageSmartCrop/bin/smartcrop-linux-aarch64" \
  "ImageSmartCrop/bin/smartcrop-linux-aarch64.sha256" \
  "ImageSmartCrop/bin/smartcrop-macos-x86_64" \
  "ImageSmartCrop/bin/smartcrop-macos-x86_64.sha256" \
  "ImageSmartCrop/bin/smartcrop-macos-aarch64" \
  "ImageSmartCrop/bin/smartcrop-macos-aarch64.sha256" \
  "ImageSmartCrop/LICENSES/MIT" \
  "ImageSmartCrop/LICENSES/AGPL-3.0" \
  "ImageSmartCrop/LICENSES/THIRD-PARTY-NOTICES.md"; do
  if printf '%s\n' "$EXPORT_LIST" | grep -qx "$must_have"; then
    pass
  else
    fail "release ZIP missing required file: $must_have"
  fi
done

for must_exclude in \
  "ImageSmartCrop/rust/" \
  "ImageSmartCrop/tests/" \
  "ImageSmartCrop/docs/" \
  "ImageSmartCrop/.github/" \
  "ImageSmartCrop/.gitignore" \
  "ImageSmartCrop/.gitattributes"; do
  if printf '%s\n' "$EXPORT_LIST" | grep -q "^${must_exclude}"; then
    fail "release ZIP unexpectedly included excluded path: $must_exclude"
  else
    pass
  fi
done

# ---------------------------------------------------------------------------
# 5. Workflow security & structure invariants check
# ---------------------------------------------------------------------------
python3 - "${REPO_ROOT}/.github/workflows/build.yml" "${REPO_ROOT}" <<'PY'
import os, re, sys
txt = open(sys.argv[1], "r", encoding="utf-8").read()
repo_root = sys.argv[2]

checks = [
    ("no pull_request_target", "pull_request_target" not in txt),
    ("top-level read-only permissions", re.search(r"(?m)^permissions:\n  contents: read$", txt) is not None),
    ("contents: write appears ONLY in release job", len(re.findall(r"contents:\s*write", txt)) == 1),
    ("no commit-binaries job", "commit-binaries" not in txt),
    ("no git push in workflow", "git push" not in txt),
    ("no .github/build-manifest.json tracked in repo", not os.path.exists(os.path.join(repo_root, ".github/build-manifest.json"))),
    ("has RUST-BUILD-CONFIG markers", "# >>> RUST-BUILD-CONFIG-START" in txt and "# <<< RUST-BUILD-CONFIG-END" in txt),
    ("reads module version via read-version.sh", "read-version.sh" in txt),
    ("test-php handles skipped build-linux via latest release", "needs.build-linux.result == 'skipped'" in txt and "gh release download" in txt),
    ("workflow_dispatch force_rebuild input present", "force_rebuild:" in txt),
    ("no deprecated macos-14 or macos-13 runners", "macos-14" not in txt and "macos-13" not in txt),
    ("no Node 20 checkout@v4 or artifact@v4", "checkout@v4" not in txt and "artifact@v4" not in txt),
]

bad = [name for name, ok in checks if not ok]
if bad:
    sys.stderr.write("FAIL workflow checks: " + ", ".join(bad) + "\n")
    sys.exit(1)
PY
pass

echo "CI script & archive export tests finished: ${PASSED} passed, ${FAILED} failed."
exit $([[ "$FAILED" -gt 0 ]] && echo 1 || echo 0)
