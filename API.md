# ImageSmartCrop

Automatic, local, content-aware smart cropping for ProcessWire. `ImageSmartCrop` hooks [[Pageimage]]::size() to compute optimal crop rectangles with a bundled Zensally `CropAnalyzerV2` CLI binary (`smartcrop`), while delegating all image cropping, resizing, encoding, WebP generation, and variation caching to ProcessWire's native [[ImageSizer]] engines ([[ImageSizerEngineGD]] / [[ImageSizerEngineIMagick]]).

Most usage happens transparently through standard [[Pageimage]]::size() calls. Obtain the autoload module instance when inspecting status or configuration programmatically:

```php
// Automatic smart crop in templates (no changes required)
$thumb = $image->size(800, 600);

// Programmatic module access
$smartCrop = $modules->get('ImageSmartCrop');
```

## Using `smartcrop` in `Pageimage::size()`

Pass the optional `smartcrop` key in the `$options` array of [[Pageimage]]::size() to opt out, force smart cropping over a manual focus point or disabled module toggle, switch crop modes, or override individual Zensally solver parameters per call.

| Value | Behavior |
|-------|----------|
| *(omitted)* | Applies smart cropping automatically when `enabled` is active and no explicit cropping directive or manual focus point is set. |
| `false` | Disables smart cropping for this call (uses native ProcessWire cropping or manual focus). |
| `true` | Explicitly enables smart cropping using module defaults — overrides a stored manual focus point (unless `'focus' => true` is also passed) and works even when module setting `enabled` is `0`. |
| `'minimal'` \| `'maximal'` | Shorthand to explicitly enable smart cropping with the given `cropMode`, inheriting all other solver parameters from module configuration. |
| `array` | Explicitly enables smart cropping and merges the specified Zensally solver overrides on top of module configuration. Accepts both camelCase module keys and native Zensally snake_case keys (`mode` is also accepted as an alias for `cropMode`). |

```php
// Default behavior (uses module configuration; respects manual focus points)
$card = $image->size(800, 600);

// Opt out for a specific variation
$native = $image->size(800, 600, ['smartcrop' => false]);

// Force smart cropping even when a manual focus point is set on $image
$forced = $image->size(800, 600, ['smartcrop' => true]);
// Equivalent native ProcessWire focus opt-out (when module is enabled):
$noFocus = $image->size(800, 600, ['focus' => false]);

// Switch crop mode for a single call (reuses cached neural metadata)
$tight = $image->size(400, 400, ['smartcrop' => 'maximal']);
$wide  = $image->size(1600, 900, ['smartcrop' => 'minimal']);

// Override solver parameters per call (camelCase or native Zensally snake_case)
$portrait = $image->size(400, 500, [
	'smartcrop' => [
		'cropMode' => 'maximal',
		'zoomPadding' => 0.35,
		'cutWeight' => 6.0,
		'minScaleFloor' => 0.4,
	],
]);

$hero = $image->size(1600, 600, [
	'smartcrop' => [
		'mode' => 'minimal',
		'horizon_weight' => 1.0,
		'thirds_weight' => 0.4,
	],
]);
```

### Supported Per-Call Solver Override Keys

| Key (camelCase) | Alias (snake_case) | Type | Range | Mode Scope | Zensally Default |
|-----------------|--------------------|------|-------|------------|------------------|
| `cropMode` | `crop_mode`, `mode` | `string` | `'minimal'` \| `'maximal'` | Both | `'minimal'` |
| `band` | `band` | `int` | `1`–`64` | Both | `1` |
| `cutWeight` | `cut_weight` | `float` | `0.0`–`1000.0` | Both | `4.0` |
| `thirdsWeight` | `thirds_weight` | `float` | `0.0`–`1000.0` | Both | `0.25` |
| `horizonWeight` | `horizon_weight` | `float` | `0.0`–`1000.0` | Both | `0.5` |
| `uncapturedWeight` | `uncaptured_weight` | `float` | `0.0`–`1000.0` | Maximal only | `2.0` |
| `areaWeight` | `area_weight` | `float` | `0.0`–`1000.0` | Maximal only | `0.15` |
| `zoomPadding` | `zoom_padding` | `float` | `0.0`–`10.0` | Maximal only | `0.5` |
| `minScaleFloor` | `min_scale_floor` | `float` | `0.01`–`1.0` | Maximal only | `0.3` |

