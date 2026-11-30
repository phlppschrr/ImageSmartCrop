# Building `smartcrop` Binaries

`smartcrop` is a self-contained Rust CLI binary powered by [Zensally](https://github.com/imazen/zensally) (`CropAnalyzerV2`: YuNet + MicroSalNet v3 + SelfieSeg) with all model weights embedded directly into the executable via `include_bytes!`.

No runtime dependencies (no Rust, Python, ONNX Runtime, Docker, Node.js, external model files, or GPU) are needed on the target web server.

## Prerequisites

- **Rust >= 1.91** (required by `zensally` / `tract-onnx 0.23`, Rust 2024 edition)
- Reproducible pinned dependency lockfile: `rust/Cargo.lock`
- Do **not** set `-C target-cpu=native` when building distributable binaries. Zensally uses runtime CPU feature dispatch via `archmage`/`magetypes` (`SSE2` baseline on `x86_64`, `NEON` baseline on `aarch64`), automatically selecting AVX2/AVX-512 when available at runtime while remaining portable to generic x86-64 v1 CPUs on shared hosting.

---

## Target Matrix

| Platform | Rust Target | Output Binary Name | Linking |
|---|---|---|---|
| macOS Apple Silicon | `aarch64-apple-darwin` | `smartcrop-macos-aarch64` | Native macOS (libSystem) |
| macOS Intel | `x86_64-apple-darwin` | `smartcrop-macos-x86_64` | Native macOS (libSystem) |
| Linux Intel/AMD | `x86_64-unknown-linux-musl` | `smartcrop-linux-x86_64` | Fully static (musl) |
| Linux ARM64 | `aarch64-unknown-linux-musl` | `smartcrop-linux-aarch64` | Fully static (musl) |

---

## 1. Native Build on macOS (Apple Silicon / Intel)

```bash
cd rust

# Apple Silicon (native on M1/M2/M3/M4)
rustup target add aarch64-apple-darwin
cargo build --release --locked --target aarch64-apple-darwin
cp target/aarch64-apple-darwin/release/smartcrop ../processwire/bin/smartcrop-macos-aarch64

# Intel macOS (cross-compiled natively from Apple Silicon macOS)
rustup target add x86_64-apple-darwin
cargo build --release --locked --target x86_64-apple-darwin
cp target/x86_64-apple-darwin/release/smartcrop ../processwire/bin/smartcrop-macos-x86_64
```

Run tests locally:

```bash
cargo test --release --locked
```

---

## 2. Native Static Build on Linux (x86-64 / ARM64)

On Debian/Ubuntu:

```bash
sudo apt-get update && sudo apt-get install -y musl-tools
rustup target add x86_64-unknown-linux-musl

cd rust
cargo build --release --locked --target x86_64-unknown-linux-musl

# Verify static linking (should report "not a dynamic executable" or "statically linked")
ldd target/x86_64-unknown-linux-musl/release/smartcrop

# Execute and verify on Linux
cargo test --release --locked --target x86_64-unknown-linux-musl
cp target/x86_64-unknown-linux-musl/release/smartcrop ../processwire/bin/smartcrop-linux-x86_64
```

For Linux ARM64 on an ARM64 Linux host, substitute `aarch64-unknown-linux-musl` and `smartcrop-linux-aarch64`.

---

## 3. Cross-Compiling Linux Static Binaries from macOS (`cargo-zigbuild`)

Because `smartcrop` + `zensally` + `tract-onnx` + `image` (`jpeg`, `png`, `webp`) are pure Rust with no system C library dependencies, [`cargo-zigbuild`](https://github.com/rust-cross/cargo-zigbuild) provides a clean, Docker-free cross-compilation path from Apple Silicon macOS:

```bash
brew install zig
cargo install --locked cargo-zigbuild

rustup target add x86_64-unknown-linux-musl aarch64-unknown-linux-musl

cd rust
cargo zigbuild --release --locked --target x86_64-unknown-linux-musl
cargo zigbuild --release --locked --target aarch64-unknown-linux-musl

cp target/x86_64-unknown-linux-musl/release/smartcrop ../processwire/bin/smartcrop-linux-x86_64
cp target/aarch64-unknown-linux-musl/release/smartcrop ../processwire/bin/smartcrop-linux-aarch64
```

> **Important:** Compilation alone does not prove runtime compatibility. Always execute and test cross-compiled Linux binaries on a real Linux host (or via Docker / the included GitHub Actions workflow `.github/workflows/build.yml`).

---

## 4. Automated CI & Release Builds

The workflow `.github/workflows/build.yml` builds and executes native tests on all four target platforms (`ubuntu-latest`, `ubuntu-24.04-arm`, `macos-14`, `macos-13`), verifies static musl linking via `ldd`, runs the PHP test suite against the compiled Linux binary, and attaches all four binaries + SHA-256 checksums + an installable `ImageSmartCrop-module.zip` to tagged `v*` GitHub Releases.
