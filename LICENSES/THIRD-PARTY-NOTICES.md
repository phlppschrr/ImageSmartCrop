# Third-Party Notices, Corresponding Source & Model Weight Audit

This repository ships two decoupled components that communicate strictly across a
documented process boundary (`smartcrop analyze` / `smartcrop crop` over CLI arguments
and `stdout` JSON):

1. **Prebuilt Rust CLI binaries (`bin/smartcrop-*`) and Rust CLI source (`rust/`)**:
   Licensed under **AGPL-3.0-only** (full license text in [`LICENSES/AGPL-3.0`](AGPL-3.0)),
   matching the open-source license of `zensally` and `zensally-tract`.
2. **ProcessWire PHP module (`ImageSmartCrop.info.php`, `ImageSmartCrop.module.php`,
   `ImageSmartCropConfig.php`, `SmartCropRunner.php`)**:
   Licensed under **MIT** (full license text in [`LICENSES/MIT`](MIT)) as a standalone
   ProcessWire module invoking an external CLI binary.
   *Legal notice:* No formal legal advice or warranty is implied regarding license
   boundary separation between MIT-licensed PHP code and AGPL-3.0-only binaries when
   bundled in a single archive. Both `LICENSES/MIT` and `LICENSES/AGPL-3.0` are included
   in every exported module archive and release ZIP.

---

## Corresponding Source Code Offer (AGPL-3.0)

Every prebuilt `smartcrop-*` binary distributed in `bin/` or attached to a GitHub Release
is compiled from the exact corresponding source code, locked dependency graph, and CI build
definitions published in this repository:

- **Repository**: https://github.com/phlppschrr/ImageSmartCrop
- **Rust CLI source & manifest**: `rust/src/`, `rust/Cargo.toml`, `rust/Cargo.lock`
- **Automated build workflow & verification scripts**: `.github/workflows/build.yml`, `.github/scripts/`
- **Traceability manifest**: `.github/build-manifest.json` (maps each committed binary's SHA-256
  and byte size to the exact `built_from_commit` Git SHA and deterministic `source_fingerprint`)
- **Pinned upstream Zensally source**: https://github.com/imazen/zensally/tree/137abc9be10d225edbd6e6c7d6f3ddc13e06ab2f

Because ProcessWire ZIP archives exclude development directories (`rust/`, `.github/`, `docs/`,
`tests/`) via `.gitattributes` to keep CMS installations clean, users who install the module
from a ZIP archive can obtain the full matching corresponding source code and build scripts
at any time from the repository URL and tag/commit listed above.

---

## Primary Upstream Dependencies

### Zensally (`zensally`, `zensally-micro`, `zensally-tract`)
- **Upstream**: https://github.com/imazen/zensally
- **Author**: Lilith River / Imazen
- **Pinned Commit**: `137abc9be10d225edbd6e6c7d6f3ddc13e06ab2f`
- **License**: `AGPL-3.0-only OR LicenseRef-Imazen-Commercial` (used in `ImageSmartCrop` under `AGPL-3.0-only`)
- **Upstream caveat** (quoted verbatim from Zensally `README.md` at pinned commit):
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

## Embedded Neural Model Weights Audit (`analyzer_v2`)

Compiling `zensally-tract` with `default-features = false, features = ["analyzer_v2"]`
activates features `yunet`, `microsalnet` (which pulls in `zensally-micro`), and `selfie_seg`.
The following upstream neural model weights were verified directly in Zensally commit
`137abc9be10d225edbd6e6c7d6f3ddc13e06ab2f`:

