<?php namespace ProcessWire;

require_once __DIR__ . '/SmartCropRunner.php';

/**
 * ImageSmartCrop — Automatic content-aware smart cropping for ProcessWire.
 *
 * Transparently hooks Pageimage::size() to compute optimal crop rectangles via
 * a local Zensally CropAnalyzerV2 CLI binary (`smartcrop`), while leaving all
 * actual image cropping, resizing, encoding, WebP generation, and variation
 * caching to ProcessWire's native ImageSizer / GD / IMagick engines.
 *
 * @property int|bool $enabled
 * @property string|array $precomputeRatios
 * @property string $cropMode
 * @property string $customBinaryPath
 * @property int $band
 * @property float $cutWeight
 * @property float $thirdsWeight
 * @property float $horizonWeight
 * @property float $uncapturedWeight
 * @property float $areaWeight
 * @property float $zoomPadding
 * @property float $minScaleFloor
 * @property int $analyzeTimeout
 * @property int $cropTimeout
 * @property int|bool $resetDefaults
 *
 * @method array getPrecomputeRatios(Pageimage $image)
 *
 * @license MIT
 */
class ImageSmartCrop extends WireData implements Module, ConfigurableModule {

	/**
	 * ProcessWire log channel name.
	 */
	public const LOG_NAME = 'image-smart-crop';

	/**
	 * Guard to avoid spamming logs when binary is unavailable on repeated calls in one request.
	 */
	private bool $loggedBinaryUnavailable = false;

	/**
	 * Initialize module hooks.
	 */
	public function init(): void {
		$this->addHookBefore('Pageimage::size', $this, 'hookBeforePageimageSize');
		$this->addHookAfter('Pageimage::createdVariation', $this, 'hookAfterCreatedVariation');
		$this->addHookAfter('Pageimage::install', $this, 'hookAfterPageimageInstall');
		$this->addHookAfter('Pagefiles::delete', $this, 'hookAfterPagefilesDelete');
		$this->addHookAfter('Pages::deleted', $this, 'hookAfterPagesDeleted');
		$this->addHookBefore('Modules::saveConfig', $this, 'hookBeforeSaveConfig');
	}

