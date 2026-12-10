<?php namespace ProcessWire;

/**
 * Self-contained CLI runner, metadata cache, and eligibility logic for ImageSmartCrop.
 *
 * Kept independent of live ProcessWire runtime instances so all core logic
 * (eligibility, process execution, metadata caching, coordinate validation,
 * and variation suffix hashing) can be verified cleanly with automated tests.
 *
 * @license MIT
 */
class SmartCropRunner {

	/**
	 * Native Zensally SatCropConfig defaults (verified against imazen/zensally sat_crop.rs).
	 */
	public const ZENSALLY_DEFAULTS = array(
		'cropMode' => 'minimal',
		'band' => 1,
		'cutWeight' => 4.0,
		'thirdsWeight' => 0.25,
		'horizonWeight' => 0.5,
		'uncapturedWeight' => 2.0,
		'areaWeight' => 0.15,
		'zoomPadding' => 0.5,
		'minScaleFloor' => 0.3,
	);

	/**
	 * Supported image file extensions (lowercase).
	 */
	public const SUPPORTED_EXTENSIONS = array('jpg', 'jpeg', 'png', 'webp');

	/**
	 * Exact allowlist of bundled prebuilt binary filenames inside the module's bin/ directory.
	 */
	public const BUNDLED_BINARY_NAMES = array(
		'smartcrop-linux-x86_64',
		'smartcrop-linux-aarch64',
		'smartcrop-macos-aarch64',
		'smartcrop-macos-x86_64',
	);

	/**
	 * Prefix used for default smart-crop variation suffixes (e.g. "sc1a2b3c4d").
	 */
	public const SUFFIX_PREFIX = 'sc';

	/**
	 * Prefix used for per-call override variation suffixes (e.g. "sco1a2b3c4d")
	 * so per-call overrides coexist safely with default module variations at identical dimensions.
	 */
	public const OVERRIDE_SUFFIX_PREFIX = 'sco';

	/**
	 * Maximum bytes accepted on stdout from the CLI binary (4 MiB).
	 */
	public const MAX_STDOUT_BYTES = 4194304;

	/**
	 * Maximum bytes read from stderr (64 KiB).
	 */
	public const MAX_STDERR_BYTES = 65536;

	/**
	 * Per-request cache of probed binary versions keyed by "path|mtime|size".
	 *
	 * @var array<string, string|null>
	 */
	private static array $versionCache = array();

	/**
	 * Detect the expected prebuilt binary filename for the current (or given) OS and CPU architecture.
	 */
	public static function detectPlatformBinaryName(?string $os = null, ?string $arch = null): ?string {
		$osName = strtolower(trim($os ?? PHP_OS_FAMILY));
		$machine = strtolower(trim($arch ?? php_uname('m')));

		$normOs = null;
		if($osName === 'linux') {
			$normOs = 'linux';
		} else if($osName === 'darwin' || $osName === 'macos') {
			$normOs = 'macos';
		}

		if($normOs === null) {
			return null;
		}

		$normArch = null;
		if($machine === 'x86_64' || $machine === 'amd64') {
			$normArch = 'x86_64';
		} else if($machine === 'aarch64' || $machine === 'arm64') {
			$normArch = 'aarch64';
		}

		if($normArch === null) {
			return null;
		}

		return "smartcrop-{$normOs}-{$normArch}";
	}

	/**
	 * Check whether PHP allows safe process execution via proc_open().
	 */
	public static function isProcOpenAvailable(): bool {
		return self::isFunctionEnabled('proc_open');
	}

	/**
	 * Check whether PHP allows changing file permissions via chmod().
	 */
	public static function isChmodAvailable(): bool {
		return self::isFunctionEnabled('chmod');
	}

	private static function isFunctionEnabled(string $fn): bool {
		if(!function_exists($fn)) {
			return false;
		}
		$disabled = (string) ini_get('disable_functions');
		if($disabled === '') {
			return true;
		}
		$list = array_map('trim', explode(',', strtolower($disabled)));
		return !in_array(strtolower($fn), $list, true);
	}

	/**
	 * Compute a safe executable file mode without ever granting world-write (never 0777).
	 * Preserves existing group/world read boundaries (e.g. 0644 -> 0755, 0640 -> 0750, 0600 -> 0700).
	 */
	public static function computeSafeExecutableMode(?int $currentPerms): int {
		if($currentPerms === null) {
			return 0755;
		}
		$mode = ($currentPerms & 0777) & ~0022; // strip group- and world-writable bits
		$mode |= 0700; // owner rwx
		if(($mode & 0040) !== 0) {
			$mode |= 0010; // group +x only if group-readable
		}
		if(($mode & 0004) !== 0) {
			$mode |= 0001; // other +x only if world-readable
		}
		return $mode;
	}

