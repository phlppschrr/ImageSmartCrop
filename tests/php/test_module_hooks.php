<?php
/**
 * Integration tests exercising ImageSmartCrop.module.php hooks directly
 * using minimal ProcessWire API stubs and the real compiled smartcrop binary.
 *
 * Run with:
 *   php tests/php/test_module_hooks.php [path/to/smartcrop-binary]
 */

declare(strict_types=1);

namespace ProcessWire {
	interface Module {}
	interface ConfigurableModule {}

	class WireData {
		protected array $data = array();
		public array $messages = array();
		public array $hooks = array();
		protected static ?object $wireInstance = null;

		public static function setTestWire(object $wire): void {
			self::$wireInstance = $wire;
		}

		public function wire(): object {
			return self::$wireInstance;
		}

		public function __call(string $name, array $args) {
			return $this->{'___' . $name}(...$args);
		}

		public function __get(string $key) {
			return $this->data[$key] ?? null;
		}

		public function __set(string $key, $value): void {
			$this->data[$key] = $value;
		}

		public function set(string $key, $value): self {
			$this->data[$key] = $value;
			return $this;
		}

		public function get(string $key) {
			return $this->data[$key] ?? null;
		}

		public function addHookBefore(string $method, object $obj, string $handler): void {
			$this->hooks[] = ['before', $method, $handler];
		}

		public function addHookAfter(string $method, object $obj, string $handler): void {
			$this->hooks[] = ['after', $method, $handler];
		}

		public function message(string $text): void {
			$this->messages[] = $text;
		}
	}

	class HookEvent {
		public object $object;
		public array $args;

		public function __construct(object $object, array $args) {
			$this->object = $object;
			$this->args = $args;
		}

		public function arguments($index, $value = null) {
			if(func_num_args() === 2) {
				$this->args[$index] = $value;
				return null;
			}
			return $this->args[$index] ?? null;
		}
	}

	class Page {
		public int $id;
		public function __construct(int $id) {
			$this->id = $id;
		}
	}

	class Pagefiles {
		public Page $page;
		private string $path;

		public function __construct(Page $page, string $path) {
			$this->page = $page;
			$this->path = rtrim($path, '/') . '/';
		}

		public function path(): string {
			return $this->path;
		}
	}

	class Pageimage {
		public Page $page;
		public Pagefiles $pagefiles;
		public bool $hasFocus = false;
		private string $filename;
		private int $w;
		private int $h;

		public function __construct(Page $page, Pagefiles $pagefiles, string $filename, int $w, int $h, bool $hasFocus = false) {
			$this->page = $page;
			$this->pagefiles = $pagefiles;
			$this->filename = $filename;
			$this->w = $w;
			$this->h = $h;
			$this->hasFocus = $hasFocus;
		}

		public function filename(): string { return $this->filename; }
		public function basename(): string { return basename($this->filename); }
		public function ext(): string { return strtolower(pathinfo($this->filename, PATHINFO_EXTENSION)); }
		public function width(): int { return $this->w; }
		public function height(): int { return $this->h; }
	}
}

namespace {
	require_once __DIR__ . '/../../ImageSmartCrop.module.php';

	use ProcessWire\HookEvent;
	use ProcessWire\ImageSmartCrop;
	use ProcessWire\Page;
	use ProcessWire\Pagefiles;
	use ProcessWire\Pageimage;
	use ProcessWire\SmartCropRunner;
	use ProcessWire\WireData;

	$passed = 0;
	$failed = 0;

	function tAssert(bool $cond, string $msg): void {
		global $passed, $failed;
		if($cond) {
			$passed++;
		} else {
			$failed++;
			fwrite(STDERR, "FAIL: {$msg}\n");
		}
	}

	$tmpDir = sys_get_temp_dir() . '/imagesmartcrop_hooks_test_' . getmypid();
	$filesDir = $tmpDir . '/files/101';
	$cacheDir = $tmpDir . '/cache';
	@mkdir($filesDir, 0755, true);
	@mkdir($cacheDir, 0755, true);

