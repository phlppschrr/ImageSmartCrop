# Building, CI/CD & Release Process (`smartcrop`)

`smartcrop` is a self-contained Rust CLI binary powered by [Zensally](https://github.com/imazen/zensally) (`CropAnalyzerV2`: YuNet + MicroSalNet v3 + SelfieSeg) with all model weights embedded directly into the executable via `include_bytes!`.

Prebuilt binaries for all four supported platforms are distributed exclusively via **GitHub Releases** inside `ImageSmartCrop-module.zip` (and as individual platform assets), rather than committed to `main`, keeping the Git repository lightweight while ensuring macOS-to-Linux dev/deploy workflows work out of the box. Manual compilation below is strictly optional (for local development, auditing, or custom environments).

---

## 1. Automated GitHub Actions Pipeline (`.github/workflows/build.yml`)

The CI/CD workflow separates change detection, Linux CI builds, PHP integration testing, cross-platform release target builds, and GitHub Release publishing into five jobs with least-privilege permissions (`contents: read` by default; `contents: write` **only** on the `release` job):

1. **`detect-changes`**:
   - Computes a deterministic SHA-256 `source_fingerprint` via `.github/scripts/rust-fingerprint.sh --source` over:
     - `rust/Cargo.toml`, `rust/Cargo.lock`, `rust/src/**`, `rust/build.rs`
     - `rust/.cargo/**`, `.cargo/**`, `rust-toolchain`, `rust-toolchain.toml`, `rust/rust-toolchain*`
     - Any non-test, non-markdown resource/model files under `rust/` (excluding `rust/target/` and `rust/tests/`)
     - The bounded `# >>> RUST-BUILD-CONFIG-START` … `# <<< RUST-BUILD-CONFIG-END` sections of `.github/workflows/build.yml`
   - Computes a separate `test_fingerprint` over `rust/tests/**`.
   - Reads and validates `version` from `ImageSmartCrop.info.php` via `.github/scripts/read-version.sh` and checks whether tag `v<version>` already exists on `origin` (determining `should_release`).
   - Queries the latest published GitHub Release via `gh api` and downloads its attached `build-manifest.json` asset to check whether all 4 binaries + checksums exist and match `source_fingerprint` and `test_fingerprint`.
   - **Skips Rust compilation** on PHP/docs-only changes when the latest GitHub Release already matches both `source_fingerprint` and `test_fingerprint`.
   - **Triggers Rust compilation** when:
     - Any Rust build input (`source_fingerprint`) changed relative to the latest release,
     - Rust integration tests (`test_fingerprint`) changed,
     - No previous release with a valid `build-manifest.json` and all 4 platform binaries exists, or
     - `workflow_dispatch` is triggered with `force_rebuild: true`.

2. **`build-linux`** *(runs when `needs_rust_build == 'true'` or `needs_rust_tests == 'true'`)*:
   - Compiles `x86_64-unknown-linux-musl` (`smartcrop-linux-x86_64`) on `ubuntu-latest` with Cargo caching (`Swatinem/rust-cache@v2`).
   - Verifies static musl linking (`ldd`), runs `cargo test --release --locked`, runs CLI smoke tests, emits a portable relative-filename `.sha256`, and uploads the artifact for `test-php` and (if releasing) `release`.
   - On PRs and non-release pushes to `main`, only Linux x86-64 is built — avoiding wasted macOS/ARM64 runner minutes.

3. **`test-php`** *(always runs when `detect-changes` succeeds and `build-linux` succeeded or was skipped)*:
   - When `build-linux` ran, downloads and verifies the freshly compiled `smartcrop-linux-x86_64` artifact.
   - When `build-linux` was skipped (PHP/docs-only change), downloads `smartcrop-linux-x86_64` and `smartcrop-linux-x86_64.sha256` from the latest GitHub Release via `gh release download` and verifies SHA-256.
   - Runs `php -l`, `tests/php/run_tests.php`, `tests/php/test_module_hooks.php`, `tests/php/test_module_config.php`, and `tests/ci/test_ci_scripts.sh`.

4. **`build-release-targets`** *(runs only when `should_release == 'true'`, `needs_rust_build == 'true'`, and `test-php` succeeds)*:
   - Compiles, verifies, and runs native Rust tests + CLI smoke tests on the remaining three release platforms in parallel:
     - `ubuntu-24.04-arm` → `aarch64-unknown-linux-musl` (`smartcrop-linux-aarch64`, verified static via `ldd`)
     - `macos-15` → `aarch64-apple-darwin` (`smartcrop-macos-aarch64`)
     - `macos-15-intel` → `x86_64-apple-darwin` (`smartcrop-macos-x86_64`)
   - Uses per-target Cargo caching (`Swatinem/rust-cache@v2` keyed by `${{ matrix.target }}`).

5. **`release`** *(runs on push to `main` when `v<version>` from `ImageSmartCrop.info.php` does not exist yet, or on a manual `v*` tag push, after all tests succeed; only job with `contents: write`)*:
   - Never commits binaries back to `main` and never triggers recursive workflow runs (tags created via the GitHub Releases API using `GITHUB_TOKEN` do not fire `on: push: tags`).
   - When `needs_rust_build == 'true'`, downloads all 4 freshly built artifacts (`build-linux` + `build-release-targets`), verifies SHA-256 checksums, and generates `build-manifest.json`.
   - When `needs_rust_build == 'false'` (PHP/docs-only release), downloads and verifies all 4 binaries + checksums + `build-manifest.json` from the previous GitHub Release (zero Rust recompilation).
   - Packages a complete, directly installable `ImageSmartCrop-module.zip` (with `ImageSmartCrop/` root directory, PHP files, all 4 verified executable binaries + `.sha256` files, `bin/.htaccess`, `bin/README.md`, `README.md`, `API.md`, `LICENSES/MIT`, `LICENSES/AGPL-3.0`, and `LICENSES/THIRD-PARTY-NOTICES.md`) and publishes it alongside `ImageSmartCrop-module.zip.sha256`, the individual platform binaries/checksums, and `build-manifest.json` on GitHub Releases.

### Creating a New Release (Recommended)

1. Update `'version'` in `ImageSmartCrop.info.php` (for example `'0.1.0'` → `'0.2.0'`).
2. Commit and push to `main` (or merge a PR into `main`).
3. GitHub Actions runs tests, builds or reuses all 4 binaries, automatically creates tag `v0.2.0`, and publishes the GitHub Release — updating the stable download URL immediately:
   ```text
   https://github.com/phlppschrr/ImageSmartCrop/releases/latest/download/ImageSmartCrop-module.zip
   ```

Manual `v*` tag pushes (`git tag -a v0.2.0 -m "Release v0.2.0" && git push origin v0.2.0`) are also supported.

### Manual Force Rebuild

To force recompiling Rust binaries (for example after a Rust compiler upgrade):

1. Open **Actions → Build, Test & Release ImageSmartCrop** on GitHub.
2. Click **Run workflow**, select branch `main`, enable **`force_rebuild`**, and run.
   *(If `ImageSmartCrop.info.php`'s `v<version>` tag does not exist yet, this also publishes the release with freshly compiled binaries for all 4 platforms.)*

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
- **No binaries in Git / No Git LFS**: Binaries are distributed exclusively through GitHub Releases (`ImageSmartCrop-module.zip`) so Git clones stay tiny while ProcessWire's "Add Module From URL" installer works directly against the release ZIP URL.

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