	/**
	 * Hook before Pageimage::size($width, $height, $options).
	 *
	 * Runs before ProcessWire merges default options, allowing accurate detection of
	 * explicit caller cropping instructions vs. default auto-cropping.
	 */
	public function hookBeforePageimageSize(HookEvent $event): void {
		$options = $event->arguments(2);
		if(!is_array($options)) {
			$options = array();
		}

		$scOpt = array_key_exists('smartcrop', $options)
			? SmartCropRunner::parseSmartCropOption($options['smartcrop'])
			: array('explicit' => false, 'enabled' => null, 'overrides' => array());

		$explicitEnable = $scOpt['explicit'] && $scOpt['enabled'] === true;
		if(!$this->getRuntimeSetting('enabled') && !$explicitEnable) {
			return;
		}

		/** @var Pageimage $image */
		$image = $event->object;
		$width = (int) $event->arguments(0);
		$height = (int) $event->arguments(1);

		$config = $this->wire()->config;
		$configSizerOptions = is_array($config->imageSizerOptions) ? $config->imageSizerOptions : array();

		if(!SmartCropRunner::shouldSmartCrop(
			$width,
			$height,
			(string) $image->ext(),
			(bool) $image->hasFocus,
			$options,
			$configSizerOptions
		)) {
			return;
		}

		$binaryInfo = $this->resolveBinary(true);
		if(!$binaryInfo['available'] || $binaryInfo['path'] === null || $binaryInfo['version'] === null) {
			if(!$this->loggedBinaryUnavailable) {
				$this->loggedBinaryUnavailable = true;
				$this->logError($binaryInfo['error'] ?? 'smartcrop binary is unavailable; falling back to native ProcessWire cropping.');
			}
			return;
		}

		$baseSolverConfig = $this->getSolverConfig();
		$solverConfig = !empty($scOpt['overrides'])
			? SmartCropRunner::mergeSolverConfig($baseSolverConfig, $scOpt['overrides'])
			: $baseSolverConfig;
		$baseSuffix = SmartCropRunner::computeVariationSuffix($baseSolverConfig, $binaryInfo['version'], false);
		$effectiveSuffix = SmartCropRunner::computeVariationSuffix($solverConfig, $binaryInfo['version'], false);
		$isOverride = ($effectiveSuffix !== $baseSuffix);
		$scSuffix = $isOverride
			? SmartCropRunner::computeVariationSuffix($solverConfig, $binaryInfo['version'], true)
			: $baseSuffix;

		// Check if the target smart-cropped variation already exists on disk.
		// If it exists (and forceNew/missing-webp don't require regeneration), attach the suffix
		// and return immediately without invoking the CLI binary or reading metadata.
		$effectiveOptions = array_merge($configSizerOptions, $options);
		$forceNew = !empty($effectiveOptions['forceNew']);

		if(!$forceNew && $this->variationAlreadyExists($image, $width, $height, $effectiveOptions, $scSuffix)) {
			$options['suffix'] = $this->appendSuffix($options['suffix'] ?? array(), $scSuffix);
			if($image->hasFocus) {
				$options['focus'] = false;
			}
			$event->arguments(2, $options);
			return;
		}

		$sourcePath = $image->filename();
		if(!is_string($sourcePath) || !is_file($sourcePath)) {
			return;
		}

		// Pageimage::width() / height() return EXIF-orientation-corrected dimensions
		// matching the coordinate space of both `smartcrop` and ImageSizerEngine::cropExtra.
		$origWidth = (int) $image->width();
		$origHeight = (int) $image->height();
		if($origWidth <= 0 || $origHeight <= 0) {
			$this->logError("Unable to determine valid dimensions for {$sourcePath}; falling back to native cropping.");
			return;
		}

		$pageId = ($image->page && $image->page->id) ? (int) $image->page->id : 0;
		$result = SmartCropRunner::computeCrop(
			$binaryInfo['path'],
			$binaryInfo['version'],
			$sourcePath,
			$origWidth,
			$origHeight,
			$width,
			$height,
			$this->getMetadataCacheDir(),
			$pageId,
			$solverConfig,
			max(5, (int) ($this->getRuntimeSetting('analyzeTimeout') ?: 30)),
			max(2, (int) ($this->getRuntimeSetting('cropTimeout') ?: 10)),
			$isOverride ? [] : SmartCropRunner::normalizePrecomputeRatios($this->getPrecomputeRatios($image))
		);

		if(!$result['ok'] || $result['rect'] === null) {
			$this->logError(basename($sourcePath) . " ({$width}x{$height}): " . ($result['error'] ?? 'unknown smartcrop error'));
			// Leave $options untouched so ProcessWire falls back cleanly to native cropping.
			return;
		}

		$rect = $result['rect'];
		$options['cropExtra'] = array($rect['x'], $rect['y'], $rect['width'], $rect['height']);
		$options['suffix'] = $this->appendSuffix($options['suffix'] ?? array(), $scSuffix);
		if($image->hasFocus) {
			$options['focus'] = false;
		}
		$event->arguments(2, $options);
	}

	/**
	 * Hook after Pageimage::createdVariation(Pageimage $variation, array $data).
	 *
	 * Cleans up superseded smart-crop variations for the exact same image, dimensions,
	 * and non-smart-crop suffixes so tweaking solver settings never accumulates unbounded
	 * stale variations and never requires global cache wipes.
	 */
	public function hookAfterCreatedVariation(HookEvent $event): void {
		/** @var Pageimage $original */
		$original = $event->object;
		$data = $event->arguments(1);
		if(!is_array($data) || empty($data['filenameFinal'])) {
			return;
		}

		$createdPath = (string) $data['filenameFinal'];
		$createdBase = basename($createdPath);
		$dir = dirname($createdPath);
		if(!is_dir($dir)) {
			return;
		}

		// Match our sc<8-hex> token inside the newly created variation filename.
		if(!preg_match('/^(.*)-(sc[0-9a-f]{8})((?:-[a-z0-9_]+)*)\.([a-z0-9]+)$/i', $createdBase, $m)) {
			return;
		}

		$prefixBeforeToken = $m[1];
		$activeToken = strtolower($m[2]);
		$trailingSuffixes = $m[3];
		$ext = $m[4];

		$pattern = $dir . DIRECTORY_SEPARATOR . $prefixBeforeToken . '-sc????????' . $trailingSuffixes . '.' . $ext;
		$matches = glob($pattern);
		if(!is_array($matches)) {
			return;
		}

		$files = $this->wire()->files;
		$webpOptions = $this->wire()->config->webpOptions;
		$useSrcExt = !empty($webpOptions['useSrcExt']);

		foreach($matches as $candidate) {
			$candidateBase = basename($candidate);
			if($candidateBase === $createdBase) {
				continue;
			}
			if(!preg_match('/-(sc[0-9a-f]{8})(?:-|\.)/i', $candidateBase, $cm)) {
				continue;
			}
			if(strtolower($cm[1]) === $activeToken) {
				continue;
			}
			if(is_file($candidate)) {
				$files->unlink($candidate, true);
			}
			// Also clean up sibling WebP copy if present.
			$webpSibling = $useSrcExt
				? $candidate . '.webp'
				: substr($candidate, 0, -strlen('.' . $ext)) . '.webp';
			if(is_file($webpSibling)) {
				$files->unlink($webpSibling, true);
			}
		}
	}