	$binaryPath = $argv[1] ?? (__DIR__ . '/../../rust/target/x86_64-unknown-linux-musl/release/smartcrop');
	$usingStub = false;
	$stubPath = $tmpDir . '/mock-smartcrop';
	if(!is_file($binaryPath) || !is_executable($binaryPath)) {
		if(PHP_OS_FAMILY === 'Windows') {
			echo "SKIP: binary not found at {$binaryPath}\n";
			exit(0);
		}
		$stubScript = <<<'SH'
#!/bin/sh
case "$1" in
  --version)
    echo "smartcrop 0.1.0-stub"
    exit 0
    ;;
  analyze)
    echo '{"v":1,"stub":true}'
    exit 0
    ;;
  crop)
    MODE="minimal"
    for arg in "$@"; do
      if [ "$PREV" = "--mode" ]; then
        MODE="$arg"
      fi
      PREV="$arg"
    done
    if [ "$MODE" = "maximal" ]; then
      echo '{"x":180,"y":40,"width":320,"height":320}'
    else
      echo '{"x":120,"y":0,"width":400,"height":400}'
    fi
    exit 0
    ;;
esac
exit 1
SH;
		file_put_contents($stubPath, $stubScript);
		chmod($stubPath, 0755);
		$binaryPath = $stubPath;
		$usingStub = true;
		echo "NOTE: Real smartcrop binary not found; running hook suite with temporary CLI stub.\n";
	}

	$logs = array();
	$unlinked = array();

	$wire = new class($cacheDir, $logs, $unlinked) {
		public object $config;
		public object $sanitizer;
		public object $log;
		public object $files;

		public function __construct(string $cacheDir, array &$logs, array &$unlinked) {
			$this->config = (object) array(
				'paths' => (object) array('cache' => $cacheDir),
				'imageSizerOptions' => array(),
				'webpOptions' => array('useSrcExt' => false),
			);
			$this->sanitizer = new class {
				public function fieldName(string $s): string {
					return preg_replace('/[^a-zA-Z0-9_]/', '', $s);
				}
			};
			$this->log = new class($logs) {
				private array $logs;
				public function __construct(array &$logs) { $this->logs = &$logs; }
				public function save(string $name, string $msg): void { $this->logs[] = [$name, $msg]; }
			};
			$this->files = new class($unlinked) {
				private array $unlinked;
				public function __construct(array &$unlinked) { $this->unlinked = &$unlinked; }
				public function unlink(string $path, bool $limitPath = false): bool {
					$this->unlinked[] = $path;
					return @unlink($path);
				}
				public function rmdir(string $path, bool $recursive = false): bool {
					return true;
				}
			};
		}
	};
	WireData::setTestWire($wire);

	$module = new ImageSmartCrop();
	foreach(SmartCropRunner::ZENSALLY_DEFAULTS as $k => $v) {
		$module->set($k, $v);
	}
	$module->set('enabled', 1);
	$module->set('customBinaryPath', $binaryPath);
	$module->set('analyzeTimeout', 30);
	$module->set('cropTimeout', 10);
	$module->init();

	$module->precomputeRatios = ['1920:1080', '16:9', '4:3'];


	tAssert(count($module->hooks) === 6, 'init() registered all 6 ProcessWire lifecycle hooks');

	// Create test JPEG inside simulated pagefiles dir
	$imgFile = $filesDir . '/hero.jpg';
	$gd = imagecreatetruecolor(640, 400);
	imagefilledrectangle($gd, 0, 0, 639, 399, imagecolorallocate($gd, 80, 120, 160));
	imagefilledrectangle($gd, 420, 80, 560, 320, imagecolorallocate($gd, 240, 80, 50));
	imagejpeg($gd, $imgFile, 90);
	imagedestroy($gd);

	$page = new Page(101);
	$pagefiles = new Pagefiles($page, $filesDir);
	$pageimage = new Pageimage($page, $pagefiles, $imgFile, 640, 400, false);

	// 1. First size(400, 400) call -> sets cropExtra + sc<hash> suffix
	$ev1 = new HookEvent($pageimage, [400, 400, []]);
	$module->hookBeforePageimageSize($ev1);
	$opts1 = $ev1->arguments(2);
	tAssert(isset($opts1['cropExtra']) && count($opts1['cropExtra']) === 4, 'first size(400,400) populated cropExtra');
	tAssert(!empty($opts1['suffix']) && SmartCropRunner::isSmartCropSuffix($opts1['suffix'][0]), 'first size(400,400) added sc<hash> suffix');
	tAssert(str_starts_with($opts1['suffix'][0], 'sc') && !str_starts_with($opts1['suffix'][0], 'sco'), 'default call uses sc<hash> prefix');
	$scSuffix = $opts1['suffix'][0];
	tAssert($module->getPrecomputeRatios($pageimage) === ['16:9', '4:3'], 'runtime ratio list is normalized');
	$wire->config->imageSmartCrop = ['unrelated' => true];
	tAssert($module->getPrecomputeRatios($pageimage) === ['16:9', '4:3'], 'missing file config key keeps the module setting');
	$wire->config->imageSmartCrop = ['precomputeRatios' => ['3:2', '6:4']];
	tAssert($module->getPrecomputeRatios($pageimage) === ['3:2'], 'config file ratio list replaces and normalizes the module setting');
	$wire->config->imageSmartCrop = ['precomputeRatios' => []];
	tAssert($module->getPrecomputeRatios($pageimage) === [], 'explicit empty file list opts out');
	tAssert($module->precomputeRatios === ['1920:1080', '16:9', '4:3'], 'config file leaves the module setting unchanged');
	unset($wire->config->imageSmartCrop);
	if(!$usingStub) {
		$files = glob($module->getMetadataCacheDir() . '/p101/*.crop.json.rects');
		tAssert(count($files) === 1, 'first eligible size precomputed one ratio cache');
		$ratioCache = $files ? json_decode(file_get_contents($files[0]), true) : [];
		tAssert(array_keys($ratioCache['rects'] ?? []) === ['16:9', '4:3'], 'only configured ratios were prepared');
	}


	// 2. Simulate existing cached variation on disk -> MUST NOT compute cropExtra (zero binary calls!)
	$variationFile = "{$filesDir}/hero.400x400-{$scSuffix}.jpg";
	file_put_contents($variationFile, 'cached variation bytes');

	$ev2 = new HookEvent($pageimage, [400, 400, []]);
	$module->hookBeforePageimageSize($ev2);
	$opts2 = $ev2->arguments(2);
	tAssert(!isset($opts2['cropExtra']), 'existing variation skips cropExtra computation (zero crop binary calls)');
	tAssert(in_array($scSuffix, $opts2['suffix'] ?? [], true), 'existing variation still attaches sc<hash> suffix');

	// 3. Manual focus point -> MUST leave options completely untouched by default
	$focusedImg = new Pageimage($page, $pagefiles, $imgFile, 640, 400, true);
	$evFocus = new HookEvent($focusedImg, [400, 400, []]);
	$module->hookBeforePageimageSize($evFocus);
	tAssert($evFocus->arguments(2) === [], 'manual focus point bypasses smartcrop by default');

	// 3b. Manual focus point + explicit 'smartcrop' => true -> overrides focus & sets focus=false (cache hit on default variation!)
	$evFocusForceHit = new HookEvent($focusedImg, [400, 400, ['smartcrop' => true]]);
	$module->hookBeforePageimageSize($evFocusForceHit);
	$optsFocusHit = $evFocusForceHit->arguments(2);
	tAssert(in_array($scSuffix, $optsFocusHit['suffix'] ?? [], true), 'smartcrop=true on focused image attaches sc<hash> suffix on cache hit');
	tAssert(($optsFocusHit['focus'] ?? null) === false, 'smartcrop=true on focused image forces focus=false on cache hit');
	tAssert(!isset($optsFocusHit['cropExtra']), 'smartcrop=true cache hit skips binary invocation');

	// 3c. Manual focus point + explicit 'smartcrop' => 'maximal' -> cache miss, sets cropExtra, sco<hash>, AND focus=false
	$evFocusForceMax = new HookEvent($focusedImg, [400, 400, ['smartcrop' => 'maximal']]);
	$module->hookBeforePageimageSize($evFocusForceMax);
	$optsFocusMax = $evFocusForceMax->arguments(2);
	tAssert(isset($optsFocusMax['cropExtra']) && count($optsFocusMax['cropExtra']) === 4, 'smartcrop="maximal" on focused image computes cropExtra');
	tAssert(!empty($optsFocusMax['suffix']) && str_starts_with($optsFocusMax['suffix'][0], 'sco'), 'per-call mode override uses sco<hash> suffix');
	tAssert(($optsFocusMax['focus'] ?? null) === false, 'smartcrop="maximal" on focused image forces focus=false on cache miss');
	$scoMaxSuffix = $optsFocusMax['suffix'][0];

	// 3d. Manual focus point + explicit 'smartcrop' => true AND 'focus' => true -> explicit focus wins
	$evFocusExplicit = new HookEvent($focusedImg, [400, 400, ['smartcrop' => true, 'focus' => true]]);
	$module->hookBeforePageimageSize($evFocusExplicit);
	tAssert(!isset($evFocusExplicit->arguments(2)['cropExtra']), 'explicit focus=true still wins over smartcrop=true');
	tAssert(empty($evFocusExplicit->arguments(2)['suffix']), 'explicit focus=true attaches no smartcrop suffix');

	// 3e. Per-call 'smartcrop' => false opts out even when module is enabled
	$evOptOut = new HookEvent($pageimage, [400, 400, ['smartcrop' => false]]);
	$module->hookBeforePageimageSize($evOptOut);
	tAssert(!isset($evOptOut->arguments(2)['cropExtra']), 'smartcrop=false bypasses smartcrop');
	tAssert(empty($evOptOut->arguments(2)['suffix']), 'smartcrop=false attaches no smartcrop suffix');

	// 3f. Per-call solver parameter array (snake_case + mode alias) -> sco<hash> distinct from maximal defaults
	$evSolverOverride = new HookEvent($pageimage, [400, 400, ['smartcrop' => ['mode' => 'maximal', 'cut_weight' => 7.0, 'zoom_padding' => 0.25]]]);
	$module->hookBeforePageimageSize($evSolverOverride);
	$optsSolver = $evSolverOverride->arguments(2);
	tAssert(isset($optsSolver['cropExtra']) && count($optsSolver['cropExtra']) === 4, 'per-call solver array computes cropExtra');
	tAssert(!empty($optsSolver['suffix']) && str_starts_with($optsSolver['suffix'][0], 'sco'), 'per-call solver array uses sco<hash> suffix');
	tAssert($optsSolver['suffix'][0] !== $scoMaxSuffix, 'custom solver weights produce distinct sco<hash> suffix');

	// 3g. No-op per-call override (passing 'minimal' when module is already 'minimal') reuses default sc<hash>
	$evNoOpOverride = new HookEvent($pageimage, [400, 400, ['smartcrop' => 'minimal']]);
	$module->hookBeforePageimageSize($evNoOpOverride);
	$optsNoOp = $evNoOpOverride->arguments(2);
	tAssert(in_array($scSuffix, $optsNoOp['suffix'] ?? [], true), 'no-op per-call override reuses default sc<hash> variation');

	// 3h. Global enabled = 0: default calls bypass, explicit 'smartcrop' => true / array still runs!
	$module->set('enabled', 0);
	$evDisabledDefault = new HookEvent($pageimage, [400, 400, []]);
	$module->hookBeforePageimageSize($evDisabledDefault);
	tAssert($evDisabledDefault->arguments(2) === [], 'enabled=0 bypasses default size() calls');

	$evDisabledOptIn = new HookEvent($pageimage, [400, 400, ['smartcrop' => ['cropMode' => 'maximal', 'cutWeight' => 6.0]]]);
	$module->hookBeforePageimageSize($evDisabledOptIn);
	$optsDisabledOptIn = $evDisabledOptIn->arguments(2);
	tAssert(isset($optsDisabledOptIn['cropExtra']) && count($optsDisabledOptIn['cropExtra']) === 4, 'enabled=0 still allows explicit per-call smartcrop opt-in');
	tAssert(!empty($optsDisabledOptIn['suffix']) && str_starts_with($optsDisabledOptIn['suffix'][0], 'sco'), 'enabled=0 opt-in attaches sco<hash> suffix');
	$module->set('enabled', 1);

	// The site config overrides only specified runtime keys; it never mutates admin settings.
	$fileSolver = [
		'cropMode' => 'maximal', 'band' => 3, 'cutWeight' => 0.0, 'thirdsWeight' => 0.4,
		'horizonWeight' => 0.75, 'uncapturedWeight' => 2.5, 'areaWeight' => 0.2,
		'zoomPadding' => 0.8, 'minScaleFloor' => 0.4,
	];
	$module->customBinaryPath = '/not-a-real-binary';
	$wire->config->imageSmartCrop = $fileSolver + ['enabled' => false, 'customBinaryPath' => $binaryPath, 'analyzeTimeout' => 12, 'cropTimeout' => 4];
	tAssert($module->getSolverConfig() === $fileSolver, 'all solver keys honor site config, including zero');
	tAssert($module->resolveBinary(false)['path'] === realpath($binaryPath), 'binary resolution uses the site config before the saved path');
	$ev = new HookEvent($pageimage, [360, 360, []]);
	$module->hookBeforePageimageSize($ev);
	tAssert($ev->arguments(2) === [], 'site config can disable automatic crops despite the saved enabled setting');
	$ev = new HookEvent($pageimage, [360, 360, ['smartcrop' => true]]);
	$module->hookBeforePageimageSize($ev);
	tAssert(!empty($ev->arguments(2)['cropExtra']), 'explicit opt-in still uses the configured binary with site enabled=false');
	$getSetting = new \ReflectionMethod($module, 'getRuntimeSetting');
	$getSetting->setAccessible(true);
	tAssert($getSetting->invoke($module, 'analyzeTimeout') === 12 && $getSetting->invoke($module, 'cropTimeout') === 4, 'both timeout settings use site config');
	tAssert($module->enabled === 1 && $module->cropMode === 'minimal' && $module->customBinaryPath === '/not-a-real-binary', 'site settings do not mutate saved properties');
	unset($wire->config->imageSmartCrop);
	$module->customBinaryPath = $binaryPath;

	// 4. Proportional width(400) -> MUST leave options untouched
	$evProp = new HookEvent($pageimage, [400, 0, []]);
	$module->hookBeforePageimageSize($evProp);
	tAssert($evProp->arguments(2) === [], 'proportional width(400) bypasses smartcrop');

	// 5. Explicit cropping='north' -> MUST leave options untouched (even with smartcrop=true)
	$evNorth = new HookEvent($pageimage, [400, 400, ['cropping' => 'north', 'smartcrop' => true]]);
	$module->hookBeforePageimageSize($evNorth);
	tAssert(!isset($evNorth->arguments(2)['cropExtra']), 'explicit cropping=north bypasses smartcrop even with smartcrop=true');

	// 6. Superseded sc<oldhash> variation cleanup on createdVariation MUST preserve sco<hash> overrides!
	$oldVar = "{$filesDir}/hero.400x400-sc00000000.jpg";
	$oldVarWebp = "{$filesDir}/hero.400x400-sc00000000.webp";
	$overrideVar = "{$filesDir}/hero.400x400-{$scoMaxSuffix}.jpg";
	$otherSizeVar = "{$filesDir}/hero.800x600-sc00000000.jpg";
	$nativeVar = "{$filesDir}/hero.400x400.jpg";
	file_put_contents($oldVar, 'old');
	file_put_contents($oldVarWebp, 'oldwebp');
	file_put_contents($overrideVar, 'override');
	file_put_contents($otherSizeVar, 'other');
	file_put_contents($nativeVar, 'native');

	$evCreated = new HookEvent($pageimage, [$pageimage, ['filenameFinal' => $variationFile]]);
	$module->hookAfterCreatedVariation($evCreated);
	tAssert(!file_exists($oldVar), 'superseded sc variation for same size was cleaned up');
	tAssert(!file_exists($oldVarWebp), 'superseded sc webp sibling was cleaned up');
	tAssert(file_exists($variationFile), 'newly created sc variation was preserved');
	tAssert(file_exists($overrideVar), 'per-call sco<hash> override variation at same dimensions was preserved');
	tAssert(file_exists($otherSizeVar), 'other dimension variation was preserved');
	tAssert(file_exists($nativeVar), 'native non-smartcrop variation was preserved');

	// 7. Reset-to-defaults hook on Modules::saveConfig
	$evSave = new HookEvent($module, ['ImageSmartCrop', ['cropMode' => 'maximal', 'cutWeight' => 9.5, 'resetDefaults' => 1]]);
	$module->hookBeforeSaveConfig($evSave);
	$savedData = $evSave->arguments(1);
	tAssert($savedData['cropMode'] === 'minimal', 'resetDefaults restored cropMode=minimal');
	tAssert($savedData['cutWeight'] === 4.0, 'resetDefaults restored cutWeight=4.0');
	tAssert($savedData['resetDefaults'] === 0, 'resetDefaults cleared checkbox flag');

	// 8. Lifecycle cleanup hooks (Pagefiles::delete and Pages::deleted)
	$evDel = new HookEvent($pagefiles, [$pageimage]);
	$module->hookAfterPagefilesDelete($evDel);
	$evPageDel = new HookEvent($module, [$page]);
	$module->hookAfterPagesDeleted($evPageDel);
	tAssert(!is_dir($cacheDir . '/ImageSmartCrop/p101'), 'Pages::deleted removed page metadata cache directory');

	// Cleanup test files
	foreach(glob($filesDir . '/*') ?: [] as $f) @unlink($f);
	if($usingStub) {
		@unlink($stubPath);
	}
	@rmdir($filesDir);
	@rmdir($tmpDir . '/files');
	@unlink($cacheDir . '/ImageSmartCrop/binary-version.json');
	@rmdir($cacheDir . '/ImageSmartCrop');
	@rmdir($cacheDir);
	@rmdir($tmpDir);

	echo "ProcessWire hook tests finished: {$passed} passed, {$failed} failed.\n";
	exit($failed > 0 ? 1 : 0);
}
