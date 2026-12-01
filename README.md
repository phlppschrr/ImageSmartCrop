# ImageSmartCrop for ProcessWire

**Automatic, local, content-aware smart cropping for ProcessWire CMS** — powered by [Zensally](https://github.com/imazen/zensally) `CropAnalyzerV2`.

`ImageSmartCrop` transparently calculates aesthetically strong crop rectangles whenever ProcessWire resizes an image to a target aspect ratio and no manual ProcessWire focus point or explicit cropping directive has been set.

- **Ready to install directly from GitHub** — prebuilt, statically linked (Linux) and native (macOS) `smartcrop` binaries for all four supported platforms are bundled in `bin/`. No Rust toolchain or manual binary download is required.
- **100% local & offline on the web server** — no external APIs, no runtime downloads, no cloud services, no daemon processes, no Python, no ONNX Runtime, and no GPU required.
- **Drop-in ProcessWire integration** — existing templates (`$image->size(800, 600)`) work unchanged while ProcessWire's native GD / IMagick engines handle all cropping, resizing, sharpening, encoding, WebP generation, and variation caching.
- **Analyze once, crop anywhere** — runs Zensally `CropAnalyzerV2` (YuNet + 5-point landmarks, MicroSalNet v3 saliency, MediaPipe Selfie Segmentation, structural energy, horizon profile) once per image, persists native full-resolution (`64×48`) Zensally `CropMetadata` JSON, and solves any number of aspect ratios or solver configurations in milliseconds without re-running neural inference.

---

## Architecture

```text
Original Image (JPEG / PNG / WebP)
        │
        ▼  smartcrop analyze (once per image, on demand)
Zensally CropAnalyzerV2 (64×48 native CropMetadata JSON)
        │  stored in site/assets/cache/ImageSmartCrop/p<pageId>/
        ├──▶ smartcrop crop --ratio 16:9  ──┐
        ├──▶ smartcrop crop --ratio 4:3   ──┼──▶ {x, y, width, height}
        ├──▶ smartcrop crop --ratio 1:1   ──┤         │
        └──▶ smartcrop crop --ratio 9:16  ──┘         ▼
                                        ProcessWire Pageimage::size()
                                        (native cropExtra + GD / IMagick)
```

### Cropping Priority Rules

`ImageSmartCrop` strictly follows ProcessWire conventions:

1. **Explicit developer cropping instructions always win** (`cropping=false`, `'center'`, `'north'`, `'nw'`, `'x10y20'`, explicit `cropExtra`, `rotate`, `flip`, `autoRotation=false`, or `'smartcrop' => false`).
2. **Explicit per-call `smartcrop` overrides** (`'smartcrop' => true`, `'minimal'`, `'maximal'`, or a solver override array) explicitly opt in for that call — overriding a stored manual focus point (unless `'focus' => true` is also passed) and working even when the global `enabled` toggle is off.
3. **Manual ProcessWire focus points always win by default** (`$image->hasFocus === true`, unless `'focus' => false` or an explicit `'smartcrop'` opt-in is passed). The module never writes automatic focus points onto the `Pageimage`.
4. **Automatic smart cropping** runs only when both target width and height are `> 0` and cropping is `true` (default). Proportional resizes such as `$image->width(800)` or `$image->height(600)` are never intercepted.
5. **Native fallback** — if the binary is unavailable, disabled, times out, or encounters an unsupported/corrupt image, ProcessWire seamlessly falls back to native cropping and records a concise entry in the `image-smart-crop` log without emitting frontend output.

---

## Repository Structure

ProcessWire module files and prebuilt platform binaries live directly at the repository root so the module can be installed directly from GitHub via ProcessWire's native Module Installer. Non-ProcessWire development files (`rust/`, `tests/`, `docs/`, `.github/`, etc.) are excluded automatically from GitHub ZIP exports and Release archives via `.gitattributes` (`export-ignore`).

```text
ImageSmartCrop/
├── ImageSmartCrop.info.php            # ProcessWire module metadata
├── ImageSmartCrop.module.php          # Native Pageimage::size & lifecycle hooks
├── ImageSmartCropConfig.php           # Native ProcessWire ModuleConfig UI
├── SmartCropRunner.php                # Safe proc_open() runner, auto-chmod, metadata cache, validation
├── API.md                             # ProcessWire WireApiDocs / agent-ready API reference
├── bin/
│   ├── .htaccess                      # Blocks direct HTTP downloads on Apache
│   ├── README.md                      # Platform binary matrix & checksum verification
│   ├── smartcrop-linux-x86_64         # Linux x86-64 static musl binary
│   ├── smartcrop-linux-x86_64.sha256
│   ├── smartcrop-linux-aarch64        # Linux ARM64 static musl binary
│   ├── smartcrop-linux-aarch64.sha256
│   ├── smartcrop-macos-x86_64         # macOS Intel binary
│   ├── smartcrop-macos-x86_64.sha256
│   ├── smartcrop-macos-aarch64        # macOS Apple Silicon binary
│   └── smartcrop-macos-aarch64.sha256
├── LICENSES/
│   ├── MIT                            # ProcessWire PHP module license
│   ├── AGPL-3.0                       # Rust CLI binary license (included in module ZIPs)
│   └── THIRD-PARTY-NOTICES.md         # Corresponding source offer & third-party model notices
├── README.md
├── .gitattributes                     # Excludes dev/Rust/test/CI files from exported ZIPs
├── rust/                              # (export-ignore) Rust CLI crate (pinned Zensally)
├── tests/                             # (export-ignore) PHP, CI & benchmark test suites
├── docs/                              # (export-ignore) Build & CI/CD documentation
└── .github/                           # (export-ignore) CI workflows, verification scripts & manifest
```

---

## Installation (ProcessWire)

### Requirements

- ProcessWire `>= 3.0.180`
- PHP `>= 8.0` with `proc_open()` enabled and GD or IMagick
- Supported server platforms (all four binaries are bundled in `bin/`):
  - **Linux x86-64** (`smartcrop-linux-x86_64`, statically linked musl — no glibc version dependency)
  - **Linux ARM64** (`smartcrop-linux-aarch64`, statically linked musl)
  - **macOS Apple Silicon** (`smartcrop-macos-aarch64`)
  - **macOS Intel** (`smartcrop-macos-x86_64`)

### Direct Installation (3 Steps)

1. **Install the module**:
   - In ProcessWire Admin, go to **Modules → New → Add Module From URL** and install using either:
     - the latest versioned release archive (`ImageSmartCrop-module.zip` from [GitHub Releases](https://github.com/phlppschrr/ImageSmartCrop/releases)), or
     - the GitHub branch ZIP URL (`https://github.com/phlppschrr/ImageSmartCrop/archive/refs/heads/main.zip`),
   - or download and unpack the archive into `site/modules/ImageSmartCrop/`, then run **Modules → Refresh → Install `ImageSmartCrop`**.
2. **Open Module Configuration**:
   - Open `ImageSmartCrop` settings in ProcessWire Admin.
   - The module automatically detects your OS and CPU architecture, selects the matching binary from `bin/`, and safely restores execute permissions (`chmod 755` / preserving restrictive group/other read masks) if PHP's ZIP extractor stripped them.
   - Confirm **Binary Availability & Compatibility Status** shows **Ready**.
3. **Use ProcessWire normally**:
   - Existing `$image->size($width, $height)` calls automatically use smart cropping whenever no manual focus point or explicit cropping directive is set.

### Optional: Custom Binary Path (Outside Webroot)

If you prefer to store the binary outside the public webroot (or on a dedicated executable mount on strict shared hosting), copy the matching binary (for example `bin/smartcrop-linux-x86_64`) to a path such as `/home/account/bin/smartcrop-linux-x86_64`, ensure it is executable (`chmod 755 /home/account/bin/smartcrop-linux-x86_64`), and enter that absolute path in **Custom Binary Path** in the module configuration.

For security, `ImageSmartCrop` **never** modifies file permissions on custom binary paths and **never** performs runtime network downloads.

---

## Security & Shared Hosting Troubleshooting

### Protecting `bin/` from Direct HTTP Access

- **Apache**: `bin/.htaccess` automatically denies direct HTTP access (`Require all denied` / `Deny from all`).
- **Nginx**: Add a location block to deny direct HTTP downloads of bundled binaries and checksums:
  ```nginx
  location ~* ^/site/modules/ImageSmartCrop/bin/ {
      deny all;
      return 403;
  }
  ```
  Alternatively, move the matching binary outside the document root and set **Custom Binary Path**.

### Common Shared Hosting Issues

| Symptom in Module Status | Cause | Resolution |
|---|---|---|
| `PHP proc_open() is disabled` | `proc_open` is listed in `disable_functions` in `php.ini` | Enable `proc_open` in your PHP configuration / hosting panel. Until enabled, the module safely falls back to native ProcessWire cropping. |
| `Bundled binary exists ... automatic permission repair failed` | PHP `chmod()` is disabled, file ownership differs from PHP user, or filesystem is read-only | Set execute permission manually via SSH/SFTP: `chmod 755 site/modules/ImageSmartCrop/bin/smartcrop-linux-x86_64` |
| `Binary failed compatibility check (--version)` | Webroot partition is mounted `noexec`, OS policy blocks execution, or wrong architecture | Move the matching binary to an executable directory outside the webroot (e.g. `~/bin/`), run `chmod 755`, and set **Custom Binary Path**. |
| `Refusing to use symlinked bundled binary` | A symlink was placed inside `bin/` for an auto-detected filename | Replace the symlink with the real binary file or point **Custom Binary Path** to the external binary explicitly. |

---

## Usage in ProcessWire Templates

No template changes are required for default automatic smart cropping, and you can also override crop mode, solver parameters, or manual focus behavior per `$image->size()` call. See [`API.md`](API.md) for the complete ProcessWire API reference (`php index.php docs ImageSmartCrop`).

```php
// Automatically smart-cropped when no manual focus point is set:
$thumb = $image->size(800, 600);
$hero  = $image->size(1600, 900);
$card  = $image->size(400, 400);

// Explicitly force smart cropping even if a manual focus point is set
// (or when the global module "enabled" toggle is off):
$forced = $image->size(800, 600, ['smartcrop' => true]);

// Override crop mode for a single call (shorthand):
$tight = $image->size(400, 400, ['smartcrop' => 'maximal']);
$wide  = $image->size(1600, 900, ['smartcrop' => 'minimal']);

// Override individual Zensally solver parameters per call
// (accepts both camelCase module keys and native Zensally snake_case keys):
$avatar = $image->size(400, 400, [
    'smartcrop' => [
        'cropMode' => 'maximal', // or 'mode' => 'maximal'
        'zoomPadding' => 0.35,   // or 'zoom_padding' => 0.35
        'cutWeight' => 6.0,      // or 'cut_weight' => 6.0
        'minScaleFloor' => 0.4,  // or 'min_scale_floor' => 0.4
    ],
]);

// Untouched — proportional scaling:
$wide = $image->width(800);
$tall = $image->height(600);

// Untouched — explicit cropping directives are respected:
$centered = $image->size(800, 600, ['cropping' => 'center']);
$topCrop  = $image->size(800, 600, ['cropping' => 'north']);
$noCrop   = $image->size(800, 600, ['cropping' => false]);
$optOut   = $image->size(800, 600, ['smartcrop' => false]);
```

---

## Configuration

All module settings use standard ProcessWire Inputfields and default directly to Zensally's native `SatCropConfig::default()` values.

### Basic Settings

- **Enable automatic smart cropping**: Master toggle (disabling immediately restores native ProcessWire variations without deleting cached files).
- **Crop Mode**:
  - `Minimal` *(default)* — Preserves maximum frame area while shifting (or stepping slightly down to 85% scale) to avoid slicing faces or subject silhouettes.
  - `Maximal` — Zooms tightly onto the primary detected subject/face with configurable padding.
- **Custom Binary Path**: Optional absolute path to the `smartcrop` binary (overrides auto-detection in `bin/`).

### Advanced Zensally Solver Parameters

Verified directly against `imazen/zensally` (`crates/zensally/src/sat_crop.rs`, commit `137abc9be10d225edbd6e6c7d6f3ddc13e06ab2f`):

| Parameter | CLI Flag | Mode Scope | Zensally Default | Effect |
|---|---|---|---:|---|
| `band` | `--band` | Minimal & Maximal | `1` | Border strip width (in `64×48` grid cells) evaluated for edge-cut penalties |
| `cut_weight` | `--cut-weight` | Minimal & Maximal | `4.0` | Penalty weight for slicing foreground/subject contours at crop borders |
| `thirds_weight` | `--thirds-weight` | Minimal & Maximal | `0.25` | Bonus for salient focal energy near interior rule-of-thirds intersections |
| `horizon_weight` | `--horizon-weight` | Minimal & Maximal | `0.5` | Bonus for aligning strong horizon rows with upper/lower third lines |
| `uncaptured_weight` | `--uncaptured-weight` | Maximal only | `2.0` | Penalty for primary subject energy excluded from the zoomed crop |
| `area_weight` | `--area-weight` | Maximal only | `0.15` | Penalty proportional to crop area fraction to encourage tighter zoom |
| `zoom_padding` | `--zoom-padding` | Maximal only | `0.5` | Breathing room around detected subject as a fraction of subject size |
| `min_scale_floor` | `--min-scale-floor` | Maximal only | `0.3` | Lower bound on zoomed crop size as a fraction of the largest aspect fit |

Maximal-only fields are automatically hidden in the ProcessWire admin UI unless **Maximal** mode is selected (`showIf = 'cropMode=maximal'`). A **Reset to native Zensally defaults** checkbox restores all parameters cleanly on save.

---

## Caching & Invalidation

`ImageSmartCrop` cleanly separates **neural analysis caching** from **image variation caching**:

1. **Persistent Neural Metadata Cache** (`site/assets/cache/ImageSmartCrop/p<pageId>/`)
   - Non-public directory blocked from direct HTTP access by ProcessWire's `.htaccess`.
   - Stores raw, unmodified Zensally `CropMetadata` JSON (`<hash>.<mtime>.<size>.<binVerHash>.crop.json`).
   - Protected against concurrent writes and partial files via exclusive `flock()` + atomic temp-file `rename()`.
   - Reused across all target aspect ratios, output resolutions, crop mode switches, and solver weight changes.
   - Automatically invalidated and refreshed when the original image changes, the binary/analyzer version changes, or a cached file is corrupted.
   - Automatically cleaned up via hooks on `Pageimage::install`, `Pagefiles::delete`, `Pages::deleted`, and module `uninstall()`.

2. **ProcessWire Image Variation Cache** (`site/assets/files/<pageId>/`)
   - Default smart-cropped variations use a compact native ProcessWire suffix (`-sc<8-hex-hash>`, e.g., `photo.800x600-sc3f91a0b2.jpg`), hashing the active mode, effective solver parameters, and binary version.
   - Variations created with per-call solver overrides use `-sco<8-hex-hash>` (e.g., `photo.800x600-sco9a8b7c6d.jpg`) so multiple smart-crop styles at the exact same dimensions coexist cleanly without deleting each other.
   - **Existing valid variations trigger zero CLI invocations** (the binary version probe is also cached on disk keyed by realpath + mtime + size, so module updates automatically re-probe).
   - Adding a manual focus point or disabling the module immediately switches back to ProcessWire's native `photo.800x600.jpg` without deleting unrelated variations.
   - When new module solver parameters produce a replacement default variation for the same image and dimensions, `Pageimage::createdVariation` automatically removes the superseded `-sc<oldhash>` file (and its `.webp` sibling) without any global cache wipe and without touching per-call `-sco<hash>` overrides.

---

## CI/CD, Automated Binary Distribution & Releases

GitHub Actions (`.github/workflows/build.yml`) automates cross-platform builds, testing, binary commits, and versioned releases without unnecessary Rust recompilation:

- **Change-aware Rust builds**: A deterministic SHA-256 fingerprint (`.github/scripts/rust-fingerprint.sh`) covers `rust/Cargo.toml`, `rust/Cargo.lock`, `rust/src/**`, `rust/build.rs`, Cargo/toolchain configs, embedded resources, and the bounded Rust build config block in `.github/workflows/build.yml`. Pure PHP, test, README, documentation, or license changes **skip Rust compilation** and run PHP tests directly against the verified `bin/smartcrop-linux-x86_64` in the repository.
- **Automatic binary commits on `main`**: Whenever Rust builds run on `main` (source/dependency change, missing/corrupt binary, or manual `force_rebuild`) and all 4 platform builds + Rust tests + PHP integration tests pass, the `commit-binaries` job verifies SHA-256 integrity, checks that `origin/main` has not received newer Rust changes, and atomically commits all 4 binaries + portable `.sha256` files + `.github/build-manifest.json` using the built-in `GITHUB_TOKEN` (which never triggers recursive workflow loops).
- **Manual force rebuild**: Trigger **Actions → Build, Test & Distribute ImageSmartCrop → Run workflow** with `force_rebuild: true` to recompile all four binaries on demand.
- **Versioned GitHub Releases (`v*` tags)**: Pushing a tag such as `v1.0.0` reuses the already verified binaries if they match the tag's Rust source fingerprint (no wasted rebuild), or compiles & tests matching binaries if the tag's binaries are stale/missing — without mutating the tag or committing back to `main`. The release publishes a complete, directly installable `ImageSmartCrop-module.zip` (with `ImageSmartCrop/` root directory, PHP files, all 4 binaries + `.sha256` files, `.htaccess`, `README.md`, `LICENSES/MIT`, `LICENSES/AGPL-3.0`, and `LICENSES/THIRD-PARTY-NOTICES.md`) alongside individual platform binaries and checksums.

See [`docs/BUILD.md`](docs/BUILD.md) for full CI/CD architecture details and optional manual native/cross-compilation instructions.

---

## CLI Interface (`smartcrop`)

### Coordinate System

All coordinates emitted by `smartcrop crop` are **integer pixels in the EXIF-orientation-corrected original image**:
- Origin `(0, 0)` is the top-left corner.
- `x` increases rightward (`0 <= x < orig_width`), `y` increases downward (`0 <= y < orig_height`).
- Every output satisfies `width >= 1`, `height >= 1`, `x + width <= orig_width`, and `y + height <= orig_height`.
- ProcessWire's `ImageSizerEngineGD` and `ImageSizerEngineIMagick` both apply EXIF `autoRotation` before executing `cropExtra`, so coordinates map 1:1 with zero transformation.

### `smartcrop analyze`

Analyzes a JPEG, PNG, or WebP image once with `CropAnalyzerV2` and writes native full-resolution (`64×48`) Zensally `CropMetadata` JSON to `stdout`:

```bash
smartcrop analyze original.jpg > image.crop.json
```

### `smartcrop crop`

Computes an optimal crop rectangle from existing `CropMetadata` JSON without re-decoding the image or re-running neural inference:

```bash
smartcrop crop image.crop.json \
  --width 2400 \
  --height 1600 \
  --ratio 16:9
```

With explicit solver overrides (only specified options override `SatCropConfig::default()`):

```bash
smartcrop crop image.crop.json \
  --width 2400 \
  --height 1600 \
  --ratio 16:9 \
  --mode minimal \
  --cut-weight 4.0 \
  --thirds-weight 0.25 \
  --horizon-weight 0.5
```

Output (`stdout` only; errors are written to `stderr` with non-zero exit codes):

```json
{"x":120,"y":45,"width":960,"height":540}
```

Supported `--ratio` formats: `W:H` (`16:9`, `4:3`, `800:600`), `WxH` (`800x600`), or positive decimal (`1.5`).

---

## Measured Linux `x86_64-unknown-linux-musl` Metrics

Measured locally on Linux x86-64 with the statically linked release binary (`tests/bench_linux.py`, 2400×1600 JPEG):

| Metric | Measured Value |
|---|---|
| Static musl binary size (stripped, 3 models embedded) | `22.20 MiB` (`23,277,624` bytes) |
| First CLI `analyze` call (startup + JPEG decode + model init + inference) | `~671–760 ms` |
| Subsequent `crop` call from cached `64×48` JSON metadata (`12.6 KB`) | `~9.6–10.2 ms` avg |
| Peak process RSS memory (`analyze`) | `~59–68 MiB` |
| Cached ProcessWire variation hit | `0` CLI invocations |

**Direct vs. `CropMetadata` parity note:** Because Zensally's `CropMetadata` stores `u8`-quantized `64×48` cue planes, spot checks comparing direct `CropAnalyzerV2::build_integral_map()` against serialized `CropMetadata::to_json()`/`from_json()` showed near-exact parity in `Minimal` mode (`IoU 0.91–1.00`, exact pixel matches on `4:3` and `1:1`) and occasional single-step zoom-ladder shifts in `Maximal` mode (`IoU 0.69–0.90`) on near-tied zoom candidates. Full `64×48` metadata resolution is retained by default (not reduced to `32×24`).

---

## Credits & Acknowledgments

`ImageSmartCrop` is built directly on **[Zensally](https://github.com/imazen/zensally)** by **Lilith River** ([Imazen](https://www.imazen.io/)). Huge thanks to Lilith River for creating a fast, pure-Rust, dependency-free neural saliency, face detection, and summed-area-table smart-cropping library that makes local, high-quality smart cropping practical even on standard PHP shared hosting.

---

## Licensing

- **ProcessWire PHP Module (`ImageSmartCrop*.php`, `SmartCropRunner.php`)**: Licensed under **MIT** (see [`LICENSES/MIT`](LICENSES/MIT)). The module invokes the `smartcrop` CLI binary as a separate process via `proc_open()`.
- **Rust CLI (`rust/`) & Bundled Binaries (`bin/smartcrop-*`)**: Licensed under **AGPL-3.0-only** (see [`LICENSES/AGPL-3.0`](LICENSES/AGPL-3.0)), matching Zensally's open-source license. Complete corresponding source code and build definitions are available at https://github.com/phlppschrr/ImageSmartCrop.
- **Embedded Model Weights & Third-Party Notices**: The `smartcrop` binaries embed three models from [Zensally](https://github.com/imazen/zensally): **YuNet** (MIT), **MediaPipe Selfie Segmentation** (Apache-2.0), and **MicroSalNet v3** (trained by Imazen on `DUTS-TR` with `U²-Netp` distillation). See [`LICENSES/THIRD-PARTY-NOTICES.md`](LICENSES/THIRD-PARTY-NOTICES.md) for upstream licenses, academic training-data provenance, and attribution details. Users should review upstream model terms for their own commercial use or redistribution.
