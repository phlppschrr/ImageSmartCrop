//! Core library for the `smartcrop` CLI.
//!
//! Coordinates are always integer pixels in the EXIF-orientation-corrected
//! source image coordinate space:
//! - `(0, 0)` is the top-left corner.
//! - `x` increases to the right (`0 <= x < width`).
//! - `y` increases downward (`0 <= y < height`).
//! - Every returned rectangle satisfies `width >= 1`, `height >= 1`,
//!   `x + width <= source_width`, and `y + height <= source_height`.

use std::fmt;
use std::fs;
use std::path::Path;

use image::{DynamicImage, ImageDecoder, ImageFormat, ImageReader, Limits, RgbImage};
use zensally::metadata::CROP_METADATA_VERSION;
use zensally::sat_crop::{SatCropConfig, SatCropMode};
use zensally::{CropMetadata, CropRect, ImageRef, PixelFormat};
use zensally_micro::CropAnalyzerV2;

/// Maximum accepted image file size on disk (128 MiB).
pub const MAX_IMAGE_FILE_BYTES: u64 = 128 * 1024 * 1024;

/// Maximum accepted image width or height in pixels.
pub const MAX_IMAGE_DIMENSION: u32 = 25_000;

/// Maximum accepted total pixel count (100 megapixels).
pub const MAX_IMAGE_PIXELS: u64 = 100_000_000;

/// Maximum decode memory budget passed to the `image` crate (512 MiB).
pub const MAX_DECODE_ALLOC_BYTES: u64 = 512 * 1024 * 1024;

/// Maximum accepted metadata JSON file size (4 MiB).
pub const MAX_METADATA_FILE_BYTES: u64 = 4 * 1024 * 1024;

/// Maximum source dimension accepted by the `crop` subcommand.
pub const MAX_CROP_DIMENSION: u32 = 100_000;

/// Errors returned by `smartcrop` operations.
#[derive(Debug)]
pub enum SmartCropError {
    InvalidInput(String),
    Io(String),
    ImageDecode(String),
    Analyzer(String),
    Metadata(String),
    Solver(String),
}

impl fmt::Display for SmartCropError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        match self {
            Self::InvalidInput(msg) => write!(f, "invalid input: {msg}"),
            Self::Io(msg) => write!(f, "I/O error: {msg}"),
            Self::ImageDecode(msg) => write!(f, "image decode error: {msg}"),
            Self::Analyzer(msg) => write!(f, "analyzer error: {msg}"),
            Self::Metadata(msg) => write!(f, "metadata error: {msg}"),
            Self::Solver(msg) => write!(f, "crop solver error: {msg}"),
        }
    }
}

impl std::error::Error for SmartCropError {}

/// Crop rectangle formatted for the CLI JSON contract (`x`, `y`, `width`, `height`).
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub struct OutputCropRect {
    pub x: u32,
    pub y: u32,
    pub width: u32,
    pub height: u32,
}

impl OutputCropRect {
    /// Convert from Zensally's `CropRect` and verify bounds within `(src_w, src_h)`.
    pub fn from_zensally(
        rect: CropRect,
        src_w: u32,
        src_h: u32,
    ) -> Result<Self, SmartCropError> {
        if rect.w == 0 || rect.h == 0 {
            return Err(SmartCropError::Solver(
                "solver returned zero-sized crop rectangle".to_string(),
            ));
        }
        let end_x = rect.x.checked_add(rect.w).ok_or_else(|| {
            SmartCropError::Solver("crop rectangle x + width overflowed u32".to_string())
        })?;
        let end_y = rect.y.checked_add(rect.h).ok_or_else(|| {
            SmartCropError::Solver("crop rectangle y + height overflowed u32".to_string())
        })?;
        if end_x > src_w || end_y > src_h {
            return Err(SmartCropError::Solver(format!(
                "crop rectangle ({}, {}, {}x{}) exceeds source dimensions {}x{}",
                rect.x, rect.y, rect.w, rect.h, src_w, src_h
            )));
        }
        Ok(Self {
            x: rect.x,
            y: rect.y,
            width: rect.w,
            height: rect.h,
        })
    }

    /// Serialize as compact JSON matching the CLI output schema.
    pub fn to_json(&self) -> String {
        format!(
            "{{\"x\":{},\"y\":{},\"width\":{},\"height\":{}}}",
            self.x, self.y, self.width, self.height
        )
    }
}

