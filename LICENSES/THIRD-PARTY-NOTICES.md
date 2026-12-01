# Third-Party Notices, Corresponding Source & Embedded Models

This repository contains two decoupled components that communicate across a
process boundary (`smartcrop analyze` and `smartcrop crop` invoked via PHP
`proc_open()` using CLI arguments and `stdout` JSON):

1. **ProcessWire PHP module (`ImageSmartCrop.info.php`, `ImageSmartCrop.module.php`,
   `ImageSmartCropConfig.php`, `SmartCropRunner.php`)**:
   Licensed under **MIT** (full text in [`LICENSES/MIT`](MIT)).
2. **Rust CLI source (`rust/`) and prebuilt binaries (`bin/smartcrop-*`)**:
   Licensed under **AGPL-3.0-only** (full text in [`LICENSES/AGPL-3.0`](AGPL-3.0)),
   matching the open-source license of `zensally` and `zensally-tract`.

Both `LICENSES/MIT` and `LICENSES/AGPL-3.0` are included in every exported module
archive and release ZIP. This document is provided for transparency and attribution
only and does not constitute legal advice.

---

## Corresponding Source Code Offer (AGPL-3.0)

Every prebuilt `smartcrop-*` binary distributed in a GitHub Release (inside
`ImageSmartCrop-module.zip` or as an individual platform asset) is compiled from
the corresponding source code, locked dependency graph, and CI build definitions
published in this repository:

- **Repository**: https://github.com/phlppschrr/ImageSmartCrop
- **Rust CLI source & manifest**: `rust/src/`, `rust/Cargo.toml`, `rust/Cargo.lock`
- **Build workflow & verification scripts**: `.github/workflows/build.yml`, `.github/scripts/`
- **Traceability manifest**: `build-manifest.json` attached to each GitHub Release
  (maps each binary's SHA-256 and byte size to the `built_from_commit` Git SHA and
  `source_fingerprint`)
- **Pinned upstream Zensally source**: https://github.com/imazen/zensally/tree/137abc9be10d225edbd6e6c7d6f3ddc13e06ab2f

ProcessWire module ZIP archives exclude development directories (`rust/`, `.github/`,
`docs/`, `tests/`) via `.gitattributes`. Users installing from a ZIP archive can
obtain the complete corresponding source code and build definitions at any time from
the repository URL and release tag/commit listed above.

---

## Primary Upstream Dependencies

### Zensally (`zensally`, `zensally-micro`, `zensally-tract`)
- **Upstream**: https://github.com/imazen/zensally
- **Author**: Lilith River / Imazen
- **Pinned Commit**: `137abc9be10d225edbd6e6c7d6f3ddc13e06ab2f`
- **License**: `AGPL-3.0-only OR LicenseRef-Imazen-Commercial` (used in `ImageSmartCrop` under `AGPL-3.0-only`)
- **Upstream notice** (from Zensally `README.md` at the pinned commit):
  > *"The embedded model weights originate from third-party projects and carry their own upstream terms; review them before redistribution."*

### Other Key Rust Crates (from `rust/Cargo.lock`)
- `tract-onnx` / `tract-core` (Sonos): `Apache-2.0 OR MIT`
- `image` (image-rs): `MIT OR Apache-2.0`
- `clap`: `MIT OR Apache-2.0`
- `archmage` / `magetypes` / `magemath` / `zenflate` (Imazen): `MIT OR Apache-2.0`

### ProcessWire
- **Upstream**: https://github.com/processwire/processwire
- **License**: `MPL-2.0`

---

## Embedded Neural Models (`analyzer_v2`)

Building `zensally-tract` with `default-features = false, features = ["analyzer_v2"]`
embeds three upstream models from Zensally commit `137abc9be10d225edbd6e6c7d6f3ddc13e06ab2f`:

### 1. YuNet (`crates/zensally-tract/models/yunet_2023mar.onnx.gz`)
- **Role**: Anchor-free face detection with 5-point facial landmarks.
- **Upstream source**: OpenCV Zoo (`opencv/opencv_zoo`, `models/face_detection_yunet`).
- **Upstream license**: **MIT License** (`Copyright (c) 2020 Shiqi Yu`).
- **Training-data provenance**: Trained on the **WIDER FACE** academic benchmark dataset.

### 2. MediaPipe Selfie Segmentation (`crates/zensally-tract/models/selfie_seg.onnx.gz`)
- **Role**: Person foreground matte segmentation (ONNX conversion simplified for `tract`).
- **Upstream source**: Google MediaPipe Selfie Segmentation.
- **Upstream license**: **Apache License, Version 2.0** (`Copyright Google LLC`).
- **Model card note**: Surveillance and identity recognition are listed as out of scope in Google's MediaPipe Selfie Segmentation model card.

### 3. MicroSalNet v3 (`crates/zensally-tract/models/microsalnet_v3ds_w24.onnx.gz`)
- **Role**: Visual saliency and foreground matte estimation (`zensally-micro::W24MicroModel`).
- **Upstream source**: Imazen / Zensally (`training/train_v3ds.py`).
- **Upstream license**: Distributed within `imazen/zensally` (`AGPL-3.0-only OR LicenseRef-Imazen-Commercial`) without a separate standalone weight license file.
- **Training-data provenance**: Trained by Imazen on the **DUTS-TR** academic saliency dataset with knowledge distillation from **U²-Netp** (`xuebinqin/U-2-Net`, **Apache-2.0**). `DUTS-TR` is an academic research dataset incorporating imagery from ImageNet DET and SUN.

### Upstream Terms Notice

In line with upstream `imazen/zensally`, the embedded model weights carry their own
upstream licenses and academic training-data provenance (including `DUTS-TR` for
`MicroSalNet v3` and `WIDER FACE` for `YuNet`). Users should review the upstream
model and dataset terms for their own commercial use or redistribution.
