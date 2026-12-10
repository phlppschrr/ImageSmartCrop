use std::fs;
use std::path::PathBuf;
use std::process::Command;

use image::{ImageFormat, Rgb, RgbImage};
use smartcrop::{
    OutputCropRect, SolverOverrides, analyze_image_file, analyze_rgb_image,
    compute_crop_from_metadata, decode_image_rgb_oriented, parse_aspect_ratio, parse_metadata_json,
};
use zensally::sat_crop::{SatCropConfig, SatCropMode, solve_crop_sat};
use zensally::{ImageRef, PixelFormat};
use zensally_micro::CropAnalyzerV2;

fn temp_dir(name: &str) -> PathBuf {
    let dir = std::env::temp_dir().join(format!(
        "imagesmartcrop_test_{}_{}",
        name,
        std::process::id()
    ));
    let _ = fs::create_dir_all(&dir);
    dir
}

/// Build a synthetic landscape scene (640x400) with a strong high-contrast subject block
/// on the right-upper region and a subtle horizon gradient across the frame.
fn make_synthetic_scene(width: u32, height: u32) -> RgbImage {
    let mut img = RgbImage::new(width, height);
    for y in 0..height {
        for x in 0..width {
            // Sky above 35%, ground below 35% to create a clear horizon cue.
            let is_sky = y < height * 35 / 100;
            let base = if is_sky {
                Rgb([135, 180, 225])
            } else {
                Rgb([70, 95, 65])
            };
            img.put_pixel(x, y, base);
        }
    }

    // High-contrast colorful subject positioned on the right side (x in 65%..85%, y in 25%..75%).
    let sx1 = width * 65 / 100;
    let sx2 = width * 85 / 100;
    let sy1 = height * 25 / 100;
    let sy2 = height * 75 / 100;
    for y in sy1..sy2 {
        for x in sx1..sx2 {
            let checker = ((x / 8) + (y / 8)) % 2 == 0;
            let color = if checker {
                Rgb([235, 65, 45])
            } else {
                Rgb([250, 220, 90])
            };
            img.put_pixel(x, y, color);
        }
    }

    img
}

/// Inject a minimal EXIF APP1 segment with Orientation tag (0x0112) right after JPEG SOI (FFD8).
fn inject_jpeg_exif_orientation(jpeg_bytes: &[u8], orientation: u16) -> Vec<u8> {
    assert!(jpeg_bytes.len() > 2 && jpeg_bytes[0] == 0xFF && jpeg_bytes[1] == 0xD8);

    // Little-endian TIFF header + 1 IFD entry (Orientation = 0x0112, SHORT, count=1, value=orientation).
    let mut tiff = Vec::new();
    tiff.extend_from_slice(b"II"); // Little endian
    tiff.extend_from_slice(&42u16.to_le_bytes()); // TIFF magic
    tiff.extend_from_slice(&8u32.to_le_bytes()); // Offset to IFD0
    tiff.extend_from_slice(&1u16.to_le_bytes()); // 1 entry
    tiff.extend_from_slice(&0x0112u16.to_le_bytes()); // Tag: Orientation
    tiff.extend_from_slice(&3u16.to_le_bytes()); // Type: SHORT
    tiff.extend_from_slice(&1u32.to_le_bytes()); // Count: 1
    tiff.extend_from_slice(&orientation.to_le_bytes()); // Value
    tiff.extend_from_slice(&0u16.to_le_bytes()); // Padding to 4 bytes
    tiff.extend_from_slice(&0u32.to_le_bytes()); // Next IFD offset = 0

    let mut payload = Vec::new();
    payload.extend_from_slice(b"Exif\0\0");
    payload.extend_from_slice(&tiff);

    let seg_len = (payload.len() + 2) as u16;
    let mut out = Vec::with_capacity(jpeg_bytes.len() + payload.len() + 4);
    out.extend_from_slice(&jpeg_bytes[..2]); // SOI
    out.extend_from_slice(&[0xFF, 0xE1]); // APP1 marker
    out.extend_from_slice(&seg_len.to_be_bytes());
    out.extend_from_slice(&payload);
    out.extend_from_slice(&jpeg_bytes[2..]);
    out
}