	/**
	 * Resolve and inspect the smartcrop binary path and runtime compatibility.
	 *
	 * For bundled binaries inside the module's bin/ directory, automatically repairs missing
	 * execute permissions (common after ProcessWire ZIP extraction) using strict allowlist,
	 * symlink, and directory-confinement checks. Custom binary paths are never chmod'd.
	 *
	 * @return array{
	 *   path: ?string,
	 *   source: string,
	 *   expectedName: ?string,
	 *   platform: string,
	 *   procOpenAvailable: bool,
	 *   available: bool,
	 *   executable: bool,
	 *   autoChmodAttempted: bool,
	 *   autoChmodSucceeded: bool,
	 *   version: ?string,
	 *   error: ?string
	 * }
	 */
	public static function inspectBinary(
		string $moduleBinDir,
		string $customPath = '',
		bool $probeVersion = false,
		?string $cacheBaseDir = null
	): array {
		$expectedName = self::detectPlatformBinaryName();
		$platform = PHP_OS_FAMILY . ' / ' . php_uname('m');
		$procOpenAvailable = self::isProcOpenAvailable();

		$result = array(
			'path' => null,
			'source' => 'none',
			'expectedName' => $expectedName,
			'platform' => $platform,
			'procOpenAvailable' => $procOpenAvailable,
			'available' => false,
			'executable' => false,
			'autoChmodAttempted' => false,
			'autoChmodSucceeded' => false,
			'version' => null,
			'error' => null,
		);

		$customPath = trim($customPath);
		$realBinDir = null;

		if($customPath !== '') {
			$result['source'] = 'custom';
			if(strpos($customPath, "\0") !== false) {
				$result['error'] = 'Custom binary path contains invalid null byte.';
				return $result;
			}
			$candidate = $customPath;
		} else {
			if($expectedName === null || !in_array($expectedName, self::BUNDLED_BINARY_NAMES, true)) {
				$result['error'] = "Unsupported platform ($platform). Supported platforms: Linux x86_64/aarch64, macOS aarch64/x86_64.";
				return $result;
			}
			$result['source'] = 'auto';
			$realBinDir = realpath($moduleBinDir);
			if($realBinDir === false || !is_dir($realBinDir)) {
				$candidate = rtrim($moduleBinDir, '/\\') . DIRECTORY_SEPARATOR . $expectedName;
				$result['path'] = $candidate;
				$result['error'] = "Module binary directory not found: {$moduleBinDir}";
				return $result;
			}
			$candidate = $realBinDir . DIRECTORY_SEPARATOR . $expectedName;

			// Reject symlinks for bundled binaries to prevent symlink escape or unsafe chmod targets.
			if(is_link($candidate)) {
				$result['path'] = $candidate;
				$result['error'] = "Refusing to use symlinked bundled binary: {$candidate}. Replace it with the real binary file or configure an explicit Custom Binary Path.";
				return $result;
			}
		}

		$resolved = realpath($candidate);
		if($resolved === false || !is_file($resolved)) {
			$result['path'] = $candidate;
			$result['error'] = "Binary not found at: {$candidate}";
			return $result;
		}

		// Enforce strict directory confinement for bundled binaries.
		if($result['source'] === 'auto') {
			$prefix = $realBinDir . DIRECTORY_SEPARATOR;
			if(
				strpos($resolved, $prefix) !== 0
				|| dirname($resolved) !== $realBinDir
				|| basename($resolved) !== $expectedName
			) {
				$result['path'] = $candidate;
				$result['error'] = "Bundled binary path escaped module bin/ directory: {$candidate}";
				return $result;
			}
		}

		$result['path'] = $resolved;

		if(!is_executable($resolved)) {
			if($result['source'] === 'auto') {
				$result['autoChmodAttempted'] = true;
				if(self::isChmodAvailable()) {
					$perms = @fileperms($resolved);
					$targetMode = self::computeSafeExecutableMode($perms !== false ? $perms : null);
					@chmod($resolved, $targetMode);
					clearstatcache(true, $resolved);
				}
				if(is_executable($resolved)) {
					$result['autoChmodSucceeded'] = true;
				} else {
					$result['error'] = "Bundled binary exists at {$resolved}, but is not executable and automatic permission repair failed (file ownership, disabled chmod(), or read-only filesystem). Fix via SSH/SFTP with: chmod 755 {$resolved} — or move the binary outside the webroot and set Custom Binary Path.";
					return $result;
				}
			} else {
				$result['error'] = "Custom binary exists at {$resolved}, but is not executable. ImageSmartCrop never modifies permissions on custom binary paths; run: chmod 755 {$resolved}";
				return $result;
			}
		}

		$result['executable'] = true;

		if(!$procOpenAvailable) {
			$result['error'] = 'PHP proc_open() is disabled in this environment (check disable_functions in php.ini).';
			return $result;
		}

		if($probeVersion) {
			$version = self::probeBinaryVersion($resolved, 5, $cacheBaseDir);
			if($version === null) {
				$result['error'] = "Binary failed compatibility check (--version): {$resolved}. Verify that the filesystem is not mounted noexec, the binary matches {$platform}, and execution is permitted (or move it to an executable path and configure Custom Binary Path).";
				return $result;
			}
			$result['version'] = $version;
		}

		$result['available'] = true;
		return $result;
	}

	/**
	 * Probe the binary version string via `smartcrop --version`, cached in memory and
	 * optionally on disk (keyed by realpath + mtime + file size) so valid cached
	 * image variations require zero binary invocations across HTTP requests.
	 */
	public static function probeBinaryVersion(
		string $binaryPath,
		int $timeoutSec = 5,
		?string $cacheBaseDir = null
	): ?string {
		$mtime = @filemtime($binaryPath);
		$size = @filesize($binaryPath);
		$cacheKey = $binaryPath . '|' . (int) $mtime . '|' . (int) $size;

		if(array_key_exists($cacheKey, self::$versionCache)) {
			return self::$versionCache[$cacheKey];
		}

		$diskCacheFile = null;
		if($cacheBaseDir !== null && $cacheBaseDir !== '') {
			$diskCacheFile = rtrim($cacheBaseDir, '/\\') . DIRECTORY_SEPARATOR . 'binary-version.json';
			if(is_file($diskCacheFile)) {
				$raw = @file_get_contents($diskCacheFile);
				$stored = is_string($raw) ? json_decode($raw, true) : null;
				if(is_array($stored)
					&& isset($stored['key'], $stored['version'])
					&& $stored['key'] === $cacheKey
					&& is_string($stored['version'])
					&& stripos($stored['version'], 'smartcrop') !== false
				) {
					self::$versionCache[$cacheKey] = $stored['version'];
					return $stored['version'];
				}
			}
		}

		$exec = self::runCommand(array($binaryPath, '--version'), $timeoutSec, 4096);
		if($exec['timedOut'] || $exec['exitCode'] !== 0) {
			self::$versionCache[$cacheKey] = null;
			return null;
		}

		$version = trim($exec['stdout']);
		if($version === '' || strpos($version, "\n") !== false) {
			$lines = preg_split('/\r?\n/', $version);
			$version = trim((string) ($lines[0] ?? ''));
		}

		if($version === '' || stripos($version, 'smartcrop') === false) {
			self::$versionCache[$cacheKey] = null;
			return null;
		}

		self::$versionCache[$cacheKey] = $version;

		if($diskCacheFile !== null) {
			$dir = dirname($diskCacheFile);
			if(is_dir($dir) || @mkdir($dir, 0755, true)) {
				$tmp = $diskCacheFile . '.tmp.' . getmypid();
				$payload = json_encode(array('key' => $cacheKey, 'version' => $version));
				if(is_string($payload) && @file_put_contents($tmp, $payload, LOCK_EX) !== false) {
					@rename($tmp, $diskCacheFile);
				} else {
					@unlink($tmp);
				}
			}
		}

		return $version;
	}

