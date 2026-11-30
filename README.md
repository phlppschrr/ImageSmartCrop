# ImageSmartCrop for ProcessWire

**Automatic, local, content-aware smart cropping for ProcessWire CMS** — powered by [Zensally](https://github.com/imazen/zensally) `CropAnalyzerV2`.

`ImageSmartCrop` transparently calculates aesthetically strong crop rectangles whenever ProcessWire resizes an image to a target aspect ratio and no manual ProcessWire focus point or explicit cropping directive has been set.

- **100% local on the web server** — no external APIs, no cloud services, no daemon processes, no Python, no ONNX Runtime, no external model weights, and no GPU required.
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
2. **Manual ProcessWire focus points always win** (`$image->hasFocus === true`, unless caller explicitly sets `'focus' => false`). The module never writes automatic focus points onto the `Pageimage`.
3. **Automatic smart cropping** runs only when both target width and height are `> 0` and cropping is `true` (default). Proportional resizes such as `$image->width(800)` or `$image->height(600)` are never intercepted.
4. **Native fallback** — if the binary is unavailable, disabled, times out, or encounters an unsupported/corrupt image, ProcessWire seamlessly falls back to native cropping and records a concise entry in the `image-smart-crop` log without emitting frontend output.

---

## Repository Structure

ProcessWire module files live directly at the repository root so the module can be installed directly from GitHub via ProcessWire's module installer. Non-ProcessWire development files (`rust/`, `tests/`, `docs/`, `.github/`, etc.) are excluded automatically from GitHub ZIP exports via `.gitattributes` (`export-ignore`).

```text
ImageSmartCrop/
├── ImageSmartCrop.info.php        # ProcessWire module metadata
├── ImageSmartCrop.module.php      # Native Pageimage::size & lifecycle hooks
├── ImageSmartCropConfig.php       # Native ProcessWire ModuleConfig UI
├── SmartCropRunner.php            # Safe proc_open() runner, metadata cache, validation
├── bin/
│   ├── .htaccess                  # Blocks direct HTTP downloads of binaries
│   └── README.md
├── LICENSES/
│   ├── MIT                        # ProcessWire PHP module license
│   ├── AGPL-3.0                   # Rust CLI license (excluded from module ZIP export)
│   └── THIRD-PARTY-NOTICES.md     # Dependency & embedded model attribution
├── README.md
├── .gitattributes                 # Excludes dev/Rust/test files from GitHub ZIP exports
├── rust/                          # (export-ignore) Rust CLI crate (pinned Zensally)
├── tests/                         # (export-ignore) PHP & benchmark test suites
├── docs/                          # (export-ignore) Native & cross-build documentation
└── .github/workflows/build.yml    # (export-ignore) 4-platform CI & release workflow
```

---

## Installation (ProcessWire)

### Requirements

- ProcessWire `>= 3.0.180`
- PHP `>= 8.0` with `proc_open()` enabled and GD or IMagick
- Linux (`x86_64` or `aarch64`) or macOS (`aarch64` or `x86_64`)

### Steps

1. Install the module directly from GitHub in ProcessWire Admin (**Modules → New → Add Module From URL** using the GitHub archive ZIP URL), or copy the root module files (`ImageSmartCrop*.php`, `SmartCropRunner.php`, `bin/`) into `site/modules/ImageSmartCrop/`.
2. Place the prebuilt (or locally compiled) binary for your server platform in `site/modules/ImageSmartCrop/bin/` (or outside your webroot and configure **Custom Binary Path**):
   - `smartcrop-linux-x86_64` (Linux Intel/AMD, static musl)
   - `smartcrop-linux-aarch64` (Linux ARM64, static musl)
   - `smartcrop-macos-aarch64` (macOS Apple Silicon)
   - `smartcrop-macos-x86_64` (macOS Intel)
3. Ensure execute permissions on the binary:
   ```bash
   chmod +x site/modules/ImageSmartCrop/bin/smartcrop-linux-x86_64
   ```
4. In ProcessWire Admin, go to **Modules → Refresh → Install `ImageSmartCrop`**.
5. Open the module settings and confirm **Binary Availability & Compatibility Status** reports **Ready**.

> **Security recommendation:** On Nginx or shared hosts where `.htaccess` is ignored, either block `/site/modules/ImageSmartCrop/bin/` in your web server config or move the binary outside your webroot (for example `/home/user/bin/smartcrop-linux-x86_64`) and enter that absolute path in **Custom Binary Path**.

---

## Usage in ProcessWire Templates

No template changes are required:

```php
// Automatically smart-cropped when no manual focus point is set:
$thumb = $image->size(800, 600);
$hero  = $image->size(1600, 900);
$card  = $image->size(400, 400);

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
   - Smart-cropped variations use a compact native ProcessWire suffix (`-sc<8-hex-hash>`, e.g., `photo.800x600-sc3f91a0b2.jpg`), hashing the active mode, effective solver parameters, and binary version.
   - **Existing valid variations trigger zero CLI invocations** (the binary version probe is also cached on disk keyed by realpath + mtime + size).
   - Adding a manual focus point or disabling the module immediately switches back to ProcessWire's native `photo.800x600.jpg` without deleting unrelated variations.
   - When new solver parameters produce a replacement variation for the same image and dimensions, `Pageimage::createdVariation` automatically removes the superseded `-sc<oldhash>` file (and its `.webp` sibling) without any global cache wipe.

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

## Building & Testing

See [`docs/BUILD.md`](docs/BUILD.md) for complete native and cross-compilation instructions (`aarch64-apple-darwin`, `x86_64-apple-darwin`, `x86_64-unknown-linux-musl`, `aarch64-unknown-linux-musl`).

Run the automated test suites:

```bash
# Rust unit, EXIF, format, direct-vs-metadata parity, and CLI tests
cargo test --manifest-path rust/Cargo.toml --release

# PHP unit, security, cache lifecycle, and real-binary integration tests
php tests/php/run_tests.php rust/target/x86_64-unknown-linux-musl/release/smartcrop
php tests/php/test_module_hooks.php rust/target/x86_64-unknown-linux-musl/release/smartcrop
```

### Measured Linux `x86_64-unknown-linux-musl` Metrics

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

- **Rust CLI (`rust/`)**: Licensed under **AGPL-3.0-only** (see [`LICENSES/AGPL-3.0`](LICENSES/AGPL-3.0)), matching Zensally's open-source license. Full corresponding source code is included in this repository.
- **ProcessWire Module (`ImageSmartCrop*.php`, `SmartCropRunner.php`)**: Licensed under **MIT** (see [`LICENSES/MIT`](LICENSES/MIT)).
- **Third-Party & Model Weight Notices**: See [`LICENSES/THIRD-PARTY-NOTICES.md`](LICENSES/THIRD-PARTY-NOTICES.md). Review embedded model weight terms before public binary redistribution.