### 1. YuNet (`crates/zensally-tract/models/yunet_2023mar.onnx.gz`, 202,207 bytes)
- **Role**: Anchor-free face detection with 5-point facial landmarks (`zensally-tract/src/yunet.rs`).
- **Upstream source**: OpenCV Zoo — `opencv/opencv_zoo` (`models/face_detection_yunet`).
- **Upstream model license**: **MIT License** (`Copyright (c) 2020 Shiqi Yu`, per `models/face_detection_yunet/LICENSE` in `opencv/opencv_zoo`).
- **Training dataset provenance**: Trained on the **WIDER FACE** benchmark dataset (whose dataset homepage notes research use; OpenCV Zoo explicitly distributes the trained YuNet weights under the MIT License).
- **Redistribution status**: Permissively licensed (`MIT`) upstream; preserve the MIT copyright notice.

### 2. MediaPipe Selfie Segmentation (`crates/zensally-tract/models/selfie_seg.onnx.gz`, 265,116 bytes)
- **Role**: Person foreground matte segmentation (`zensally-tract/src/selfie_seg.rs`, ONNX conversion simplified for `tract`).
- **Upstream source**: Google MediaPipe Selfie Segmentation.
- **Upstream model license**: **Apache License, Version 2.0** (`Copyright Google LLC`, per MediaPipe repository and official MediaPipe Selfie Segmentation Model Card).
- **Model card out-of-scope notice**: Surveillance and identity recognition are explicitly out of scope per Google's model card.
- **Redistribution status**: Permissively licensed (`Apache-2.0`) upstream; compatible with AGPL-3.0 redistribution with attribution.

### 3. MicroSalNet v3ds-w24 (`crates/zensally-tract/models/microsalnet_v3ds_w24.onnx.gz`, 706,570 bytes)
- **Role**: General visual saliency & foreground matte estimation executed via `zensally-micro::W24MicroModel` (`crates/zensally-micro/src/w24.rs`).
- **Upstream source**: Imazen / Zensally (`training/train_v3ds.py` in `imazen/zensally`).
- **Training provenance** (verified in `training/train_v3ds.py` and `crates/zensally-tract/src/microsalnet.rs`):
  - Custom compact architecture trained by Imazen on the **DUTS-TR** saliency dataset with knowledge distillation from **U²-Netp** (`xuebinqin/U-2-Net`, **Apache-2.0**).
  - Note: Enabling `zensally-tract`'s `microsalnet` feature also compiles `crates/zensally-tract/src/microsalnet.rs`, which references `microsalnet.onnx.gz` (v1, 878,253 bytes, also DUTS-TR / U²-Netp distilled); `CropAnalyzerV2` only instantiates `W24MicroModel` (`microsalnet_v3ds_w24.onnx.gz`), allowing LTO/linker dead-code elimination to drop unused v1 symbols.

---

## RELEASE BLOCKER / LEGAL REVIEW NOTICE (Embedded Model Weights)

**Before publishing public or commercial releases bundling precompiled `smartcrop-*` binaries, maintainers and redistributors must explicitly review and resolve the following unresolved licensing condition:**

- **Unverified redistribution terms for `microsalnet_v3ds_w24.onnx.gz` (DUTS-TR training provenance)**:
  1. `imazen/zensally` does **not** include a standalone license file specifically granting redistribution terms for `microsalnet_v3ds_w24.onnx.gz` separate from the repository's `AGPL-3.0-only` license and its general third-party model caveat.
  2. As verified in `imazen/zensally` (`training/train_v3ds.py`), `MicroSalNet v3ds-w24` was trained on **DUTS-TR** (Dalian University of Technology Saliency dataset), which incorporates images sourced from ImageNet DET and SUN and is generally distributed for **academic / research / non-commercial use only**.
  3. Similarly, while `YuNet` weights are distributed under the **MIT License** by OpenCV Zoo, YuNet was trained on **WIDER FACE** (research dataset).
  4. Whether upstream training-dataset non-commercial terms legally restrict redistribution of derived neural model weights depends on jurisdiction and legal counsel. Because redistribution rights for `microsalnet_v3ds_w24.onnx.gz` cannot be conclusively verified from upstream documentation alone, **public/commercial binary redistribution should be treated as a release blocker until clarified with upstream (Imazen) or legal counsel**.