	/**
	 * Parse the optional `smartcrop` option passed to Pageimage::size($w, $h, $options).
	 *
	 * Supported values:
	 * - omitted / null: follow global module settings and default priority rules
	 * - false: disable smart cropping for this call
	 * - true: explicitly enable smart cropping (overrides manual focus unless caller also sets focus=true,
	 *         and works even if global module setting `enabled` is off)
	 * - 'minimal' | 'maximal': shorthand to enable smart cropping with the given cropMode
	 * - array: enable smart cropping with per-call Zensally solver overrides (supports both camelCase
	 *          module keys and native Zensally snake_case keys, plus `mode` alias for `cropMode`)
	 *
	 * @param mixed $option
	 * @return array{explicit: bool, enabled: ?bool, overrides: array<string, mixed>}
	 */
	public static function parseSmartCropOption($option): array {
		if($option === null) {
			return array('explicit' => false, 'enabled' => null, 'overrides' => array());
		}

		if(is_bool($option)) {
			return array('explicit' => true, 'enabled' => $option, 'overrides' => array());
		}

		if(is_int($option)) {
			if($option === 0) {
				return array('explicit' => true, 'enabled' => false, 'overrides' => array());
			}
			if($option === 1) {
				return array('explicit' => true, 'enabled' => true, 'overrides' => array());
			}
		}

		if(is_string($option)) {
			$val = strtolower(trim($option));
			if($val === 'false' || $val === 'off' || $val === '0') {
				return array('explicit' => true, 'enabled' => false, 'overrides' => array());
			}
			if($val === 'true' || $val === 'on' || $val === '1') {
				return array('explicit' => true, 'enabled' => true, 'overrides' => array());
			}
			if($val === 'minimal' || $val === 'maximal') {
				return array(
					'explicit' => true,
					'enabled' => true,
					'overrides' => array('cropMode' => $val),
				);
			}
			return array('explicit' => false, 'enabled' => null, 'overrides' => array());
		}

		if(is_array($option)) {
			if(array_key_exists('enabled', $option) && ($option['enabled'] === false || $option['enabled'] === 0)) {
				return array('explicit' => true, 'enabled' => false, 'overrides' => array());
			}

			$keyMap = array(
				'cropMode' => 'cropMode',
				'crop_mode' => 'cropMode',
				'mode' => 'cropMode',
				'band' => 'band',
				'cutWeight' => 'cutWeight',
				'cut_weight' => 'cutWeight',
				'thirdsWeight' => 'thirdsWeight',
				'thirds_weight' => 'thirdsWeight',
				'horizonWeight' => 'horizonWeight',
				'horizon_weight' => 'horizonWeight',
				'uncapturedWeight' => 'uncapturedWeight',
				'uncaptured_weight' => 'uncapturedWeight',
				'areaWeight' => 'areaWeight',
				'area_weight' => 'areaWeight',
				'zoomPadding' => 'zoomPadding',
				'zoom_padding' => 'zoomPadding',
				'minScaleFloor' => 'minScaleFloor',
				'min_scale_floor' => 'minScaleFloor',
			);

			$overrides = array();
			foreach($option as $key => $val) {
				if(!is_string($key)) {
					continue;
				}
				if(isset($keyMap[$key])) {
					$overrides[$keyMap[$key]] = $val;
				}
			}

			return array(
				'explicit' => true,
				'enabled' => true,
				'overrides' => $overrides,
			);
		}

		return array('explicit' => false, 'enabled' => null, 'overrides' => array());
	}

	/**
	 * Merge per-call solver overrides on top of a base solver config and normalize bounds.
	 *
	 * @param array<string, mixed> $baseConfig
	 * @param array<string, mixed> $overrides
	 * @return array{
	 *   cropMode: string,
	 *   band: int,
	 *   cutWeight: float,
	 *   thirdsWeight: float,
	 *   horizonWeight: float,
	 *   uncapturedWeight: float,
	 *   areaWeight: float,
	 *   zoomPadding: float,
	 *   minScaleFloor: float
	 * }
	 */
	public static function mergeSolverConfig(array $baseConfig, array $overrides): array {
		return self::normalizeSolverConfig(array_merge($baseConfig, $overrides));
	}