/// Optional CLI overrides applied on top of `SatCropConfig::default()`.
#[derive(Debug, Clone, Default)]
pub struct SolverOverrides {
    pub band: Option<usize>,
    pub cut_weight: Option<f32>,
    pub thirds_weight: Option<f32>,
    pub horizon_weight: Option<f32>,
    pub uncaptured_weight: Option<f32>,
    pub area_weight: Option<f32>,
    pub zoom_padding: Option<f32>,
    pub min_scale_floor: Option<f32>,
}

impl SolverOverrides {
    /// Validate overrides and apply only explicitly provided values onto `SatCropConfig::default()`.
    pub fn into_config(&self) -> Result<SatCropConfig, SmartCropError> {
        let mut cfg = SatCropConfig::default();

        if let Some(band) = self.band {
            if band == 0 || band > 64 {
                return Err(SmartCropError::InvalidInput(format!(
                    "--band must be between 1 and 64 (got {band})"
                )));
            }
            cfg.band = band;
        }

        if let Some(v) = self.cut_weight {
            validate_non_negative_f32("--cut-weight", v)?;
            cfg.cut_weight = v;
        }
        if let Some(v) = self.thirds_weight {
            validate_non_negative_f32("--thirds-weight", v)?;
            cfg.thirds_weight = v;
        }
        if let Some(v) = self.horizon_weight {
            validate_non_negative_f32("--horizon-weight", v)?;
            cfg.horizon_weight = v;
        }
        if let Some(v) = self.uncaptured_weight {
            validate_non_negative_f32("--uncaptured-weight", v)?;
            cfg.uncaptured_weight = v;
        }
        if let Some(v) = self.area_weight {
            validate_non_negative_f32("--area-weight", v)?;
            cfg.area_weight = v;
        }
        if let Some(v) = self.zoom_padding {
            validate_finite_range_f32("--zoom-padding", v, 0.0, 10.0)?;
            cfg.zoom_padding = v;
        }
        if let Some(v) = self.min_scale_floor {
            if !v.is_finite() || v <= 0.0 || v > 1.0 {
                return Err(SmartCropError::InvalidInput(format!(
                    "--min-scale-floor must be finite and in (0.0, 1.0] (got {v})"
                )));
            }
            cfg.min_scale_floor = v;
        }

        Ok(cfg)
    }
}

fn validate_non_negative_f32(flag: &str, value: f32) -> Result<(), SmartCropError> {
    if !value.is_finite() || value < 0.0 {
        return Err(SmartCropError::InvalidInput(format!(
            "{flag} must be a finite number >= 0.0 (got {value})"
        )));
    }
    Ok(())
}

fn validate_finite_range_f32(
    flag: &str,
    value: f32,
    min: f32,
    max: f32,
) -> Result<(), SmartCropError> {
    if !value.is_finite() || value < min || value > max {
        return Err(SmartCropError::InvalidInput(format!(
            "{flag} must be finite and in [{min}, {max}] (got {value})"
        )));
    }
    Ok(())
}

/// Parse an aspect ratio string (`"16:9"`, `"800x600"`, or positive decimal `"1.5"`)
/// into a reduced positive `(width, height)` integer pair.
pub fn parse_aspect_ratio(input: &str) -> Result<(u32, u32), SmartCropError> {
    let trimmed = input.trim();
    if trimmed.is_empty() {
        return Err(SmartCropError::InvalidInput(
            "--ratio cannot be empty".to_string(),
        ));
    }

    if let Some((lhs, rhs)) = trimmed
        .split_once(':')
        .or_else(|| trimmed.split_once('x'))
        .or_else(|| trimmed.split_once('X'))
    {
        let w: u32 = lhs.trim().parse().map_err(|_| {
            SmartCropError::InvalidInput(format!(
                "invalid aspect ratio width in '{trimmed}' (expected positive integer)"
            ))
        })?;
        let h: u32 = rhs.trim().parse().map_err(|_| {
            SmartCropError::InvalidInput(format!(
                "invalid aspect ratio height in '{trimmed}' (expected positive integer)"
            ))
        })?;
        if w == 0 || h == 0 {
            return Err(SmartCropError::InvalidInput(format!(
                "aspect ratio components must be > 0 (got '{trimmed}')"
            )));
        }
        let ratio = (w as f64) / (h as f64);
        if !(0.01..=100.0).contains(&ratio) {
            return Err(SmartCropError::InvalidInput(format!(
                "aspect ratio '{trimmed}' is outside supported bounds [1:100, 100:1]"
            )));
        }
        let g = gcd(w, h);
        return Ok((w / g, h / g));
    }

    let ratio: f64 = trimmed.parse().map_err(|_| {
        SmartCropError::InvalidInput(format!(
            "invalid --ratio '{trimmed}' (use W:H like 16:9, WxH like 800x600, or a positive decimal)"
        ))
    })?;
    if !ratio.is_finite() || !(0.01..=100.0).contains(&ratio) {
        return Err(SmartCropError::InvalidInput(format!(
            "aspect ratio '{trimmed}' must be finite and within [0.01, 100.0]"
        )));
    }

    const SCALE: u32 = 10_000;
    let w = (ratio * SCALE as f64).round() as u32;
    if w == 0 {
        return Err(SmartCropError::InvalidInput(format!(
            "aspect ratio '{trimmed}' rounded to zero"
        )));
    }
    let g = gcd(w, SCALE);
    Ok((w / g, SCALE / g))
}