	/**
	 * Hook after Pageimage::install($filename) — clear stale metadata if an image is replaced.
	 */
	public function hookAfterPageimageInstall(HookEvent $event): void {
		/** @var Pageimage $image */
		$image = $event->object;
		$pageId = ($image->page && $image->page->id) ? (int) $image->page->id : 0;
		$basename = (string) $image->basename();
		if($basename !== '') {
			SmartCropRunner::cleanupMetadataForImage($this->getMetadataCacheDir(), $pageId, $basename);
		}
	}

	/**
	 * Hook after Pagefiles::delete($item) — remove cached metadata when an image is deleted.
	 */
	public function hookAfterPagefilesDelete(HookEvent $event): void {
		$item = $event->arguments(0);
		$pagefiles = $event->object;
		$pageId = ($pagefiles instanceof Pagefiles && $pagefiles->page && $pagefiles->page->id)
			? (int) $pagefiles->page->id
			: 0;

		if($item instanceof Pageimage) {
			$basename = (string) $item->basename();
		} else if(is_string($item) && $item !== '') {
			$basename = basename($item);
		} else {
			return;
		}

		SmartCropRunner::cleanupMetadataForImage($this->getMetadataCacheDir(), $pageId, $basename);
	}

	/**
	 * Hook after Pages::deleted(Page $page) — remove page metadata cache folder.
	 */
	public function hookAfterPagesDeleted(HookEvent $event): void {
		$page = $event->arguments(0);
		if($page instanceof Page && $page->id) {
			SmartCropRunner::cleanupMetadataForPage($this->getMetadataCacheDir(), (int) $page->id);
		}
	}

	/**
	 * Hook before Modules::saveConfig — handle "Reset to Zensally defaults" checkbox cleanly.
	 */
	public function hookBeforeSaveConfig(HookEvent $event): void {
		$class = $event->arguments(0);
		$className = is_object($class) ? $class->className() : (string) $class;
		if($className !== 'ImageSmartCrop') {
			return;
		}

		$data = $event->arguments(1);
		if(!is_array($data) || empty($data['resetDefaults'])) {
			return;
		}

		foreach(SmartCropRunner::ZENSALLY_DEFAULTS as $key => $defaultValue) {
			$data[$key] = $defaultValue;
		}
		$data['resetDefaults'] = 0;

		$event->arguments(1, $data);
		$this->message('ImageSmartCrop solver parameters were reset to native Zensally defaults.');
	}

	/**
	 * Ratios to precompute for this image with the module's normal solver settings.
	 * An after hook may filter or replace this list for an image, field or page.
	 *
	 * @return string[]
	 */
	public function ___getPrecomputeRatios(Pageimage $image): array {
		return SmartCropRunner::normalizePrecomputeRatios($this->getRuntimeSetting('precomputeRatios'));
	}

	/**
	 * Resolve a known runtime setting without changing the editable module data.
	 * The caller supplies only supported setting names; administrative actions such as resetDefaults are not read here.
	 */
	private function getRuntimeSetting(string $key): mixed {
		$siteConfig = $this->wire()->config->imageSmartCrop ?? null;
		return is_array($siteConfig) && array_key_exists($key, $siteConfig) ? $siteConfig[$key] : $this->get($key);
	}

	/**
	 * Return the persistent metadata cache directory inside ProcessWire's non-public cache root.
	 */
	public function getMetadataCacheDir(): string {
		return rtrim($this->wire()->config->paths->cache, '/\\') . DIRECTORY_SEPARATOR . 'ImageSmartCrop';
	}

	/**
	 * Return the bundled `bin/` directory inside this module.
	 */
	public function getModuleBinDir(): string {
		return __DIR__ . DIRECTORY_SEPARATOR . 'bin';
	}

	/**
	 * Inspect and resolve the configured or auto-detected `smartcrop` binary.
	 */
	public function resolveBinary(bool $probeVersion = false): array {
		return SmartCropRunner::inspectBinary(
			$this->getModuleBinDir(),
			(string) ($this->getRuntimeSetting('customBinaryPath') ?? ''),
			$probeVersion,
			$this->getMetadataCacheDir()
		);
	}