	/**
	 * Determine whether a Pageimage::size() call is eligible for automatic smart cropping.
	 *
	 * Priority order:
	 * 1. Respect explicit cropping instructions (cropping=false, center, north, coordinates, cropExtra, rotate, flip).
	 * 2. Respect explicit per-call `smartcrop` option:
	 *    - `'smartcrop' => false` opts out.
	 *    - `'smartcrop' => true | 'minimal' | 'maximal' | [...]` explicitly opts in and overrides stored
	 *      manual focus unless the caller also explicitly passed `'focus' => true`.
	 * 3. Otherwise respect native manual ProcessWire focus points ($image->hasFocus, unless `'focus' => false`).
	 * 4. Only intervene when both target width and target height are > 0 (never proportional resizes).
	 */
	public static function shouldSmartCrop(
		int $targetWidth,
		int $targetHeight,
		string $extension,
		bool $hasManualFocus,
		array $callerOptions,
		array $configImageSizerOptions = array()
	): bool {
		// Proportional scaling ($image->width(800), $image->height(600)) or invalid dimensions.
		if($targetWidth <= 0 || $targetHeight <= 0) {
			return false;
		}

		// Supported raster formats only.
		$ext = strtolower(trim($extension));
		if(!in_array($ext, self::SUPPORTED_EXTENSIONS, true)) {
			return false;
		}

		// Parse explicit per-call smartcrop option (false / true / 'minimal' / 'maximal' / array).
		$scOpt = array_key_exists('smartcrop', $callerOptions)
			? self::parseSmartCropOption($callerOptions['smartcrop'])
			: array('explicit' => false, 'enabled' => null, 'overrides' => array());

		if($scOpt['enabled'] === false) {
			return false;
		}

		// Mirror ProcessWire's allowOriginal shortcut (only when it is the sole option).
		if(!empty($callerOptions['allowOriginal']) && count($callerOptions) === 1) {
			return false;
		}

		// Effective merged options (caller overrides $config->imageSizerOptions).
		$effective = array_merge($configImageSizerOptions, $callerOptions);

		// Respect explicit cropExtra (e.g. $image->crop() or manual crop coordinates).
		if(!empty($effective['cropExtra'])) {
			return false;
		}

		// Skip when explicit rotation or flip is requested (cropExtra runs after rotate/flip in engines).
		if(!empty($effective['rotate']) && (int) $effective['rotate'] !== 0) {
			return false;
		}
		if(!empty($effective['flip'])) {
			return false;
		}

		// Skip when EXIF autoRotation is explicitly disabled (smartcrop applies EXIF orientation).
		if(array_key_exists('autoRotation', $effective) && $effective['autoRotation'] === false) {
			return false;
		}

		// Respect explicit cropping directives: only boolean true (or integer 1) permits smart cropping.
		$cropping = array_key_exists('cropping', $effective) ? $effective['cropping'] : true;
		if($cropping !== true && $cropping !== 1) {
			return false;
		}

		// Manual ProcessWire focus point handling:
		// - If caller explicitly passed 'focus', always honor it.
		// - Else if caller explicitly requested 'smartcrop' => true | mode | [...], allow overriding stored focus.
		// - Otherwise respect stored $image->hasFocus (respecting $config->imageSizerOptions['focus']).
		if(array_key_exists('focus', $callerOptions)) {
			if((bool) $callerOptions['focus'] && $hasManualFocus) {
				return false;
			}
		} else if(!($scOpt['explicit'] && $scOpt['enabled'] === true)) {
			$useFocus = array_key_exists('focus', $effective) ? (bool) $effective['focus'] : true;
			if($useFocus && $hasManualFocus) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Normalize solver configuration values against Zensally defaults and safe bounds.
	 *
	 * @param array<string, mixed> $config
	 * @return array{
	 *   cropMode: string,
	 *   band: int,
	 *   cutWeight: float,
	 *   thirdsWeight: float,
	 *   horizonWeight: float,
	 *   uncapturedWeight: float,
	 *   areaWeight: float,
	 *   zoomPadding: float,
	 *   minScaleFloor: float
	 * }
	 */
	public static function normalizeSolverConfig(array $config): array {
		$d = self::ZENSALLY_DEFAULTS;

		$mode = isset($config['cropMode']) ? strtolower(trim((string) $config['cropMode'])) : $d['cropMode'];
		if($mode !== 'minimal' && $mode !== 'maximal') {
			$mode = $d['cropMode'];
		}

		$band = isset($config['band']) && is_numeric($config['band'])
			? max(1, min(64, (int) $config['band']))
			: $d['band'];

		return array(
			'cropMode' => $mode,
			'band' => $band,
			'cutWeight' => self::clampFloat($config['cutWeight'] ?? null, $d['cutWeight'], 0.0, 1000.0),
			'thirdsWeight' => self::clampFloat($config['thirdsWeight'] ?? null, $d['thirdsWeight'], 0.0, 1000.0),
			'horizonWeight' => self::clampFloat($config['horizonWeight'] ?? null, $d['horizonWeight'], 0.0, 1000.0),
			'uncapturedWeight' => self::clampFloat($config['uncapturedWeight'] ?? null, $d['uncapturedWeight'], 0.0, 1000.0),
			'areaWeight' => self::clampFloat($config['areaWeight'] ?? null, $d['areaWeight'], 0.0, 1000.0),
			'zoomPadding' => self::clampFloat($config['zoomPadding'] ?? null, $d['zoomPadding'], 0.0, 10.0),
			'minScaleFloor' => self::clampFloat($config['minScaleFloor'] ?? null, $d['minScaleFloor'], 0.01, 1.0),
		);
	}

	private static function clampFloat($value, float $default, float $min, float $max): float {
		if($value === null || $value === '' || !is_numeric($value)) {
			return $default;
		}
		$f = (float) $value;
		if(!is_finite($f)) {
			return $default;
		}
		if($f < $min) return $min;
		if($f > $max) return $max;
		return $f;
	}

	/**
	 * Build a deterministic, compact ProcessWire variation suffix (e.g. "sc3f91a0b2" or "sco3f91a0b2")
	 * capturing the active crop mode, effective solver parameters, and binary version.
	 */
	public static function computeVariationSuffix(
		array $solverConfig,
		string $binaryVersion,
		bool $isOverride = false
	): string {
		$cfg = self::normalizeSolverConfig($solverConfig);

		$parts = array(
			'v=' . trim($binaryVersion),
			'mode=' . $cfg['cropMode'],
			'band=' . $cfg['band'],
			'cut=' . self::formatFloat($cfg['cutWeight']),
			'thirds=' . self::formatFloat($cfg['thirdsWeight']),
			'horizon=' . self::formatFloat($cfg['horizonWeight']),
		);

		// Maximal-only parameters affect crop output only in Maximal mode.
		if($cfg['cropMode'] === 'maximal') {
			$parts[] = 'uncap=' . self::formatFloat($cfg['uncapturedWeight']);
			$parts[] = 'area=' . self::formatFloat($cfg['areaWeight']);
			$parts[] = 'pad=' . self::formatFloat($cfg['zoomPadding']);
			$parts[] = 'floor=' . self::formatFloat($cfg['minScaleFloor']);
		}

		$hash = substr(hash('sha256', implode('|', $parts)), 0, 8);
		$prefix = $isOverride ? self::OVERRIDE_SUFFIX_PREFIX : self::SUFFIX_PREFIX;
		return $prefix . $hash;
	}

	/**
	 * Check whether a variation suffix token belongs to ImageSmartCrop
	 * (either a default "sc<8-hex>" token or a per-call override "sco<8-hex>" token).
	 */
	public static function isSmartCropSuffix(string $suffix): bool {
		return (bool) preg_match(
			'/^(?:' . self::SUFFIX_PREFIX . '|' . self::OVERRIDE_SUFFIX_PREFIX . ')[0-9a-f]{8}$/',
			$suffix
		);
	}

	/**
	 * Canonical width:height ratios. Equivalent ratios share a key even across output sizes.
	 *
	 * @return string[]
	 */
	public static function normalizePrecomputeRatios(mixed $value): array {
		$tokens = is_array($value) ? $value : (is_string($value) ? preg_split('/[\s,]+/', trim($value)) : []);
		$ratios = [];
		foreach($tokens ?: [] as $token) {
			if(!is_string($token) || !preg_match('/^([1-9][0-9]{0,5}):([1-9][0-9]{0,5})$/D', $token, $m)) continue;
			$w = (int) $m[1];
			$h = (int) $m[2];
			if($w > $h * 100 || $h > $w * 100) continue;
			$ratios[self::ratioKey($w, $h)] = true;
			if(count($ratios) === 6) break;
		}
		return array_keys($ratios);
	}

	private static function ratioKey(int $width, int $height): string {
		$a = $width;
		$b = $height;
		while($b !== 0) {
			[$a, $b] = [$b, $a % $b];
		}
		return intdiv($width, $a) . ':' . intdiv($height, $a);
	}

	/**
	 * Build the argument array for `smartcrop crop ...` (zero shell interpolation).
	 * Only explicitly non-default solver overrides are passed on top of Zensally defaults.
	 *
	 * @return string[]
	 */
	public static function buildCropArgs(
		string $binaryPath,
		string $metadataPath,
		int $origWidth,
		int $origHeight,
		int $targetWidth,
		int $targetHeight,
		array $solverConfig
	): array {
		$cfg = self::normalizeSolverConfig($solverConfig);
		$d = self::ZENSALLY_DEFAULTS;

		$args = array(
			$binaryPath,
			'crop',
			$metadataPath,
			'--width', (string) $origWidth,
			'--height', (string) $origHeight,
			'--ratio', "{$targetWidth}:{$targetHeight}",
			'--mode', $cfg['cropMode'],
		);

		if($cfg['band'] !== $d['band']) {
			$args[] = '--band';
			$args[] = (string) $cfg['band'];
		}
		if(abs($cfg['cutWeight'] - $d['cutWeight']) > 1e-6) {
			$args[] = '--cut-weight';
			$args[] = self::formatFloat($cfg['cutWeight']);
		}
		if(abs($cfg['thirdsWeight'] - $d['thirdsWeight']) > 1e-6) {
			$args[] = '--thirds-weight';
			$args[] = self::formatFloat($cfg['thirdsWeight']);
		}
		if(abs($cfg['horizonWeight'] - $d['horizonWeight']) > 1e-6) {
			$args[] = '--horizon-weight';
			$args[] = self::formatFloat($cfg['horizonWeight']);
		}

		if($cfg['cropMode'] === 'maximal') {
			if(abs($cfg['uncapturedWeight'] - $d['uncapturedWeight']) > 1e-6) {
				$args[] = '--uncaptured-weight';
				$args[] = self::formatFloat($cfg['uncapturedWeight']);
			}
			if(abs($cfg['areaWeight'] - $d['areaWeight']) > 1e-6) {
				$args[] = '--area-weight';
				$args[] = self::formatFloat($cfg['areaWeight']);
			}
			if(abs($cfg['zoomPadding'] - $d['zoomPadding']) > 1e-6) {
				$args[] = '--zoom-padding';
				$args[] = self::formatFloat($cfg['zoomPadding']);
			}
			if(abs($cfg['minScaleFloor'] - $d['minScaleFloor']) > 1e-6) {
				$args[] = '--min-scale-floor';
				$args[] = self::formatFloat($cfg['minScaleFloor']);
			}
		}

		return $args;
	}

	private static function formatFloat(float $value): string {
		$s = sprintf('%.6F', $value);
		$s = rtrim($s, '0');
		$s = rtrim($s, '.');
		return $s === '' || $s === '-0' ? '0' : $s;
	}

	/**
	 * Execute a process safely using proc_open() with an argument array (no shell).
	 *
	 * @param string[] $args
	 * @return array{exitCode: int, stdout: string, stderr: string, timedOut: bool, error: ?string}
	 */
	public static function runCommand(
		array $args,
		int $timeoutSec = 20,
		int $maxStdoutBytes = self::MAX_STDOUT_BYTES
	): array {
		$result = array(
			'exitCode' => -1,
			'stdout' => '',
			'stderr' => '',
			'timedOut' => false,
			'error' => null,
		);

		if(!self::isProcOpenAvailable()) {
			$result['error'] = 'proc_open() is unavailable.';
			return $result;
		}

		if(empty($args) || !is_string($args[0]) || $args[0] === '') {
			$result['error'] = 'Empty command argument array.';
			return $result;
		}

		$descriptors = array(
			0 => array('pipe', 'r'),
			1 => array('pipe', 'w'),
			2 => array('pipe', 'w'),
		);

		$process = @proc_open($args, $descriptors, $pipes, null, null, array('bypass_shell' => true));
		if(!is_resource($process)) {
			$result['error'] = 'proc_open() failed to start process.';
			return $result;
		}

		// Close stdin immediately; binary never reads stdin.
		if(isset($pipes[0]) && is_resource($pipes[0])) {
			fclose($pipes[0]);
		}

		stream_set_blocking($pipes[1], false);
		stream_set_blocking($pipes[2], false);

		$stdout = '';
		$stderr = '';
		$stdoutTruncated = false;
		$deadline = microtime(true) + max(1, $timeoutSec);

		$openPipes = array(1 => $pipes[1], 2 => $pipes[2]);

		while(!empty($openPipes)) {
			$remaining = $deadline - microtime(true);
			if($remaining <= 0) {
				$result['timedOut'] = true;
				$result['error'] = "Process timed out after {$timeoutSec}s.";
				@proc_terminate($process, 9);
				break;
			}

			$read = array_values($openPipes);
			$write = null;
			$except = null;
			$sec = (int) floor($remaining);
			$usec = (int) (($remaining - $sec) * 1000000);
			if($sec === 0 && $usec < 10000) {
				$usec = 10000;
			}

			$ready = @stream_select($read, $write, $except, $sec, $usec);
			if($ready === false) {
				break;
			}

			foreach($read as $pipe) {
				$chunk = fread($pipe, 65536);
				if($chunk === '' || $chunk === false) {
					if(feof($pipe)) {
						$key = array_search($pipe, $openPipes, true);
						if($key !== false) {
							fclose($pipe);
							unset($openPipes[$key]);
						}
					}
					continue;
				}

				if($pipe === $pipes[1]) {
					if(strlen($stdout) + strlen($chunk) > $maxStdoutBytes) {
						$stdoutTruncated = true;
						$result['error'] = "Process stdout exceeded limit of {$maxStdoutBytes} bytes.";
						@proc_terminate($process, 9);
						break 2;
					}
					$stdout .= $chunk;
				} else if($pipe === $pipes[2]) {
					if(strlen($stderr) < self::MAX_STDERR_BYTES) {
						$stderr .= substr($chunk, 0, self::MAX_STDERR_BYTES - strlen($stderr));
					}
				}
			}
		}

		foreach($openPipes as $pipe) {
			if(is_resource($pipe)) {
				fclose($pipe);
			}
		}

		$exitCode = proc_close($process);

		$result['exitCode'] = $stdoutTruncated ? -1 : $exitCode;
		$result['stdout'] = $stdout;
		$result['stderr'] = trim($stderr);
		return $result;
	}

	/**
	 * Compute the deterministic metadata cache file path and prefix for an image.
	 *
	 * The file stores pure, unmodified Zensally CropMetadata JSON.
	 * Invalidation keys (source mtime, file size, binary version hash) live in the
	 * cache filename so solver-parameter changes reuse the same metadata while image
	 * replacements or binary upgrades trigger clean re-analysis.
	 *
	 * @return array{dir: string, prefix: string, path: string, lockPath: string}|null
	 */
	public static function buildMetadataCachePaths(
		string $cacheBaseDir,
		int $pageId,
		string $imagePath,
		string $binaryVersion
	): ?array {
		$stat = @stat($imagePath);
		if($stat === false) {
			return null;
		}

		$mtime = (int) $stat['mtime'];
		$size = (int) $stat['size'];
		$basename = basename($imagePath);
		$fileKey = substr(hash('sha256', strtolower($basename)), 0, 16);
		$verHash = substr(hash('sha256', trim($binaryVersion)), 0, 8);

		$pageDir = rtrim($cacheBaseDir, '/\\') . DIRECTORY_SEPARATOR . 'p' . max(0, $pageId);
		$prefix = $pageDir . DIRECTORY_SEPARATOR . $fileKey;

		return array(
			'dir' => $pageDir,
			'prefix' => $prefix,
			'path' => "{$prefix}.{$mtime}.{$size}.{$verHash}.crop.json",
			'lockPath' => "{$prefix}.lock",
		);
	}

	/**
	 * Ensure native Zensally CropMetadata JSON exists in the persistent cache for an image.
	 * Protects against concurrent writes and partial files via flock() + atomic rename().
	 *
	 * @return array{ok: bool, path: ?string, cacheHit: bool, error: ?string}
	 */
	public static function ensureMetadataCache(
		string $binaryPath,
		string $binaryVersion,
		string $imagePath,
		string $cacheBaseDir,
		int $pageId,
		int $analyzeTimeoutSec = 30
	): array {
		$paths = self::buildMetadataCachePaths($cacheBaseDir, $pageId, $imagePath, $binaryVersion);
		if($paths === null) {
			return array('ok' => false, 'path' => null, 'cacheHit' => false, 'error' => "Cannot stat source image: {$imagePath}");
		}

		$cacheFile = $paths['path'];
		if(is_file($cacheFile) && @filesize($cacheFile) > 2) {
			return array('ok' => true, 'path' => $cacheFile, 'cacheHit' => true, 'error' => null);
		}

		if(!is_dir($paths['dir']) && !@mkdir($paths['dir'], 0755, true) && !is_dir($paths['dir'])) {
			return array('ok' => false, 'path' => null, 'cacheHit' => false, 'error' => "Cannot create metadata cache directory: {$paths['dir']}");
		}

		$lockHandle = @fopen($paths['lockPath'], 'c');
		if($lockHandle === false) {
			return array('ok' => false, 'path' => null, 'cacheHit' => false, 'error' => "Cannot open cache lock file: {$paths['lockPath']}");
		}

		try {
			if(!flock($lockHandle, LOCK_EX)) {
				return array('ok' => false, 'path' => null, 'cacheHit' => false, 'error' => "Cannot lock cache file: {$paths['lockPath']}");
			}

			// Re-check after acquiring lock in case a concurrent request just finished analyzing.
			clearstatcache(true, $cacheFile);
			if(is_file($cacheFile) && @filesize($cacheFile) > 2) {
				return array('ok' => true, 'path' => $cacheFile, 'cacheHit' => true, 'error' => null);
			}

			$exec = self::runCommand(array($binaryPath, 'analyze', $imagePath), $analyzeTimeoutSec);
			if($exec['timedOut'] || $exec['exitCode'] !== 0) {
				$detail = $exec['error'] ?? ($exec['stderr'] !== '' ? $exec['stderr'] : "exit code {$exec['exitCode']}");
				return array('ok' => false, 'path' => null, 'cacheHit' => false, 'error' => "smartcrop analyze failed: {$detail}");
			}

			$json = trim($exec['stdout']);
			$decoded = json_decode($json, true);
			if(!is_array($decoded) || !isset($decoded['v']) || (int) $decoded['v'] !== 1) {
				return array('ok' => false, 'path' => null, 'cacheHit' => false, 'error' => 'smartcrop analyze returned invalid CropMetadata JSON.');
			}

			$tmpFile = $cacheFile . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
			$written = @file_put_contents($tmpFile, $json . "\n", LOCK_EX);
			if($written === false || $written < strlen($json)) {
				@unlink($tmpFile);
				return array('ok' => false, 'path' => null, 'cacheHit' => false, 'error' => "Failed writing metadata temp file: {$tmpFile}");
			}

			if(!@rename($tmpFile, $cacheFile)) {
				@unlink($tmpFile);
				return array('ok' => false, 'path' => null, 'cacheHit' => false, 'error' => "Failed moving metadata file into cache: {$cacheFile}");
			}

			// Remove obsolete metadata versions for this same image basename.
			$existing = glob($paths['prefix'] . '.*.crop.json');
			if(is_array($existing)) {
				foreach($existing as $oldFile) {
					if($oldFile !== $cacheFile) {
						@unlink($oldFile);
					}
					@unlink($oldFile . '.rects');
				}
			}

			return array('ok' => true, 'path' => $cacheFile, 'cacheHit' => false, 'error' => null);
		} finally {
			@flock($lockHandle, LOCK_UN);
			fclose($lockHandle);
		}
	}

	/**
	 * Compute a validated smart crop rectangle for an image, using the persistent
	 * metadata cache and retrying analysis once if a cached metadata file is corrupted.
	 *
	 * @return array{
	 *   ok: bool,
	 *   rect: ?array{x: int, y: int, width: int, height: int},
	 *   cacheHit: bool,
	 *   error: ?string
	 * }
	 */
	public static function computeCrop(
		string $binaryPath,
		string $binaryVersion,
		string $imagePath,
		int $origWidth,
		int $origHeight,
		int $targetWidth,
		int $targetHeight,
		string $cacheBaseDir,
		int $pageId,
		array $solverConfig,
		int $analyzeTimeoutSec = 30,
		int $cropTimeoutSec = 10,
		array $precomputeRatios = []
	): array {
		if($origWidth <= 0 || $origHeight <= 0 || $targetWidth <= 0 || $targetHeight <= 0) {
			return array('ok' => false, 'rect' => null, 'cacheHit' => false, 'error' => 'Invalid source or target dimensions.');
		}

		$precomputeRatios = self::normalizePrecomputeRatios($precomputeRatios);
		$key = $precomputeRatios ? self::ratioKey($targetWidth, $targetHeight) : '';
		$signature = $precomputeRatios ? hash('sha256', serialize([$origWidth, $origHeight, self::normalizeSolverConfig($solverConfig)])) : '';

		for($attempt = 0; $attempt < 2; $attempt++) {
			$meta = self::ensureMetadataCache(
				$binaryPath,
				$binaryVersion,
				$imagePath,
				$cacheBaseDir,
				$pageId,
				$analyzeTimeoutSec
			);
			if(!$meta['ok'] || $meta['path'] === null) {
				return array('ok' => false, 'rect' => null, 'cacheHit' => false, 'error' => $meta['error']);
			}

			$cache = $precomputeRatios ? $meta['path'] . '.rects' : null;
			$saved = $cache !== null ? json_decode((string) @file_get_contents($cache, false, null, 0, 4096), true) : null;
			$rects = ($saved['signature'] ?? null) === $signature && is_array($saved['rects'] ?? null)
				? array_intersect_key($saved['rects'], array_flip($precomputeRatios)) : [];
			$cachedRect = $rects[$key] ?? null;
			$rect = is_array($cachedRect)
				? self::validateCropRect($cachedRect, $origWidth, $origHeight, $targetWidth, $targetHeight) : null;
			$solved = $rect === null
				? self::solveCrop($binaryPath, $meta['path'], $origWidth, $origHeight, $targetWidth, $targetHeight, $solverConfig, $cropTimeoutSec)
				: ['rect' => $rect, 'error' => null, 'processFailed' => false];
			if($solved['rect'] !== null) {
				if($cache !== null) {
					if(in_array($key, $precomputeRatios, true)) $rects[$key] = $solved['rect'];
					if($rects !== ($saved['rects'] ?? null) || count($rects) < count($precomputeRatios)) {
						self::warmRatioCache($cache, $signature, $rects, $precomputeRatios, $binaryPath, $meta['path'], $origWidth, $origHeight, $solverConfig);
					}
				}
				return ['ok' => true, 'rect' => $solved['rect'], 'cacheHit' => $meta['cacheHit'], 'error' => null];
			}

			// If a cached metadata file failed to parse, evict it and retry analysis once.
			if($solved['processFailed'] && $meta['cacheHit'] && $attempt === 0) {
				@unlink($meta['path'] . '.rects');
				@unlink($meta['path']);
				continue;
			}

			return ['ok' => false, 'rect' => null, 'cacheHit' => $meta['cacheHit'], 'error' => $solved['error']];
		}

		return array('ok' => false, 'rect' => null, 'cacheHit' => false, 'error' => 'smartcrop crop failed after retry.');
	}

	private static function solveCrop(
		string $binary, string $metadata, int $width, int $height,
		int $targetWidth, int $targetHeight, array $solverConfig, int $timeout
	): array {
		$args = self::buildCropArgs($binary, $metadata, $width, $height, $targetWidth, $targetHeight, $solverConfig);
		$exec = self::runCommand($args, $timeout, 65536);
		if($exec['timedOut'] || $exec['exitCode'] !== 0) {
			$detail = $exec['error'] ?? ($exec['stderr'] !== '' ? $exec['stderr'] : "exit code {$exec['exitCode']}");
			return ['rect' => null, 'error' => "smartcrop crop failed: {$detail}", 'processFailed' => true];
		}
		$decoded = json_decode(trim($exec['stdout']), true);
		$rect = is_array($decoded) ? self::validateCropRect($decoded, $width, $height, $targetWidth, $targetHeight) : null;
		$error = !is_array($decoded) ? 'smartcrop crop returned non-JSON output.' : 'smartcrop crop returned out-of-bounds or invalid aspect crop coordinates.';
		return ['rect' => $rect, 'error' => $rect === null ? $error : null, 'processFailed' => false];
	}

	private static function warmRatioCache(
		string $file, string $signature, array $rects, array $ratios,
		string $binary, string $metadata, int $width, int $height, array $solverConfig
	): void {
		// Best effort: never let warming a different ratio block the requested crop on failure.
		foreach($ratios as $ratio) {
			[$w, $h] = array_map('intval', explode(':', $ratio));
			$stored = $rects[$ratio] ?? null;
			if(is_array($stored) && self::validateCropRect($stored, $width, $height, $w, $h) !== null) continue;
			$solved = self::solveCrop($binary, $metadata, $width, $height, $w, $h, $solverConfig, 1);
			if($solved['rect'] === null) break;
			$rects[$ratio] = $solved['rect'];
		}
		$json = json_encode(['signature' => $signature, 'rects' => $rects]);
		$tmp = $file . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4));
		if($json === false || @file_put_contents($tmp, $json, LOCK_EX) !== strlen($json) || !@rename($tmp, $file)) {
			@unlink($tmp);
		}
	}