### Cropping Priority Rules

1. **Proportional resizes and unsupported formats are never intercepted** — `$image->width(800)`, `$image->height(600)`, GIF, and SVG always bypass `ImageSmartCrop`.
2. **Explicit cropping directives always win** — `cropping => false`, `'center'`, `'north'`, `'nw'`, `'x10y20'`, explicit `cropExtra`, `rotate`, `flip`, `autoRotation => false`, or `allowOriginal => true` (when sole option) always take precedence.
3. **Explicit per-call `smartcrop` option**:
   - `'smartcrop' => false` always opts out.
   - `'smartcrop' => true | 'minimal' | 'maximal' | [...]` explicitly opts in, even if `$image->hasFocus` is true (unless caller also explicitly passes `'focus' => true`) or module `enabled` is `0`.
4. **Manual ProcessWire focus points win by default** — when `smartcrop` is omitted and `$image->hasFocus` is true (and `'focus' => false` is not passed), ProcessWire's native focus crop runs untouched.
5. **Safe native fallback** — if the binary is missing, non-executable, times out, or fails to decode an image, `ImageSmartCrop` logs to `image-smart-crop` and lets ProcessWire run its native crop without throwing or emitting frontend output.

## Properties

All configuration properties below except `resetDefaults` may be set in `site/config.php` via `$config->imageSmartCrop`. Keys set there override the saved value at runtime without changing the database; unset keys fall back to the module settings. For example:

```php
$config->imageSmartCrop = [
    'enabled' => true,
    'cropMode' => 'maximal',
    'customBinaryPath' => '/absolute/path/to/smartcrop',
    'precomputeRatios' => ['16:9', '1:1'],
    'cropTimeout' => 8,
];
```

Per-call crop overrides and the ratio hook continue to work. `resetDefaults` remains an action on the admin settings form, not a runtime option.

| Property | Type | Default | Description |
|----------|------|---------|-------------|
| `enabled` | `int\|bool` | `1` | Master toggle for automatic smart cropping. When `0`, only explicit per-call `smartcrop` opt-ins run. |
| `precomputeRatios` | `string\|array` | `''` | Optional list of up to six crop ratios to precompute. |
| `cropMode` | `string` | `'minimal'` | Default Zensally crop strategy (`'minimal'` or `'maximal'`). |
| `customBinaryPath` | `string` | `''` | Optional absolute path to a `smartcrop` executable outside the module's `bin/` directory. |
| `band` | `int` | `1` | Border strip width (in `64x48` grid cells) evaluated for edge-cut penalties. |
| `cutWeight` | `float` | `4.0` | Penalty weight for cutting foreground silhouettes, faces, or edges at crop borders. |
| `thirdsWeight` | `float` | `0.25` | Bonus weight for placing salient energy near rule-of-thirds intersections. |
| `horizonWeight` | `float` | `0.5` | Bonus weight for aligning horizon lines with upper/lower third lines. |
| `uncapturedWeight` | `float` | `2.0` | Maximal mode only. Penalty for primary subject energy outside the zoomed crop. |
| `areaWeight` | `float` | `0.15` | Maximal mode only. Penalty proportional to crop area fraction to encourage tighter framing. |
| `zoomPadding` | `float` | `0.5` | Maximal mode only. Breathing room added around the primary subject as a fraction of subject size. |
| `minScaleFloor` | `float` | `0.3` | Maximal mode only. Lower bound on zoomed crop size as a fraction of the largest aspect fit. |
| `analyzeTimeout` | `int` | `30` | Timeout in seconds for initial `smartcrop analyze` neural inference (`5`–`120`). |
| `cropTimeout` | `int` | `10` | Timeout in seconds for `smartcrop crop` solving from cached metadata (`2`–`60`). |
| `resetDefaults` | `int\|bool` | `0` | Checkbox flag handled on [[Modules]]::saveConfig to restore native Zensally defaults. |

## Constants

