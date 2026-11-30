# Third-Party Notices and Licensing Notes

This repository contains two decoupled components that communicate strictly over a
documented CLI interface (`smartcrop analyze` / `smartcrop crop` via stdin/stdout JSON):

1. **Rust CLI binary (`rust/`)**: Licensed under **AGPL-3.0-only**, because it links
   against `zensally` and `zensally-tract` under AGPL-3.0-only. Complete corresponding
   source code (`rust/Cargo.toml`, `rust/Cargo.lock`, `rust/src/`) is provided in this
   repository alongside any distributed binaries.
2. **ProcessWire PHP module (`ImageSmartCrop*.php`, `SmartCropRunner.php`)**: Intended to be licensed under **MIT**
   as a standalone ProcessWire module invoking an external CLI binary. Note: No legal
   warranty or formal legal opinion is implied regarding license boundary separation
   between the PHP module and AGPL-3.0 binaries; review licensing requirements before
   public or commercial redistribution.

---

## Primary Upstream Dependencies

### Zensally (`zensally`, `zensally-micro`, `zensally-tract`)
- **Upstream**: https://github.com/imazen/zensally
- **Author**: Lilith River / Imazen
- **Pinned Commit**: `137abc9be10d225edbd6e6c7d6f3ddc13e06ab2f`
- **License**: `AGPL-3.0-only OR LicenseRef-Imazen-Commercial` (used here under `AGPL-3.0-only`)

### Embedded Neural Model Weights (via `zensally-tract`, feature `analyzer_v2`)

Enabling `analyzer_v2` embeds three gzip-compressed ONNX model files directly into the
compiled `smartcrop` binary. As noted by Zensally's upstream README, embedded model
weights originate from third-party projects and carry their own upstream terms — verify
these before public binary redistribution:

1. **YuNet (`yunet_2023mar.onnx.gz`)** — Face detection with 5-point facial landmarks
   - Upstream: OpenCV Zoo (`opencv/opencv_zoo`, `face_detection_yunet`)
   - Upstream license: MIT License (verify upstream repository notice before release)
2. **MicroSalNet v3 (`microsalnet_v3ds_w24.onnx.gz`)** — Lightweight visual saliency estimation
   - Upstream: Imazen / Zensally (trained on DUTS-TR with knowledge distillation from U²-Netp)
   - Upstream license: Refer to Zensally repository terms and dataset terms (DUTS-TR)
3. **MediaPipe Selfie Segmentation (`selfie_seg.onnx.gz`)** — Person foreground matte segmentation
   - Upstream: Google MediaPipe Selfie Segmentation (ONNX conversion)
   - Upstream license: Apache-2.0 (verify upstream MediaPipe model card before release)

### Other Key Rust Crates
- `tract-onnx` / `tract-core` (Sonos): Apache-2.0 OR MIT
- `image` (image-rs): MIT OR Apache-2.0
- `clap`: MIT OR Apache-2.0
- `archmage` / `magetypes` / `magemath` / `zenflate` (Imazen): MIT OR Apache-2.0

### ProcessWire
- **Upstream**: https://github.com/processwire/processwire
- **License**: MPL-2.0
