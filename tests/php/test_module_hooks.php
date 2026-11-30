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
	require_once __DIR__ . '/../../processwire/ImageSmartCrop.module.php';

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

	$binaryPath = $argv[1] ?? (__DIR__ . '/../../rust/target/x86_64-unknown-linux-musl/release/smartcrop');
	if(!is_file($binaryPath) || !is_executable($binaryPath)) {
		echo "SKIP: binary not found at {$binaryPath}\n";
		exit(0);
	}

	$tmpDir = sys_get_temp_dir() . '/imagesmartcrop_hooks_test_' . getmypid();
	$filesDir = $tmpDir . '/files/101';
	$cacheDir = $tmpDir . '/cache';
	@mkdir($filesDir, 0755, true);
	@mkdir($cacheDir, 0755, true);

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
	$scSuffix = $opts1['suffix'][0];

	// 2. Simulate existing cached variation on disk -> MUST NOT compute cropExtra (zero binary calls!)
	$variationFile = "{$filesDir}/hero.400x400-{$scSuffix}.jpg";
	file_put_contents($variationFile, 'cached variation bytes');

	// Temporarily point binary path to a non-existent file; cache-hit check happens AFTER binary resolve,
	// so keep valid binary and verify cropExtra is NOT set (only suffix attached for PW cache hit).
	$ev2 = new HookEvent($pageimage, [400, 400, []]);
	$module->hookBeforePageimageSize($ev2);
	$opts2 = $ev2->arguments(2);
	tAssert(!isset($opts2['cropExtra']), 'existing variation skips cropExtra computation (zero crop binary calls)');
	tAssert(in_array($scSuffix, $opts2['suffix'] ?? [], true), 'existing variation still attaches sc<hash> suffix');

	// 3. Manual focus point -> MUST leave options completely untouched
	$focusedImg = new Pageimage($page, $pagefiles, $imgFile, 640, 400, true);
	$evFocus = new HookEvent($focusedImg, [400, 400, []]);
	$module->hookBeforePageimageSize($evFocus);
	tAssert($evFocus->arguments(2) === [], 'manual focus point bypasses smartcrop');

	// 4. Proportional width(400) -> MUST leave options untouched
	$evProp = new HookEvent($pageimage, [400, 0, []]);
	$module->hookBeforePageimageSize($evProp);
	tAssert($evProp->arguments(2) === [], 'proportional width(400) bypasses smartcrop');

	// 5. Explicit cropping='north' -> MUST leave options untouched
	$evNorth = new HookEvent($pageimage, [400, 400, ['cropping' => 'north']]);
	$module->hookBeforePageimageSize($evNorth);
	tAssert(!isset($evNorth->arguments(2)['cropExtra']), 'explicit cropping=north bypasses smartcrop');

	// 6. Superseded sc<oldhash> variation cleanup on createdVariation
	$oldVar = "{$filesDir}/hero.400x400-sc00000000.jpg";
	$oldVarWebp = "{$filesDir}/hero.400x400-sc00000000.webp";
	$otherSizeVar = "{$filesDir}/hero.800x600-sc00000000.jpg";
	$nativeVar = "{$filesDir}/hero.400x400.jpg";
	file_put_contents($oldVar, 'old');
	file_put_contents($oldVarWebp, 'oldwebp');
	file_put_contents($otherSizeVar, 'other');
	file_put_contents($nativeVar, 'native');

	$evCreated = new HookEvent($pageimage, [$pageimage, ['filenameFinal' => $variationFile]]);
	$module->hookAfterCreatedVariation($evCreated);
	tAssert(!file_exists($oldVar), 'superseded sc variation for same size was cleaned up');
	tAssert(!file_exists($oldVarWebp), 'superseded sc webp sibling was cleaned up');
	tAssert(file_exists($variationFile), 'newly created sc variation was preserved');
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
	@rmdir($filesDir);
	@rmdir($tmpDir . '/files');
	@rmdir($cacheDir . '/ImageSmartCrop');
	@rmdir($cacheDir);
	@rmdir($tmpDir);

	echo "ProcessWire hook tests finished: {$passed} passed, {$failed} failed.\n";
	exit($failed > 0 ? 1 : 0);
}