| Constant | Value | Description |
|----------|-------|-------------|
| `LOG_NAME` | `'image-smart-crop'` | ProcessWire log channel name used for non-fatal error and fallback entries. |

## Methods

### resolveBinary($probeVersion = false)

Inspect and resolve the active `smartcrop` binary path (either `customBinaryPath` or the auto-detected bundled binary inside `bin/`). Automatically restores safe execute permissions (`0755`/`0750`/`0700`, never `0777`) on allowlisted bundled binaries if stripped during ZIP extraction.

```php
$status = $modules->get('ImageSmartCrop')->resolveBinary(true);
if($status['available']) {
	echo $status['version']; // e.g. "smartcrop 0.2.0"
} else {
	echo $status['error'];
}
```

- `$probeVersion` (`bool`): When `true`, executes `smartcrop --version` (cached on disk by `realpath|mtime|size`) to confirm runtime compatibility.
- Returns `array` with keys `path`, `source` (`'auto'`|`'custom'`|`'none'`), `expectedName`, `platform`, `procOpenAvailable`, `available`, `executable`, `autoChmodAttempted`, `autoChmodSucceeded`, `version`, and `error`.

### getSolverConfig()

Return the module's current solver configuration normalized against Zensally's native defaults and safe parameter bounds.

```php
$cfg = $modules->get('ImageSmartCrop')->getSolverConfig();
// ['cropMode' => 'minimal', 'band' => 1, 'cutWeight' => 4.0, ...]
```

### getMetadataCacheDir()

Return the absolute path to the persistent, non-public metadata cache directory (`site/assets/cache/ImageSmartCrop`).

```php
$cacheDir = $modules->get('ImageSmartCrop')->getMetadataCacheDir();
```

### getModuleBinDir()

Return the absolute path to the module's bundled `bin/` directory.

```php
$binDir = $modules->get('ImageSmartCrop')->getModuleBinDir();
```

## Precomputing crop ratios

The module setting **Precompute Crop Ratios** accepts up to six positive `width:height` ratios. Equivalent ratios such as `1920:1080` and `16:9` share a cache entry. To version the list with your project, define it in `site/config.php`:

```php
$config->imageSmartCrop = [
    'precomputeRatios' => ['16:9', '4:3', '1:1'],
];
```

This key overrides the module setting without saving anything to the database. Leave the key out to use the module setting; set it to `[]` to disable the default warm-up list. An image-specific hook can still override either source.

For per-template choices, hook `ImageSmartCrop::getPrecomputeRatios(Pageimage $image)` in `site/ready.php`. The current list is in `$event->return`; replace it or append to it. Return an empty array to opt that image out.

```php
$wire->addHookAfter('ImageSmartCrop::getPrecomputeRatios', function (HookEvent $event) {
    $image = $event->arguments(0);
    if ($image->page->template->name === 'article') {
        $event->return = ['16:9', '4:3'];
    }
});
```

The cache is populated on an uncached smart-crop request, not at upload time. A hit on an already-generated image variation skips precomputation as well as the solver. Crop coordinates use the module's normal solver settings; calls with different per-call settings still solve on demand. Image files are still created by ProcessWire only when requested. Invalid ratios are ignored. No ProcessWire Core changes are needed.

## Hooks

### Hookable methods on `ImageSmartCrop`

| Hook | When | Arguments |
|------|------|-----------|
| `ImageSmartCrop::install` | When the module is installed (best-effort permission check on bundled binary) | *(none)* |
| `ImageSmartCrop::uninstall` | When the module is uninstalled (removes cached metadata directory) | *(none)* |

```php
$wire->addHookAfter('ImageSmartCrop::uninstall', function(HookEvent $event) {
	// Custom cleanup after ImageSmartCrop removes its metadata cache
});
```

### Core hooks attached by `ImageSmartCrop::init()`

