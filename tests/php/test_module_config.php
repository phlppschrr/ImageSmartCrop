<?php
/**
 * Automated verification of ImageSmartCropConfig::getDefaults() and getInputfields()
 * using minimal ProcessWire Inputfield stubs.
 *
 * Run with:
 *   php tests/php/test_module_config.php
 */

declare(strict_types=1);

namespace ProcessWire {
	class WireData {
		protected array $data = array();
		public function get(string $key) { return $this->data[$key] ?? null; }
		public function set(string $key, $value): self { $this->data[$key] = $value; return $this; }
		public function wire(): object { return $GLOBALS['pw_test_wire']; }
	}
	class ModuleConfig extends WireData {
		public function getInputfields(): InputfieldWrapper { return new InputfieldWrapper(); }
	}
	class Inputfield {
		public const collapsedYes = 1;
		public array $props = array();
		public array $options = array();
		public array $children = array();
		public function __set(string $k, $v): void { $this->props[$k] = $v; }
		public function __get(string $k) { return $this->props[$k] ?? null; }
		public function addOption(string $k, string $v): void { $this->options[$k] = $v; }
		public function add(Inputfield $f): void { $this->children[] = $f; }
	}
	class InputfieldWrapper extends Inputfield {}
	class InputfieldMarkup extends Inputfield {}
	class InputfieldFieldset extends Inputfield {}
	class InputfieldCheckbox extends Inputfield {}
	class InputfieldRadios extends Inputfield {}
	class InputfieldText extends Inputfield {}
	class InputfieldInteger extends Inputfield {}
	class InputfieldFloat extends Inputfield {}
	interface Module {}
	interface ConfigurableModule {}
}

namespace {
	$GLOBALS['pw_test_wire'] = new class {
		public object $modules;
		public object $sanitizer;
		public object $config;

		public function __construct() {
			$this->config = (object) array(
				'paths' => (object) array('cache' => sys_get_temp_dir()),
			);
			$this->sanitizer = new class {
				public function entities(string $s): string {
					return htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
				}
			};
			$this->modules = new class {
				public function get(string $name): object {
					if($name === 'ImageSmartCrop') {
						return new \ProcessWire\ImageSmartCrop();
					}
					$cls = '\\ProcessWire\\' . $name;
					return new $cls();
				}
			};
		}
	};

	require_once __DIR__ . '/../../ImageSmartCrop.module.php';
	require_once __DIR__ . '/../../ImageSmartCropConfig.php';

	$cfg = new \ProcessWire\ImageSmartCropConfig();
	$defaults = $cfg->getDefaults();
	$fields = $cfg->getInputfields();

	$byName = array();
	$collect = static function($node) use (&$collect, &$byName): void {
		if(!empty($node->props['name'])) {
			$byName[$node->props['name']] = $node;
		}
		foreach($node->children as $child) {
			$collect($child);
		}
	};
	$collect($fields);

	$expected = array(
		'binaryStatus', 'enabled', 'cropMode', 'precomputeRatios', 'customBinaryPath',
		'band', 'cutWeight', 'thirdsWeight', 'horizonWeight',
		'uncapturedWeight', 'areaWeight', 'zoomPadding', 'minScaleFloor',
		'analyzeTimeout', 'cropTimeout', 'resetDefaults',
	);

	if(array_keys($byName) !== $expected) {
		fwrite(STDERR, "FAIL: unexpected config field set\n");
		exit(1);
	}

	// Verify Maximal-only fields declare showIf => 'cropMode=maximal'
	foreach(array('uncapturedWeight', 'areaWeight', 'zoomPadding', 'minScaleFloor') as $maxField) {
		if(($byName[$maxField]->props['showIf'] ?? '') !== 'cropMode=maximal') {
			fwrite(STDERR, "FAIL: {$maxField} missing showIf=cropMode=maximal\n");
			exit(1);
		}
	}

	// Verify Zensally defaults match sat_crop.rs
	$expectedDefaults = array(
		'cropMode' => 'minimal',
		'precomputeRatios' => '',
		'band' => 1,
		'cutWeight' => 4.0,
		'thirdsWeight' => 0.25,
		'horizonWeight' => 0.5,
		'uncapturedWeight' => 2.0,
		'areaWeight' => 0.15,
		'zoomPadding' => 0.5,
		'minScaleFloor' => 0.3,
	);
	foreach($expectedDefaults as $k => $v) {
		if(($defaults[$k] ?? null) !== $v) {
			fwrite(STDERR, "FAIL: default mismatch for {$k}\n");
			exit(1);
		}
	}

	echo "ImageSmartCropConfig tests passed (" . count($byName) . " fields verified).\n";
}