fn assert_valid_rect(rect: OutputCropRect, src_w: u32, src_h: u32, aw: u32, ah: u32) {
    assert!(rect.width >= 1 && rect.height >= 1);
    assert!(rect.x + rect.width <= src_w);
    assert!(rect.y + rect.height <= src_h);
    let target = aw as f64 / ah as f64;
    let expected_w = rect.height as f64 * target;
    let expected_h = rect.width as f64 / target;
    assert!(
        (rect.width as f64 - expected_w).abs() <= 2.0
            || (rect.height as f64 - expected_h).abs() <= 2.0,
        "rect {rect:?} drifted from aspect {aw}:{ah}"
    );
}

fn rect_iou(a: (u32, u32, u32, u32), b: (u32, u32, u32, u32)) -> f64 {
    let ax1 = a.0 as f64;
    let ay1 = a.1 as f64;
    let ax2 = (a.0 + a.2) as f64;
    let ay2 = (a.1 + a.3) as f64;

    let bx1 = b.0 as f64;
    let by1 = b.1 as f64;
    let bx2 = (b.0 + b.2) as f64;
    let by2 = (b.1 + b.3) as f64;

    let ix = (ax2.min(bx2) - ax1.max(bx1)).max(0.0);
    let iy = (ay2.min(by2) - ay1.max(by1)).max(0.0);
    let inter = ix * iy;
    let union = (a.2 as f64 * a.3 as f64) + (b.2 as f64 * b.3 as f64) - inter;
    if union <= 0.0 { 0.0 } else { inter / union }
}

#[test]
fn parse_aspect_ratio_valid_and_invalid() {
    assert_eq!(parse_aspect_ratio("16:9").unwrap(), (16, 9));
    assert_eq!(parse_aspect_ratio("800:600").unwrap(), (4, 3));
    assert_eq!(parse_aspect_ratio("800x600").unwrap(), (4, 3));
    assert_eq!(parse_aspect_ratio("1:1").unwrap(), (1, 1));
    assert_eq!(parse_aspect_ratio("1.5").unwrap(), (3, 2));

    assert!(parse_aspect_ratio("").is_err());
    assert!(parse_aspect_ratio("0:9").is_err());
    assert!(parse_aspect_ratio("16:0").is_err());
    assert!(parse_aspect_ratio("-16:9").is_err());
    assert!(parse_aspect_ratio("NaN").is_err());
    assert!(parse_aspect_ratio("inf").is_err());
    assert!(parse_aspect_ratio("1000:1").is_err());
}

#[test]
fn solver_overrides_preserve_zensally_defaults_and_reject_invalid() {
    let default_cfg = SolverOverrides::default().into_config().unwrap();
    let zensally_default = SatCropConfig::default();
    assert_eq!(default_cfg.band, zensally_default.band);
    assert_eq!(default_cfg.cut_weight, zensally_default.cut_weight);
    assert_eq!(default_cfg.thirds_weight, zensally_default.thirds_weight);
    assert_eq!(default_cfg.horizon_weight, zensally_default.horizon_weight);
    assert_eq!(
        default_cfg.uncaptured_weight,
        zensally_default.uncaptured_weight
    );
    assert_eq!(default_cfg.area_weight, zensally_default.area_weight);
    assert_eq!(default_cfg.zoom_padding, zensally_default.zoom_padding);
    assert_eq!(
        default_cfg.min_scale_floor,
        zensally_default.min_scale_floor
    );

    let custom = SolverOverrides {
        cut_weight: Some(6.5),
        zoom_padding: Some(0.25),
        ..Default::default()
    }
    .into_config()
    .unwrap();
    assert_eq!(custom.cut_weight, 6.5);
    assert_eq!(custom.zoom_padding, 0.25);
    assert_eq!(custom.thirds_weight, zensally_default.thirds_weight);

    assert!(
        SolverOverrides {
            cut_weight: Some(f32::NAN),
            ..Default::default()
        }
        .into_config()
        .is_err()
    );
    assert!(
        SolverOverrides {
            horizon_weight: Some(f32::INFINITY),
            ..Default::default()
        }
        .into_config()
        .is_err()
    );
    assert!(
        SolverOverrides {
            min_scale_floor: Some(0.0),
            ..Default::default()
        }
        .into_config()
        .is_err()
    );
    assert!(
        SolverOverrides {
            band: Some(0),
            ..Default::default()
        }
        .into_config()
        .is_err()
    );
}