- `before [[Pageimage]]::size` — Evaluates eligibility, resolves cached or freshly computed crop coordinates, and injects `cropExtra` + variation suffix (`-sc<8-hex>` or `-sco<8-hex>`).
- `after [[Pageimage]]::createdVariation` — Removes superseded default `-sc<old-hash>` variations (and `.webp` siblings) for the same image and dimensions without affecting per-call `-sco<hash>` overrides or unrelated variations.
- `after [[Pageimage]]::install`, `after [[Pagefiles]]::delete`, `after [[Pages]]::deleted` — Cleans up cached `CropMetadata` JSON files automatically when images are replaced/deleted or pages are deleted.
- `before [[Modules]]::saveConfig` — Handles the `resetDefaults` checkbox cleanly.

## Notes

- **Access**: Autoloaded singular module; retrieve via `$modules->get('ImageSmartCrop')`. Extends [[WireData]] and implements `Module` and `ConfigurableModule`.
- **Variation suffixes**:
  - Variations using the module's default configuration receive suffix `-sc<8-hex>` (e.g. `photo.800x600-sc3f91a0b2.jpg`). Changing module solver parameters creates a new `-sc<hash>` variation and automatically removes the superseded `-sc<old-hash>` file for the same dimensions.
  - Variations using per-call solver overrides (`'smartcrop' => 'maximal'` or an override array that differs from module config) receive suffix `-sco<8-hex>` (e.g. `photo.800x600-sco9a8b7c6d.jpg`), so multiple smart-crop styles at the exact same dimensions coexist cleanly without deleting each other.
  - Existing valid variations trigger **zero** CLI binary invocations.
- **Persistent metadata cache**: Neural analysis runs once per source image and stores unmodified Zensally `CropMetadata` JSON (`64x48`) in `site/assets/cache/ImageSmartCrop/p<pageId>/` with `flock()` + atomic `rename()`. Per-call mode and solver overrides reuse the same cached metadata in milliseconds.
- **Hosting & security**: Requires PHP `proc_open()`. Never modifies permissions on `customBinaryPath`, rejects symlinked bundled binaries, and never performs runtime network downloads.
- **Related classes**: [[Pageimage]], [[Pagefiles]], [[Pages]], [[ImageSizer]], [[ModuleConfig]], [[Modules]], [[WireData]], [[HookEvent]].
- **Source file:** `site/modules/ImageSmartCrop/ImageSmartCrop.module.php`

---

# SmartCropRunner

Stateless helper class implementing platform binary detection, safe `proc_open()` process execution, bundled binary permission repair, eligibility rules, option parsing, persistent metadata caching, and crop coordinate validation for [[ImageSmartCrop]]. Kept independent of live ProcessWire runtime instances so all core logic can be invoked or unit-tested directly.

```php
require_once $config->paths->siteModules . 'ImageSmartCrop/SmartCropRunner.php';

$name = \ProcessWire\SmartCropRunner::detectPlatformBinaryName();
```

## Constants

| Constant | Value | Description |
|----------|-------|-------------|
| `ZENSALLY_DEFAULTS` | `array` | Native Zensally `SatCropConfig::default()` values (`cropMode`, `band`, `cutWeight`, `thirdsWeight`, `horizonWeight`, `uncapturedWeight`, `areaWeight`, `zoomPadding`, `minScaleFloor`). |
| `SUPPORTED_EXTENSIONS` | `['jpg', 'jpeg', 'png', 'webp']` | Lowercase raster image extensions supported for smart cropping. |
| `BUNDLED_BINARY_NAMES` | `['smartcrop-linux-x86_64', 'smartcrop-linux-aarch64', 'smartcrop-macos-aarch64', 'smartcrop-macos-x86_64']` | Exact allowlist of bundled binary filenames permitted for automatic permission repair inside `bin/`. |
| `SUFFIX_PREFIX` | `'sc'` | Prefix for default smart-crop variation suffixes (`sc<8-hex>`). |
| `OVERRIDE_SUFFIX_PREFIX` | `'sco'` | Prefix for per-call override variation suffixes (`sco<8-hex>`). |
| `MAX_STDOUT_BYTES` | `4194304` | Maximum stdout bytes accepted from the CLI binary (4 MiB). |
| `MAX_STDERR_BYTES` | `65536` | Maximum stderr bytes captured from the CLI binary (64 KiB). |

## Methods

### detectPlatformBinaryName($os = null, $arch = null)

Detect the expected bundled binary filename for the current (or provided) OS family and CPU architecture. Returns `null` on unsupported platforms.