	/**
	 * Return current module solver configuration normalized against Zensally defaults.
	 */
	public function getSolverConfig(): array {
		$settings = [];
		foreach(array_keys(SmartCropRunner::ZENSALLY_DEFAULTS) as $key) {
			$settings[$key] = $this->getRuntimeSetting($key);
		}
		return SmartCropRunner::normalizeSolverConfig($settings);
	}

	/**
	 * Best-effort permission normalization for the matching bundled binary on module install.
	 * Never blocks installation; falls back cleanly to native ProcessWire cropping if unavailable.
	 */
	public function ___install(): void {
		$status = $this->resolveBinary(false);
		if(!$status['available'] && !empty($status['error'])) {
			$this->logError('Install check: ' . $status['error']);
		}
	}

	/**
	 * Clean up cached metadata on module uninstall.
	 */
	public function ___uninstall(): void {
		$cacheDir = $this->getMetadataCacheDir();
		if(is_dir($cacheDir)) {
			$this->wire()->files->rmdir($cacheDir, true);
		}
	}

	/**
	 * Check whether the target ProcessWire variation file (and WebP copy, if requested)
	 * already exists on disk, mirroring Pageimage::___size() filename rules.
	 */
	protected function variationAlreadyExists(
		Pageimage $image,
		int $width,
		int $height,
		array $effectiveOptions,
		string $scSuffix
	): bool {
		$suffix = $this->appendSuffix($effectiveOptions['suffix'] ?? array(), $scSuffix);
		sort($suffix);

		$sanitizer = $this->wire()->sanitizer;
		$cleanSuffix = array();
		foreach($suffix as $s) {
			$s = strtolower((string) $sanitizer->fieldName((string) $s));
			if($s !== '') {
				$cleanSuffix[] = $s;
			}
		}

		$suffixStr = count($cleanSuffix) ? '-' . implode('-', $cleanSuffix) : '';
		if(!empty($effectiveOptions['hidpi'])) {
			$suffixStr .= '-hidpi';
		}

		$ext = (string) $image->ext();
		$originalName = (string) $image->basename();
		$basename = basename($originalName, '.' . $ext);
		if(!empty($effectiveOptions['cleanFilename']) && strpos($basename, '.') !== false) {
			$basename = substr($basename, 0, strpos($basename, '.'));
		}

		$nameWidth = (isset($effectiveOptions['nameWidth']) && is_int($effectiveOptions['nameWidth']))
			? $effectiveOptions['nameWidth']
			: $width;
		$nameHeight = (isset($effectiveOptions['nameHeight']) && is_int($effectiveOptions['nameHeight']))
			? $effectiveOptions['nameHeight']
			: $height;

		$basenameNoExt = $basename . '.' . $nameWidth . 'x' . $nameHeight . $suffixStr;
		$finalBasename = $basenameNoExt . '.' . $ext;
		$pagefilesPath = $image->pagefiles->path();
		$filenameFinal = $pagefilesPath . $finalBasename;

		if(!is_file($filenameFinal)) {
			return false;
		}

		if(!empty($effectiveOptions['webpAdd'])) {
			$webpOptions = $this->wire()->config->webpOptions;
			if(!empty($effectiveOptions['webpName'])) {
				$filenameFinalWebp = $pagefilesPath . basename((string) $effectiveOptions['webpName'], '.webp') . '.webp';
			} else if(!empty($webpOptions['useSrcExt'])) {
				$filenameFinalWebp = $pagefilesPath . $finalBasename . '.webp';
			} else {
				$filenameFinalWebp = $pagefilesPath . $basenameNoExt . '.webp';
			}
			if(!is_file($filenameFinalWebp)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Append a suffix cleanly to ProcessWire's string-or-array suffix option.
	 *
	 * @param array|string $existing
	 * @return string[]
	 */
	protected function appendSuffix($existing, string $newSuffix): array {
		if(is_array($existing)) {
			$list = $existing;
		} else if(is_string($existing) && trim($existing) !== '') {
			$list = preg_split('/\s+/', trim($existing)) ?: array();
		} else {
			$list = array();
		}

		if(!in_array($newSuffix, $list, true)) {
			$list[] = $newSuffix;
		}
		return $list;
	}

	/**
	 * Log an error without outputting anything to the frontend.
	 */
	protected function logError(string $message): void {
		$this->wire()->log->save(self::LOG_NAME, $message);
	}
}