#[test]
fn analyze_metadata_roundtrip_and_direct_vs_metadata_comparison() {
    let scene = make_synthetic_scene(640, 400);
    let metadata = analyze_rgb_image(&scene).expect("CropAnalyzerV2 analysis failed");

    // Verify full 64x48 resolution cue planes (not compact 32x24).
    let sal = metadata
        .saliency
        .as_ref()
        .expect("saliency plane should be present");
    assert_eq!((sal.width, sal.height), (64, 48));

    // JSON serialization roundtrip.
    let json = metadata.to_json();
    let parsed = parse_metadata_json(&json).expect("CropMetadata JSON roundtrip failed");
    assert_eq!(parsed.version, 1);

    // Direct CropAnalyzerV2 solve vs serialized CropMetadata solve across aspect ratios and modes.
    let mut direct_analyzer = CropAnalyzerV2::new().unwrap();
    let img_ref = ImageRef::new(scene.as_raw(), scene.width(), scene.height(), PixelFormat::Rgb)
        .unwrap();
    let (direct_map, direct_to_src) = direct_analyzer.build_integral_map(&img_ref, &[]);
    let cfg = SatCropConfig::default();

    for &(aw, ah) in &[(16, 9), (4, 3), (1, 1), (9, 16)] {
        for mode in [SatCropMode::Minimal, SatCropMode::Maximal] {
            let direct = solve_crop_sat(&direct_map, &direct_to_src, (aw, ah), mode, &cfg)
                .expect("direct crop should succeed");
            let from_meta =
                compute_crop_from_metadata(&parsed, 640, 400, (aw, ah), mode, &cfg)
                    .expect("metadata crop should succeed");

            assert_valid_rect(from_meta, 640, 400, aw, ah);

            let iou = rect_iou(
                (direct.x, direct.y, direct.w, direct.h),
                (from_meta.x, from_meta.y, from_meta.width, from_meta.height),
            );
            println!(
                "direct vs metadata [{aw}:{ah} {mode:?}]: direct=({}, {}, {}x{}) meta=({}, {}, {}x{}) IoU={iou:.3}",
                direct.x, direct.y, direct.w, direct.h,
                from_meta.x, from_meta.y, from_meta.width, from_meta.height
            );

            // In Minimal mode, quantized u8 planes should remain very close to direct SAT.
            // In Maximal mode, adjacent zoom-ladder candidates (0.75/0.9/1.0/1.15/1.35/1.6) can
            // swap on near-ties, so verify strong spatial overlap (IoU >= 0.65) and shared framing.
            let min_iou = match mode {
                SatCropMode::Minimal => 0.85,
                SatCropMode::Maximal => 0.65,
            };
            assert!(
                iou >= min_iou,
                "direct ({direct:?}) vs metadata ({from_meta:?}) IoU {iou:.3} below {min_iou} for {aw}:{ah} {mode:?}"
            );
        }
    }

    // Verify Maximal mode produces a tighter crop than Minimal mode on the same metadata.
    let min_sq = compute_crop_from_metadata(&parsed, 640, 400, (1, 1), SatCropMode::Minimal, &cfg)
        .unwrap();
    let max_sq = compute_crop_from_metadata(&parsed, 640, 400, (1, 1), SatCropMode::Maximal, &cfg)
        .unwrap();
    assert!(
        (max_sq.width as u64 * max_sq.height as u64)
            <= (min_sq.width as u64 * min_sq.height as u64),
        "expected maximal crop area <= minimal crop area"
    );
}