fn gcd(mut a: u32, mut b: u32) -> u32 {
    while b != 0 {
        let r = a % b;
        a = b;
        b = r;
    }
    a.max(1)
}

/// Decode a supported image (JPEG, PNG, WebP), enforce dimension/memory limits,
/// and apply EXIF orientation before returning RGB8 pixel data.
pub fn decode_image_rgb_oriented(path: &Path) -> Result<RgbImage, SmartCropError> {
    let meta = fs::metadata(path).map_err(|e| {
        SmartCropError::Io(format!("cannot access image '{}': {e}", path.display()))
    })?;
    if !meta.is_file() {
        return Err(SmartCropError::InvalidInput(format!(
            "'{}' is not a regular file",
            path.display()
        )));
    }
    if meta.len() == 0 {
        return Err(SmartCropError::ImageDecode(format!(
            "image file '{}' is empty",
            path.display()
        )));
    }
    if meta.len() > MAX_IMAGE_FILE_BYTES {
        return Err(SmartCropError::InvalidInput(format!(
            "image file '{}' exceeds maximum size of {} bytes",
            path.display(),
            MAX_IMAGE_FILE_BYTES
        )));
    }

    let mut reader = ImageReader::open(path)
        .map_err(|e| SmartCropError::Io(format!("failed to open '{}': {e}", path.display())))?
        .with_guessed_format()
        .map_err(|e| {
            SmartCropError::ImageDecode(format!(
                "failed to detect image format for '{}': {e}",
                path.display()
            ))
        })?;

    let format = reader.format().ok_or_else(|| {
        SmartCropError::ImageDecode(format!(
            "unrecognized image format for '{}'",
            path.display()
        ))
    })?;

    match format {
        ImageFormat::Jpeg | ImageFormat::Png | ImageFormat::WebP => {}
        other => {
            return Err(SmartCropError::InvalidInput(format!(
                "unsupported image format '{other:?}' (supported: JPEG, PNG, WebP)"
            )));
        }
    }

    let mut limits = Limits::default();
    limits.max_image_width = Some(MAX_IMAGE_DIMENSION);
    limits.max_image_height = Some(MAX_IMAGE_DIMENSION);
    limits.max_alloc = Some(MAX_DECODE_ALLOC_BYTES);
    reader.limits(limits);

    let mut decoder = reader.into_decoder().map_err(|e| {
        SmartCropError::ImageDecode(format!("failed to initialize decoder: {e}"))
    })?;

    let (raw_w, raw_h) = decoder.dimensions();
    if raw_w == 0 || raw_h == 0 {
        return Err(SmartCropError::ImageDecode(
            "image has zero width or height".to_string(),
        ));
    }
    let pixels = (raw_w as u64).saturating_mul(raw_h as u64);
    if pixels > MAX_IMAGE_PIXELS {
        return Err(SmartCropError::InvalidInput(format!(
            "image dimensions {raw_w}x{raw_h} ({pixels} px) exceed limit of {MAX_IMAGE_PIXELS} pixels"
        )));
    }

    let orientation = decoder.orientation().map_err(|e| {
        SmartCropError::ImageDecode(format!("failed to read EXIF orientation: {e}"))
    })?;

    let mut dynamic = DynamicImage::from_decoder(decoder)
        .map_err(|e| SmartCropError::ImageDecode(format!("failed to decode pixels: {e}")))?;

    dynamic.apply_orientation(orientation);
    Ok(dynamic.into_rgb8())
}

