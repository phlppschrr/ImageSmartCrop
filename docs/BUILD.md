# Building, CI/CD & Release Process (`smartcrop`)

`smartcrop` is a self-contained Rust CLI binary powered by [Zensally](https://github.com/imazen/zensally) (`CropAnalyzerV2`: YuNet + MicroSalNet v3 + SelfieSeg) with all model weights embedded directly into the executable via `include_bytes!`.

Prebuilt binaries for all four supported platforms are committed directly in `bin/` by GitHub Actions so ProcessWire users do **not** need Rust or manual build steps. Manual compilation below is strictly optional (for local development, auditing, or custom environments).

---

## 1. Automated GitHub Actions Pipeline (`.github/workflows/build.yml`)

The CI/CD workflow separates change detection, Rust compilation, PHP testing, binary commits, and versioned release packaging into five jobs with least-privilege permissions (`contents: read` by default; `contents: write` only on `commit-binaries` and `release`):

1. **`detect-changes`**:
   - Computes a deterministic SHA-256 `source_fingerprint` via `.github/scripts/rust-fingerprint.sh --source` over:
     - `rust/Cargo.toml`, `rust/Cargo.lock`, `rust/src/**`, `rust/build.rs`
     - `rust/.cargo/**`, `.cargo/**`, `rust-toolchain`, `rust-toolchain.toml`, `rust/rust-toolchain*`
     - Any non-test, non-markdown resource/model files under `rust/` (excluding `rust/target/` and `rust/tests/`)
     - The bounded `# >>> RUST-BUILD-CONFIG-START` … `# <<< RUST-BUILD-CONFIG-END` section of `.github/workflows/build.yml`
   - Computes a separate `test_fingerprint` over `rust/tests/**`.
   - Verifies all four binaries in `bin/`, their portable relative-path `.sha256` files, and `.github/build-manifest.json` via `.github/scripts/verify-binaries.sh`.
   - **Skips Rust builds** whenever all four binaries are intact and match `source_fingerprint` and `test_fingerprint` (for example on PHP-only, PHP-test, README, documentation, or license changes).
   - **Triggers full 4-platform Rust builds** when:
     - Any Rust build input (`source_fingerprint`) changed,
     - Rust integration tests (`test_fingerprint`) changed,
     - Any prebuilt binary, checksum, or manifest is missing, empty, corrupted, or out of sync, or
     - `workflow_dispatch` is triggered with `force_rebuild: true`.

2. **`build-rust`** *(runs only when `needs_rust_build == 'true'`)*:
   - Compiles and runs native Rust tests + CLI smoke tests on all four target runners:
     - `ubuntu-latest` → `x86_64-unknown-linux-musl` (`smartcrop-linux-x86_64`, verified static via `ldd`)
     - `ubuntu-24.04-arm` → `aarch64-unknown-linux-musl` (`smartcrop-linux-aarch64`, verified static via `ldd`)
     - `macos-15` → `aarch64-apple-darwin` (`smartcrop-macos-aarch64`)
     - `macos-15-intel` → `x86_64-apple-darwin` (`smartcrop-macos-x86_64`)
   - Uses per-target Cargo caching (`Swatinem/rust-cache@v2` keyed by `${{ matrix.target }}`).
   - Emits portable relative-filename `.sha256` files (`<sha256>  <artifact>`).

3. **`test-php`** *(always runs when `detect-changes` succeeds and `build-rust` succeeded or was skipped)*:
   - When `build-rust` ran, downloads and verifies the freshly built `smartcrop-linux-x86_64` artifact.
   - When `build-rust` was skipped, verifies and tests against the committed `bin/smartcrop-linux-x86_64`.
   - Runs `php -l`, `tests/php/run_tests.php`, `tests/php/test_module_hooks.php`, `tests/php/test_module_config.php`, and `tests/ci/test_ci_scripts.sh`.

4. **`commit-binaries`** *(runs only on authorized `main` pushes / `workflow_dispatch` when `build-rust` and `test-php` both succeed; never runs on PRs, tags, or bot commits)*:
   - Downloads and verifies all 4 artifacts against their original SHA-256 checksums.
   - Fetches latest `origin/main` and recomputes `source_fingerprint`; if newer Rust-relevant changes landed on `main` in the meantime, aborts without pushing stale binaries.
   - Sets `0755` / git `+x` mode bits on all 4 binaries, updates `.github/build-manifest.json`, re-verifies atomically, skips empty commits, and pushes via the built-in `GITHUB_TOKEN` (up to 3 fast-forward retries for concurrent non-Rust pushes; GitHub natively suppresses recursive `push` triggers from `GITHUB_TOKEN`).
   - When only `rust/tests/` changed, updates `test_fingerprint` in `.github/build-manifest.json` without rewriting identical binary blobs in Git history.

5. **`release`** *(runs on `v*` version tags after `test-php` succeeds)*:
   - Reuses the tag's already verified `bin/smartcrop-*` binaries when they match the tag's `source_fingerprint` (zero wasted rebuilds).
   - If the tag's binaries are missing or out of sync, compiles and tests matching binaries for that exact tag without mutating the tag or pushing back to `main`.
   - Packages a complete, directly installable `ImageSmartCrop-module.zip` (with `ImageSmartCrop/` root directory, PHP files, all 4 verified executable binaries + `.sha256` files, `bin/.htaccess`, `bin/README.md`, `README.md`, `LICENSES/MIT`, `LICENSES/AGPL-3.0`, and `LICENSES/THIRD-PARTY-NOTICES.md`) and publishes it alongside `ImageSmartCrop-module.zip.sha256` and the individual platform binaries/checksums on GitHub Releases.

### Manual Force Rebuild

To rebuild all 4 binaries manually (for example after a Rust compiler upgrade):

1. Open **Actions → Build, Test & Distribute ImageSmartCrop** on GitHub.
2. Click **Run workflow**, select branch `main`, enable **`force_rebuild`**, and run.

### Creating a Versioned Release

```bash
git checkout main
git pull
# Confirm CI is green and bin/ + .github/build-manifest.json are up to date
git tag -a v1.0.0 -m "Release v1.0.0"
git push origin v1.0.0
```

---

## 2. Release Profile & Binary Size Discipline

`rust/Cargo.toml` configures `[profile.release]` for portable native speed with stripped symbols and no debuginfo:

```toml
[profile.release]
opt-level = 3
lto = "thin"
codegen-units = 1
strip = "symbols"
panic = "abort"
```

- **No `-C target-cpu=native`**: Zensally dispatches SIMD dynamically at runtime (`SSE2` baseline on `x86_64`, `NEON` baseline on `aarch64`), keeping binaries portable across generic shared-hosting CPUs.
- **No UPX packing**: Avoided intentionally for macOS code-signing/Gatekeeper compatibility, antivirus false positives, and predictable memory footprint.
- **No Git LFS**: Avoided intentionally so GitHub's native branch/tag ZIP archives and ProcessWire's "Add Module From URL" installer work with zero extra prerequisites.

---

## 3. Optional Manual Compilation

### Prerequisites

- **Rust >= 1.91** (required by `zensally` / `tract-onnx 0.23`, Rust 2024 edition)
- Reproducible pinned dependency lockfile: `rust/Cargo.lock`

### Target Matrix

| Platform | Rust Target | Output Binary Name | Linking |
|---|---|---|---|
| macOS Apple Silicon | `aarch64-apple-darwin` | `smartcrop-macos-aarch64` | Native macOS (libSystem) |
| macOS Intel | `x86_64-apple-darwin` | `smartcrop-macos-x86_64` | Native macOS (libSystem) |
| Linux Intel/AMD | `x86_64-unknown-linux-musl` | `smartcrop-linux-x86_64` | Fully static (musl) |
| Linux ARM64 | `aarch64-unknown-linux-musl` | `smartcrop-linux-aarch64` | Fully static (musl) |

### Native Build on macOS (Apple Silicon / Intel)

```bash
cd rust

# Apple Silicon
rustup target add aarch64-apple-darwin
cargo build --release --locked --target aarch64-apple-darwin
cp target/aarch64-apple-darwin/release/smartcrop ../bin/smartcrop-macos-aarch64

# Intel macOS
rustup target add x86_64-apple-darwin
cargo build --release --locked --target x86_64-apple-darwin
cp target/x86_64-apple-darwin/release/smartcrop ../bin/smartcrop-macos-x86_64

cargo test --release --locked
```

### Native Static Build on Linux (x86-64 / ARM64)

```bash
sudo apt-get update && sudo apt-get install -y musl-tools
rustup target add x86_64-unknown-linux-musl

cd rust
cargo build --release --locked --target x86_64-unknown-linux-musl

# Verify static linking (should report "not a dynamic executable" or "statically linked")
ldd target/x86_64-unknown-linux-musl/release/smartcrop

cargo test --release --locked --target x86_64-unknown-linux-musl
cp target/x86_64-unknown-linux-musl/release/smartcrop ../bin/smartcrop-linux-x86_64
```

For Linux ARM64 on an ARM64 Linux host, substitute `aarch64-unknown-linux-musl` and `smartcrop-linux-aarch64`.

### Cross-Compiling Linux Static Binaries from macOS (`cargo-zigbuild`)

```bash
brew install zig
cargo install --locked cargo-zigbuild
rustup target add x86_64-unknown-linux-musl aarch64-unknown-linux-musl

cd rust
cargo zigbuild --release --locked --target x86_64-unknown-linux-musl
cargo zigbuild --release --locked --target aarch64-unknown-linux-musl

cp target/x86_64-unknown-linux-musl/release/smartcrop ../bin/smartcrop-linux-x86_64
cp target/aarch64-unknown-linux-musl/release/smartcrop ../bin/smartcrop-linux-aarch64
```

> **Important:** Always verify cross-compiled Linux binaries on a real Linux host (or via the included GitHub Actions workflow).
