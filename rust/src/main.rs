use std::path::PathBuf;
use std::process::ExitCode;

use clap::{Parser, Subcommand, ValueEnum};
use smartcrop::{
    SolverOverrides, analyze_image_file, compute_crop_from_metadata, load_metadata_file,
    parse_aspect_ratio,
};
use zensally::sat_crop::SatCropMode;

#[derive(Parser, Debug)]
#[command(
    name = "smartcrop",
    version,
    about = "Local smart-cropping CLI powered by Zensally CropAnalyzerV2",
    long_about = "Analyzes images with Zensally CropAnalyzerV2 (YuNet + MicroSalNet v3 + SelfieSeg)\n\
                  and computes optimal crop rectangles from reusable native CropMetadata JSON.\n\n\
                  Coordinate system:\n  \
                  All crop coordinates are integer pixels relative to the EXIF-orientation-corrected\n  \
                  original image with origin (0, 0) at the top-left corner."
)]
struct Cli {
    #[command(subcommand)]
    command: Commands,
}

#[derive(Subcommand, Debug)]
enum Commands {
    /// Analyze an image once with CropAnalyzerV2 and output native Zensally CropMetadata JSON to stdout.
    Analyze {
        /// Path to the original image file (JPEG, PNG, or WebP).
        image: PathBuf,
    },

    /// Compute an optimal crop rectangle from existing CropMetadata JSON and output JSON to stdout.
    Crop {
        /// Path to the Zensally CropMetadata JSON file produced by `smartcrop analyze`.
        metadata: PathBuf,

        /// EXIF-orientation-corrected width of the original image in pixels.
        #[arg(long)]
        width: u32,

        /// EXIF-orientation-corrected height of the original image in pixels.
        #[arg(long)]
        height: u32,

        /// Target aspect ratio (e.g. 16:9, 4:3, 1:1, 800x600, or decimal 1.5).
        #[arg(long)]
        ratio: String,

        /// Cropping mode: minimal (preserve frame, default) or maximal (zoom tightly on subject).
        #[arg(long, value_enum, default_value_t = CliMode::Minimal)]
        mode: CliMode,

        /// Border strip width in grid cells for edge-cut penalty (Zensally default: 1).
        #[arg(long)]
        band: Option<usize>,

        /// Penalty weight for slicing foreground/subject contours at crop borders (Zensally default: 4.0).
        #[arg(long)]
        cut_weight: Option<f32>,

        /// Bonus weight for placing salient energy near rule-of-thirds intersections (Zensally default: 0.25).
        #[arg(long)]
        thirds_weight: Option<f32>,

        /// Bonus weight for aligning strong horizon lines with upper/lower third lines (Zensally default: 0.5).
        #[arg(long)]
        horizon_weight: Option<f32>,

        /// [Maximal mode] Penalty weight for subject energy excluded from the crop (Zensally default: 2.0).
        #[arg(long)]
        uncaptured_weight: Option<f32>,

        /// [Maximal mode] Penalty weight on crop area fraction to encourage tighter framing (Zensally default: 0.15).
        #[arg(long)]
        area_weight: Option<f32>,

        /// [Maximal mode] Breathing room around subject as a fraction of subject size (Zensally default: 0.5).
        #[arg(long)]
        zoom_padding: Option<f32>,

        /// [Maximal mode] Minimum crop size as a fraction of the largest aspect fit (Zensally default: 0.3).
        #[arg(long)]
        min_scale_floor: Option<f32>,
    },
}

#[derive(Copy, Clone, Debug, Eq, PartialEq, ValueEnum)]
enum CliMode {
    Minimal,
    Maximal,
}

impl From<CliMode> for SatCropMode {
    fn from(value: CliMode) -> Self {
        match value {
            CliMode::Minimal => SatCropMode::Minimal,
            CliMode::Maximal => SatCropMode::Maximal,
        }
    }
}

fn run(cli: Cli) -> Result<String, smartcrop::SmartCropError> {
    match cli.command {
        Commands::Analyze { image } => {
            let metadata = analyze_image_file(&image)?;
            Ok(metadata.to_json())
        }
        Commands::Crop {
            metadata,
            width,
            height,
            ratio,
            mode,
            band,
            cut_weight,
            thirds_weight,
            horizon_weight,
            uncaptured_weight,
            area_weight,
            zoom_padding,
            min_scale_floor,
        } => {
            let aspect = parse_aspect_ratio(&ratio)?;
            let overrides = SolverOverrides {
                band,
                cut_weight,
                thirds_weight,
                horizon_weight,
                uncaptured_weight,
                area_weight,
                zoom_padding,
                min_scale_floor,
            };
            let cfg = overrides.into_config()?;
            let meta = load_metadata_file(&metadata)?;
            let rect = compute_crop_from_metadata(&meta, width, height, aspect, mode.into(), &cfg)?;
            Ok(rect.to_json())
        }
    }
}

fn main() -> ExitCode {
    let cli = Cli::parse();
    match run(cli) {
        Ok(output) => {
            println!("{output}");
            ExitCode::SUCCESS
        }
        Err(err) => {
            eprintln!("Error: {err}");
            ExitCode::from(1)
        }
    }
}