	/**
	 * Validate decoded crop coordinates against source image bounds and target aspect ratio.
	 *
	 * @param array<string, mixed> $decoded
	 * @return array{x: int, y: int, width: int, height: int}|null
	 */
	public static function validateCropRect(
		array $decoded,
		int $origWidth,
		int $origHeight,
		int $targetWidth,
		int $targetHeight
	): ?array {
		foreach(array('x', 'y', 'width', 'height') as $key) {
			if(!array_key_exists($key, $decoded) || !is_int($decoded[$key])) {
				return null;
			}
		}

		$x = $decoded['x'];
		$y = $decoded['y'];
		$w = $decoded['width'];
		$h = $decoded['height'];

		if($x < 0 || $y < 0 || $w < 1 || $h < 1) {
			return null;
		}
		if($x + $w > $origWidth || $y + $h > $origHeight) {
			return null;
		}

		// Verify target aspect ratio holds within inevitable integer pixel rounding (+/- 2 px tolerance).
		$targetRatio = $targetWidth / $targetHeight;
		$expectedW = $h * $targetRatio;
		$expectedH = $w / $targetRatio;
		if(abs($w - $expectedW) > 2.0 && abs($h - $expectedH) > 2.0) {
			return null;
		}

		return array(
			'x' => $x,
			'y' => $y,
			'width' => $w,
			'height' => $h,
		);
	}