```php
$bin = SmartCropRunner::detectPlatformBinaryName('Linux', 'x86_64');
// 'smartcrop-linux-x86_64'
```

### inspectBinary($moduleBinDir, $customPath = '', $probeVersion = false, $cacheBaseDir = null)

Resolve and inspect the `smartcrop` binary, safely repairing missing execute permissions on allowlisted bundled binaries (strict directory confinement, symlink rejection, never `0777`, never touching custom paths).

```php
$info = SmartCropRunner::inspectBinary(__DIR__ . '/bin', '', true);
```

### parseSmartCropOption($option)

Parse a caller's `smartcrop` option value (`null`, `bool`, `'minimal'`, `'maximal'`, or solver override `array` with camelCase/snake_case keys) into `['explicit' => bool, 'enabled' => ?bool, 'overrides' => array]`.

```php
$parsed = SmartCropRunner::parseSmartCropOption(['mode' => 'maximal', 'zoom_padding' => 0.3]);
// ['explicit' => true, 'enabled' => true, 'overrides' => ['cropMode' => 'maximal', 'zoomPadding' => 0.3]]
```

### mergeSolverConfig(array $baseConfig, array $overrides)

Merge per-call overrides onto a base solver config and clamp all parameters to valid Zensally bounds via `normalizeSolverConfig()`.

```php
$effective = SmartCropRunner::mergeSolverConfig(SmartCropRunner::ZENSALLY_DEFAULTS, ['cutWeight' => 6.0]);
```

### shouldSmartCrop($targetWidth, $targetHeight, $extension, $hasManualFocus, array $callerOptions, array $configImageSizerOptions = [])

Evaluate whether a [[Pageimage]]::size() call is eligible for smart cropping according to ProcessWire cropping priority rules.

```php
$ok = SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', true, ['smartcrop' => true]);
// true
```

### computeVariationSuffix(array $solverConfig, $binaryVersion, $isOverride = false)

Compute a deterministic 8-hex-character variation suffix (`sc<8-hex>` or `sco<8-hex>` when `$isOverride` is `true`). Maximal-only parameters are omitted from the hash when `cropMode` is `'minimal'`.

```php
$suffix = SmartCropRunner::computeVariationSuffix(SmartCropRunner::ZENSALLY_DEFAULTS, 'smartcrop 0.2.0');
$overrideSuffix = SmartCropRunner::computeVariationSuffix(
	array_merge(SmartCropRunner::ZENSALLY_DEFAULTS, ['cropMode' => 'maximal']),
	'smartcrop 0.2.0',
	true
);
```

### computeCrop($binaryPath, $binaryVersion, $imagePath, $origWidth, $origHeight, $targetWidth, $targetHeight, $cacheBaseDir, $pageId, array $solverConfig, $analyzeTimeoutSec = 30, $cropTimeoutSec = 10, array $precomputeRatios = [])

Compute a validated integer crop rectangle `['x' => int, 'y' => int, 'width' => int, 'height' => int]` relative to the EXIF-orientation-corrected source image, reusing the persistent `CropMetadata` cache and automatically recovering once from corrupted cache files.

```php
$res = SmartCropRunner::computeCrop(
	$binaryPath, 'smartcrop 0.2.0', $imagePath, 2400, 1600, 800, 600,
	$cacheDir, 1024, SmartCropRunner::ZENSALLY_DEFAULTS
);
```

### validateCropRect(array $decoded, $origWidth, $origHeight, $targetWidth, $targetHeight)

Validate that decoded CLI crop coordinates are in-bounds integers matching the target aspect ratio within ±2 px rounding tolerance. Returns the normalized rectangle array or `null`.

### cleanupMetadataForImage($cacheBaseDir, $pageId, $basename) / cleanupMetadataForPage($cacheBaseDir, $pageId)

Remove cached `CropMetadata` JSON and lock files for a single image basename or an entire deleted page. Returns the number of deleted files.

## Notes

- All external process calls use `proc_open()` with an argument array (`bypass_shell => true`) — never shell interpolation.
- **Source file:** `site/modules/ImageSmartCrop/SmartCropRunner.php`