#[test]
fn exif_orientation_is_applied_before_analysis() {
    let dir = temp_dir("exif");
    // Raw landscape image (320x200) tagged with EXIF Orientation 6 (Rotate 90 CW)
    // should decode as oriented portrait (200x320).
    let raw_img = make_synthetic_scene(320, 200);
    let raw_path = dir.join("raw.jpg");
    raw_img
        .save_with_format(&raw_path, ImageFormat::Jpeg)
        .unwrap();
    let raw_bytes = fs::read(&raw_path).unwrap();
    let oriented_bytes = inject_jpeg_exif_orientation(&raw_bytes, 6);
    let exif_path = dir.join("oriented_90cw.jpg");
    fs::write(&exif_path, oriented_bytes).unwrap();

    let decoded = decode_image_rgb_oriented(&exif_path).expect("EXIF decode failed");
    assert_eq!(decoded.width(), 200);
    assert_eq!(decoded.height(), 320);

    let meta = analyze_image_file(&exif_path).expect("EXIF analyze failed");
    let aspect = meta.aspect_ratio.expect("aspect ratio present");
    assert!(
        (aspect - (200.0 / 320.0)).abs() < 0.02,
        "expected oriented portrait aspect ~0.625, got {aspect}"
    );

    let _ = fs::remove_dir_all(&dir);
}

#[test]
fn jpeg_png_webp_formats_and_cli_subcommands_work() {
    let dir = temp_dir("formats");
    let scene = make_synthetic_scene(480, 320);

    for (ext, fmt) in [
        ("jpg", ImageFormat::Jpeg),
        ("png", ImageFormat::Png),
        ("webp", ImageFormat::WebP),
    ] {
        let img_path = dir.join(format!("sample.{ext}"));
        scene.save_with_format(&img_path, fmt).unwrap();
        let meta = analyze_image_file(&img_path)
            .unwrap_or_else(|e| panic!("failed to analyze {ext}: {e}"));
        assert_eq!(meta.version, 1);
    }

    // Corrupt image fails gracefully without panicking.
    let corrupt_path = dir.join("corrupt.jpg");
    fs::write(&corrupt_path, b"not a real jpeg").unwrap();
    assert!(analyze_image_file(&corrupt_path).is_err());

    // Unsupported format (GIF header) rejected cleanly.
    let gif_path = dir.join("unsupported.gif");
    fs::write(&gif_path, b"GIF89a\x01\x00\x01\x00\x00\x00\x00;").unwrap();
    assert!(analyze_image_file(&gif_path).is_err());

    // CLI binary end-to-end test via cargo's compiled binary.
    let bin = env!("CARGO_BIN_EXE_smartcrop");
    let sample_jpg = dir.join("sample.jpg");
    let meta_path = dir.join("sample.crop.json");

    let out_analyze = Command::new(bin)
        .args(["analyze", sample_jpg.to_str().unwrap()])
        .output()
        .expect("failed to run smartcrop analyze");
    assert!(
        out_analyze.status.success(),
        "analyze failed: {}",
        String::from_utf8_lossy(&out_analyze.stderr)
    );
    fs::write(&meta_path, &out_analyze.stdout).unwrap();

    let out_crop = Command::new(bin)
        .args([
            "crop",
            meta_path.to_str().unwrap(),
            "--width",
            "480",
            "--height",
            "320",
            "--ratio",
            "1:1",
            "--mode",
            "minimal",
            "--cut-weight",
            "4.0",
            "--thirds-weight",
            "0.25",
            "--horizon-weight",
            "0.5",
        ])
        .output()
        .expect("failed to run smartcrop crop");
    assert!(
        out_crop.status.success(),
        "crop failed: {}",
        String::from_utf8_lossy(&out_crop.stderr)
    );
    let stdout = String::from_utf8(out_crop.stdout).unwrap();
    assert!(stdout.trim().starts_with("{\"x\":"));
    assert!(stdout.contains("\"width\":"));
    assert!(stdout.contains("\"height\":"));

    // Invalid CLI parameters exit non-zero with message on stderr and nothing on stdout.
    let out_bad = Command::new(bin)
        .args([
            "crop",
            meta_path.to_str().unwrap(),
            "--width",
            "480",
            "--height",
            "320",
            "--ratio",
            "16:9",
            "--cut-weight",
            "NaN",
        ])
        .output()
        .unwrap();
    assert!(!out_bad.status.success());
    assert!(out_bad.stdout.is_empty());
    assert!(!out_bad.stderr.is_empty());

    let _ = fs::remove_dir_all(&dir);
}