	/**
	 * Delete cached metadata files associated with a single image basename on a page.
	 */
	public static function cleanupMetadataForImage(string $cacheBaseDir, int $pageId, string $basename): int {
		$fileKey = substr(hash('sha256', strtolower(basename($basename))), 0, 16);
		$pageDir = rtrim($cacheBaseDir, '/\\') . DIRECTORY_SEPARATOR . 'p' . max(0, $pageId);
		if(!is_dir($pageDir)) {
			return 0;
		}

		$deleted = 0;
		$patterns = array(
			$pageDir . DIRECTORY_SEPARATOR . $fileKey . '.*.crop.json',
			$pageDir . DIRECTORY_SEPARATOR . $fileKey . '.*.crop.json.rects',
			$pageDir . DIRECTORY_SEPARATOR . $fileKey . '.lock',
		);

		foreach($patterns as $pattern) {
			$files = glob($pattern);
			if(!is_array($files)) continue;
			foreach($files as $file) {
				if(is_file($file) && @unlink($file)) {
					$deleted++;
				}
			}
		}

		return $deleted;
	}

	/**
	 * Delete the entire metadata cache directory for a deleted page.
	 */
	public static function cleanupMetadataForPage(string $cacheBaseDir, int $pageId): int {
		$pageDir = rtrim($cacheBaseDir, '/\\') . DIRECTORY_SEPARATOR . 'p' . max(0, $pageId);
		if(!is_dir($pageDir)) {
			return 0;
		}

		$deleted = 0;
		$entries = scandir($pageDir);
		if(is_array($entries)) {
			foreach($entries as $entry) {
				if($entry === '.' || $entry === '..') continue;
				$full = $pageDir . DIRECTORY_SEPARATOR . $entry;
				if(is_file($full) && @unlink($full)) {
					$deleted++;
				}
			}
		}
		@rmdir($pageDir);
		return $deleted;
	}
}