/// Analyze an image file using Zensally `CropAnalyzerV2` and return full-resolution
/// (64x48 grid) native `CropMetadata`.
pub fn analyze_image_file(path: &Path) -> Result<CropMetadata, SmartCropError> {
    let rgb = decode_image_rgb_oriented(path)?;
    analyze_rgb_image(&rgb)
}

/// Analyze an already-oriented RGB8 image buffer with `CropAnalyzerV2`.
pub fn analyze_rgb_image(rgb: &RgbImage) -> Result<CropMetadata, SmartCropError> {
    let img_ref = ImageRef::new(rgb.as_raw(), rgb.width(), rgb.height(), PixelFormat::Rgb)
        .map_err(|e| SmartCropError::ImageDecode(format!("invalid pixel buffer: {e}")))?;

    let mut analyzer = CropAnalyzerV2::new().map_err(|e| {
        SmartCropError::Analyzer(format!("failed to initialize CropAnalyzerV2: {e}"))
    })?;

    Ok(analyzer.extract_metadata(&img_ref, &[]))
}

/// Load and validate native Zensally `CropMetadata` from a JSON file.
pub fn load_metadata_file(path: &Path) -> Result<CropMetadata, SmartCropError> {
    let meta = fs::metadata(path).map_err(|e| {
        SmartCropError::Io(format!("cannot access metadata '{}': {e}", path.display()))
    })?;
    if !meta.is_file() {
        return Err(SmartCropError::InvalidInput(format!(
            "'{}' is not a regular file",
            path.display()
        )));
    }
    if meta.len() == 0 {
        return Err(SmartCropError::Metadata(format!(
            "metadata file '{}' is empty",
            path.display()
        )));
    }
    if meta.len() > MAX_METADATA_FILE_BYTES {
        return Err(SmartCropError::InvalidInput(format!(
            "metadata file '{}' exceeds maximum size of {} bytes",
            path.display(),
            MAX_METADATA_FILE_BYTES
        )));
    }

    let json = fs::read_to_string(path).map_err(|e| {
        SmartCropError::Io(format!("failed to read '{}': {e}", path.display()))
    })?;

    parse_metadata_json(&json)
}

/// Parse and validate native Zensally `CropMetadata` JSON.
pub fn parse_metadata_json(json: &str) -> Result<CropMetadata, SmartCropError> {
    let metadata = CropMetadata::from_json(json)
        .map_err(|e| SmartCropError::Metadata(format!("invalid CropMetadata JSON: {e}")))?;

    if metadata.version != CROP_METADATA_VERSION {
        return Err(SmartCropError::Metadata(format!(
            "unsupported CropMetadata version {} (expected {})",
            metadata.version, CROP_METADATA_VERSION
        )));
    }

    if metadata.saliency.is_none()
        && metadata.foreground.is_none()
        && metadata.structural_energy.is_none()
        && metadata.subjects.is_empty()
    {
        return Err(SmartCropError::Metadata(
            "CropMetadata contains no cue planes or subjects".to_string(),
        ));
    }

    Ok(metadata)
}

/// Solve a crop rectangle from existing `CropMetadata` without re-decoding or
/// re-running neural inference.
pub fn compute_crop_from_metadata(
    metadata: &CropMetadata,
    src_w: u32,
    src_h: u32,
    target_aspect: (u32, u32),
    mode: SatCropMode,
    cfg: &SatCropConfig,
) -> Result<OutputCropRect, SmartCropError> {
    if src_w == 0 || src_h == 0 || src_w > MAX_CROP_DIMENSION || src_h > MAX_CROP_DIMENSION {
        return Err(SmartCropError::InvalidInput(format!(
            "image dimensions {src_w}x{src_h} must be within 1..={MAX_CROP_DIMENSION}"
        )));
    }

    let rect = metadata
        .compute_crop(src_w, src_h, target_aspect, mode, &[], cfg)
        .ok_or_else(|| {
            SmartCropError::Solver(format!(
                "solver produced no crop for {src_w}x{src_h} at ratio {}:{}",
                target_aspect.0, target_aspect.1
            ))
        })?;

    OutputCropRect::from_zensally(rect, src_w, src_h)
}
