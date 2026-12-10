<?php
/**
 * Automated functional and integration test suite for the ImageSmartCrop PHP module.
 *
 * Run with:
 *   php tests/php/run_tests.php [path/to/smartcrop-binary]
 */

declare(strict_types=1);

require_once __DIR__ . '/../../SmartCropRunner.php';

use ProcessWire\SmartCropRunner;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $msg): void {
	global $passed, $failed;
	if($cond) {
		$passed++;
	} else {
		$failed++;
		fwrite(STDERR, "FAIL: {$msg}\n");
	}
}

function assertSame($expected, $actual, string $msg): void {
	global $passed, $failed;
	if($expected === $actual) {
		$passed++;
	} else {
		$failed++;
		fwrite(STDERR, "FAIL: {$msg} (expected " . var_export($expected, true) . ", got " . var_export($actual, true) . ")\n");
	}
}

// ---------------------------------------------------------------------------
// 1. Platform binary detection
// ---------------------------------------------------------------------------
assertSame('smartcrop-linux-x86_64', SmartCropRunner::detectPlatformBinaryName('Linux', 'x86_64'), 'detect Linux x86_64');
assertSame('smartcrop-linux-aarch64', SmartCropRunner::detectPlatformBinaryName('Linux', 'aarch64'), 'detect Linux aarch64');
assertSame('smartcrop-macos-aarch64', SmartCropRunner::detectPlatformBinaryName('Darwin', 'arm64'), 'detect macOS Apple Silicon');
assertSame('smartcrop-macos-x86_64', SmartCropRunner::detectPlatformBinaryName('Darwin', 'x86_64'), 'detect macOS Intel');
assertSame(null, SmartCropRunner::detectPlatformBinaryName('Windows', 'x86_64'), 'unsupported Windows returns null');
assertSame(null, SmartCropRunner::detectPlatformBinaryName('Linux', 'riscv64'), 'unsupported arch returns null');

// ---------------------------------------------------------------------------
// 2. Priority & eligibility matrix (ProcessWire cropping rules)
// ---------------------------------------------------------------------------
// Standard eligible call: $image->size(800, 600)
assertTrue(SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, []), 'eligible jpg size(800, 600)');
assertTrue(SmartCropRunner::shouldSmartCrop(800, 600, 'PNG', false, []), 'eligible PNG size(800, 600)');
assertTrue(SmartCropRunner::shouldSmartCrop(800, 600, 'webp', false, []), 'eligible webp size(800, 600)');
assertTrue(SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['cropping' => true]), 'eligible explicit cropping=true');
assertTrue(SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['cropping' => 1]), 'eligible cropping=1');

// Proportional scaling MUST NOT be intercepted
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 0, 'jpg', false, []), 'skip width(800)');
assertTrue(!SmartCropRunner::shouldSmartCrop(0, 600, 'jpg', false, []), 'skip height(600)');

// Unsupported formats MUST NOT be intercepted
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'gif', false, []), 'skip gif');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'svg', false, []), 'skip svg');

// Manual ProcessWire focus point MUST take precedence
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', true, []), 'manual focus takes precedence');
assertTrue(SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', true, ['focus' => false]), 'focus=false allows smartcrop');

// Explicit cropping instructions MUST be respected
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['cropping' => false]), 'respect cropping=false');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['cropping' => 'center']), 'respect cropping=center');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['cropping' => 'north']), 'respect cropping=north');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['cropping' => 'nw']), 'respect cropping=nw');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['cropping' => 'x10y20']), 'respect cropping=x10y20');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['cropping' => ['30%', '40%']]), 'respect array cropping');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['cropExtra' => [0, 0, 100, 100]]), 'respect explicit cropExtra');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['rotate' => 90]), 'skip explicit rotate');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['flip' => 'h']), 'skip explicit flip');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['autoRotation' => false]), 'skip autoRotation=false');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['allowOriginal' => true]), 'skip sole allowOriginal=true');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, [], ['cropping' => false]), 'respect global $config->imageSizerOptions cropping=false');
assertTrue(SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['cropping' => true], ['cropping' => false]), 'caller cropping=true overrides config cropping=false');

// Per-call `smartcrop` option parsing & priority rules
$parsedNull = SmartCropRunner::parseSmartCropOption(null);
assertSame(false, $parsedNull['explicit'], 'parseSmartCropOption(null) is not explicit');
assertSame(null, $parsedNull['enabled'], 'parseSmartCropOption(null) enabled is null');
assertSame([], $parsedNull['overrides'], 'parseSmartCropOption(null) has no overrides');

$parsedFalse = SmartCropRunner::parseSmartCropOption(false);
assertSame(true, $parsedFalse['explicit'], 'parseSmartCropOption(false) is explicit');
assertSame(false, $parsedFalse['enabled'], 'parseSmartCropOption(false) disables smartcrop');

assertSame(false, SmartCropRunner::parseSmartCropOption(0)['enabled'], 'parseSmartCropOption(0) disables smartcrop');
assertSame(false, SmartCropRunner::parseSmartCropOption('off')['enabled'], 'parseSmartCropOption("off") disables smartcrop');
assertSame(false, SmartCropRunner::parseSmartCropOption('false')['enabled'], 'parseSmartCropOption("false") disables smartcrop');
assertSame(false, SmartCropRunner::parseSmartCropOption(['enabled' => false, 'cropMode' => 'maximal'])['enabled'], 'parseSmartCropOption([enabled=>false]) disables smartcrop');

$parsedTrue = SmartCropRunner::parseSmartCropOption(true);
assertSame(true, $parsedTrue['explicit'], 'parseSmartCropOption(true) is explicit');
assertSame(true, $parsedTrue['enabled'], 'parseSmartCropOption(true) enables smartcrop');
assertSame([], $parsedTrue['overrides'], 'parseSmartCropOption(true) has no overrides');
assertSame(true, SmartCropRunner::parseSmartCropOption(1)['enabled'], 'parseSmartCropOption(1) enables smartcrop');
assertSame(true, SmartCropRunner::parseSmartCropOption('on')['enabled'], 'parseSmartCropOption("on") enables smartcrop');

$parsedMaxStr = SmartCropRunner::parseSmartCropOption('MAXIMAL');
assertSame(true, $parsedMaxStr['explicit'], 'parseSmartCropOption("MAXIMAL") is explicit');
assertSame(true, $parsedMaxStr['enabled'], 'parseSmartCropOption("MAXIMAL") enables smartcrop');
assertSame(['cropMode' => 'maximal'], $parsedMaxStr['overrides'], 'parseSmartCropOption("MAXIMAL") sets cropMode=maximal');

$parsedMinStr = SmartCropRunner::parseSmartCropOption('minimal');
assertSame(['cropMode' => 'minimal'], $parsedMinStr['overrides'], 'parseSmartCropOption("minimal") sets cropMode=minimal');

$parsedUnknownStr = SmartCropRunner::parseSmartCropOption('bogus');
assertSame(false, $parsedUnknownStr['explicit'], 'unknown string option is ignored cleanly');

$parsedCamel = SmartCropRunner::parseSmartCropOption([
	'cropMode' => 'maximal',
	'band' => 3,
	'cutWeight' => 6.0,
	'thirdsWeight' => 0.5,
	'horizonWeight' => 0.75,
	'uncapturedWeight' => 3.5,
	'areaWeight' => 0.25,
	'zoomPadding' => 0.2,
	'minScaleFloor' => 0.4,
	'unknownKey' => 999,
]);
assertSame(true, $parsedCamel['enabled'], 'camelCase array enables smartcrop');
assertSame('maximal', $parsedCamel['overrides']['cropMode'], 'camelCase cropMode parsed');
assertSame(3, $parsedCamel['overrides']['band'], 'camelCase band parsed');
assertSame(6.0, $parsedCamel['overrides']['cutWeight'], 'camelCase cutWeight parsed');
assertSame(0.2, $parsedCamel['overrides']['zoomPadding'], 'camelCase zoomPadding parsed');
assertTrue(!array_key_exists('unknownKey', $parsedCamel['overrides']), 'unknown array keys ignored');

$parsedSnake = SmartCropRunner::parseSmartCropOption([
	'mode' => 'maximal',
	'cut_weight' => 5.5,
	'thirds_weight' => 0.4,
	'horizon_weight' => 0.8,
	'uncaptured_weight' => 2.5,
	'area_weight' => 0.2,
	'zoom_padding' => 0.3,
	'min_scale_floor' => 0.5,
]);
assertSame('maximal', $parsedSnake['overrides']['cropMode'], 'mode alias maps to cropMode');
assertSame(5.5, $parsedSnake['overrides']['cutWeight'], 'snake_case cut_weight maps to cutWeight');
assertSame(0.3, $parsedSnake['overrides']['zoomPadding'], 'snake_case zoom_padding maps to zoomPadding');
assertSame(0.5, $parsedSnake['overrides']['minScaleFloor'], 'snake_case min_scale_floor maps to minScaleFloor');

$parsedCropModeSnake = SmartCropRunner::parseSmartCropOption(['crop_mode' => 'maximal']);
assertSame('maximal', $parsedCropModeSnake['overrides']['cropMode'], 'snake_case crop_mode maps to cropMode');

// Solver config merging & clamping
$merged = SmartCropRunner::mergeSolverConfig(SmartCropRunner::ZENSALLY_DEFAULTS, [
	'cropMode' => 'maximal',
	'band' => 999,
	'zoomPadding' => -5.0,
	'minScaleFloor' => 2.0,
	'cutWeight' => 7.5,
]);
assertSame('maximal', $merged['cropMode'], 'mergeSolverConfig applies cropMode override');
assertSame(64, $merged['band'], 'mergeSolverConfig clamps band to max 64');
assertSame(0.0, $merged['zoomPadding'], 'mergeSolverConfig clamps zoomPadding to min 0.0');
assertSame(1.0, $merged['minScaleFloor'], 'mergeSolverConfig clamps minScaleFloor to max 1.0');
assertSame(7.5, $merged['cutWeight'], 'mergeSolverConfig applies cutWeight override');
assertSame(0.25, $merged['thirdsWeight'], 'mergeSolverConfig preserves untouched base defaults');

// Per-call smartcrop eligibility & focus precedence
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['smartcrop' => false]), 'smartcrop=false opts out');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['smartcrop' => ['enabled' => false]]), 'smartcrop=[enabled=>false] opts out');
assertTrue(SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', true, ['smartcrop' => true]), 'smartcrop=true overrides manual focus point');
assertTrue(SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', true, ['smartcrop' => 'maximal']), 'smartcrop="maximal" overrides manual focus point');
assertTrue(SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', true, ['smartcrop' => ['cutWeight' => 6.0]]), 'smartcrop=[...] overrides manual focus point');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', true, ['smartcrop' => true, 'focus' => true]), 'explicit focus=true still wins over smartcrop=true');
assertTrue(SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', true, ['smartcrop' => true, 'focus' => false]), 'smartcrop=true with focus=false allows smartcrop');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['smartcrop' => true, 'cropping' => 'north']), 'explicit cropping=north still beats smartcrop=true');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['smartcrop' => true, 'cropping' => false]), 'explicit cropping=false still beats smartcrop=true');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 600, 'jpg', false, ['smartcrop' => true, 'cropExtra' => [0, 0, 100, 100]]), 'explicit cropExtra still beats smartcrop=true');
assertTrue(!SmartCropRunner::shouldSmartCrop(800, 0, 'jpg', false, ['smartcrop' => true]), 'proportional width() still skips even with smartcrop=true');

// ---------------------------------------------------------------------------
// 3. Variation suffix hashing & invalidation rules
// ---------------------------------------------------------------------------
$sDefault = SmartCropRunner::computeVariationSuffix(SmartCropRunner::ZENSALLY_DEFAULTS, 'smartcrop 0.1.0');
assertTrue(SmartCropRunner::isSmartCropSuffix($sDefault), 'default variation suffix format');
assertTrue(str_starts_with($sDefault, 'sc') && !str_starts_with($sDefault, 'sco'), 'default variation suffix uses sc prefix');

$sOverride = SmartCropRunner::computeVariationSuffix(
	array_merge(SmartCropRunner::ZENSALLY_DEFAULTS, ['cropMode' => 'maximal']),
	'smartcrop 0.1.0',
	true
);
assertTrue(SmartCropRunner::isSmartCropSuffix($sOverride), 'override variation suffix matches isSmartCropSuffix()');
assertTrue(str_starts_with($sOverride, 'sco'), 'override variation suffix uses sco prefix');
assertTrue(!SmartCropRunner::isSmartCropSuffix('custom'), 'unrelated suffix rejected by isSmartCropSuffix()');

// Changing a Maximal-only parameter while in Minimal mode MUST NOT change the Minimal suffix
$sMinMaxParam = SmartCropRunner::computeVariationSuffix(
	array_merge(SmartCropRunner::ZENSALLY_DEFAULTS, ['cropMode' => 'minimal', 'zoomPadding' => 0.9]),
	'smartcrop 0.1.0'
);
assertSame($sDefault, $sMinMaxParam, 'Maximal-only param does not invalidate Minimal suffix');

// Switching mode or changing Minimal parameter MUST change suffix
$sMax = SmartCropRunner::computeVariationSuffix(
	array_merge(SmartCropRunner::ZENSALLY_DEFAULTS, ['cropMode' => 'maximal']),
	'smartcrop 0.1.0'
);
assertTrue($sMax !== $sDefault, 'mode switch changes variation suffix');
assertSame('o' . substr($sMax, 2), substr($sOverride, 2), 'override suffix shares exact 8-hex hash with default suffix');

$sCut = SmartCropRunner::computeVariationSuffix(
	array_merge(SmartCropRunner::ZENSALLY_DEFAULTS, ['cutWeight' => 6.0]),
	'smartcrop 0.1.0'
);
assertTrue($sCut !== $sDefault, 'cutWeight change changes variation suffix');

// Upgrading binary version MUST change suffix
$sNewVer = SmartCropRunner::computeVariationSuffix(SmartCropRunner::ZENSALLY_DEFAULTS, 'smartcrop 0.2.0');
assertTrue($sNewVer !== $sDefault, 'binary version change invalidates suffix');

// ---------------------------------------------------------------------------
// 4. CLI argument building (only non-default overrides passed)
// ---------------------------------------------------------------------------
$argsDefault = SmartCropRunner::buildCropArgs('/bin/smartcrop', '/tmp/a.crop.json', 2400, 1600, 16, 9, SmartCropRunner::ZENSALLY_DEFAULTS);
assertSame(
	['/bin/smartcrop', 'crop', '/tmp/a.crop.json', '--width', '2400', '--height', '1600', '--ratio', '16:9', '--mode', 'minimal'],
	$argsDefault,
	'default solver config passes no override flags'
);

$argsCustom = SmartCropRunner::buildCropArgs(
	'/bin/smartcrop',
	'/tmp/a.crop.json',
	2400,
	1600,
	16,
	9,
	array_merge(SmartCropRunner::ZENSALLY_DEFAULTS, ['cropMode' => 'maximal', 'cutWeight' => 5.5, 'zoomPadding' => 0.25])
);
assertTrue(in_array('--cut-weight', $argsCustom, true), 'custom cutWeight passed');
assertTrue(in_array('--zoom-padding', $argsCustom, true), 'custom zoomPadding passed in maximal mode');
assertTrue(!in_array('--thirds-weight', $argsCustom, true), 'unchanged thirdsWeight omitted');

// ---------------------------------------------------------------------------
// 5. Crop rectangle validation
// ---------------------------------------------------------------------------
assertTrue(
	SmartCropRunner::validateCropRect(['x' => 120, 'y' => 45, 'width' => 960, 'height' => 540], 1200, 800, 16, 9) !== null,
	'valid 16:9 rect accepted'
);
assertSame(null, SmartCropRunner::validateCropRect(['x' => -1, 'y' => 0, 'width' => 100, 'height' => 100], 200, 200, 1, 1), 'negative x rejected');
assertSame(null, SmartCropRunner::validateCropRect(['x' => 150, 'y' => 0, 'width' => 100, 'height' => 100], 200, 200, 1, 1), 'out-of-bounds rect rejected');
assertSame(null, SmartCropRunner::validateCropRect(['x' => 0, 'y' => 0, 'width' => 100, 'height' => 200], 400, 400, 16, 9), 'wrong aspect ratio rejected');
assertSame(null, SmartCropRunner::validateCropRect(['x' => 0, 'y' => 0, 'width' => 0, 'height' => 100], 400, 400, 1, 1), 'zero width rejected');

// ---------------------------------------------------------------------------
// 5b. Bundled binary permission healing, custom path protection & symlink rejection
// ---------------------------------------------------------------------------
assertSame(0755, SmartCropRunner::computeSafeExecutableMode(0644), '0644 repairs to 0755');
assertSame(0750, SmartCropRunner::computeSafeExecutableMode(0640), '0640 repairs to 0750');
assertSame(0700, SmartCropRunner::computeSafeExecutableMode(0600), '0600 repairs to 0700');
assertSame(0755, SmartCropRunner::computeSafeExecutableMode(0666), '0666 strips world-write bit -> 0755 (never 0777)');
assertSame(0755, SmartCropRunner::computeSafeExecutableMode(null), 'null perms default to 0755');

$permTmpDir = sys_get_temp_dir() . '/imagesmartcrop_perm_test_' . getmypid();
$permBinDir = $permTmpDir . '/bin';
$permExtDir = $permTmpDir . '/external';
@mkdir($permBinDir, 0755, true);
@mkdir($permExtDir, 0755, true);

$detectedName = SmartCropRunner::detectPlatformBinaryName();
if($detectedName !== null && PHP_OS_FAMILY !== 'Windows') {
	// Case A: Bundled binary extracted as 0644 (non-executable) -> auto-repaired to 0755
	$bundledFile = $permBinDir . '/' . $detectedName;
	file_put_contents($bundledFile, "#!/bin/sh\necho 'smartcrop 0.1.0'\n");
	chmod($bundledFile, 0644);
	clearstatcache(true, $bundledFile);
	assertTrue(!is_executable($bundledFile), 'fixture bundled binary starts non-executable');

	$inspectAuto = SmartCropRunner::inspectBinary($permBinDir, '', false);
	assertTrue($inspectAuto['available'], 'bundled non-executable binary auto-healed cleanly: ' . ($inspectAuto['error'] ?? ''));
	assertSame(true, $inspectAuto['autoChmodAttempted'], 'autoChmodAttempted recorded');
	assertSame(true, $inspectAuto['autoChmodSucceeded'], 'autoChmodSucceeded recorded');
	assertSame(0755, fileperms($bundledFile) & 0777, 'bundled binary repaired to 0755 (not 0777)');

	// Case B: Restrictive 0640 bundled binary -> repaired to 0750 (preserves zero world perms)
	chmod($bundledFile, 0640);
	clearstatcache(true, $bundledFile);
	$inspectRestricted = SmartCropRunner::inspectBinary($permBinDir, '', false);
	assertTrue($inspectRestricted['available'], '0640 bundled binary auto-healed');
	assertSame(0750, fileperms($bundledFile) & 0777, '0640 bundled binary repaired to 0750');
	@unlink($bundledFile);

	// Case C: Symlink placed inside bundled bin/ -> MUST be rejected (never chmod'd or executed)
	$outsideTarget = $permExtDir . '/outside-target';
	file_put_contents($outsideTarget, "#!/bin/sh\necho 'outside'\n");
	chmod($outsideTarget, 0644);
	symlink($outsideTarget, $bundledFile);
	$inspectSymlink = SmartCropRunner::inspectBinary($permBinDir, '', false);
	assertSame(false, $inspectSymlink['available'], 'symlinked bundled binary rejected');
	assertSame(false, $inspectSymlink['autoChmodAttempted'], 'symlinked bundled binary never chmod attempted');
	assertSame(0644, fileperms($outsideTarget) & 0777, 'symlink target permissions untouched');
	@unlink($bundledFile);

	// Case D: Non-executable custom binary path -> MUST NOT be chmod'd; clear error returned
	$inspectCustom = SmartCropRunner::inspectBinary($permBinDir, $outsideTarget, false);
	assertSame(false, $inspectCustom['available'], 'non-executable custom binary rejected');
	assertSame(false, $inspectCustom['autoChmodAttempted'], 'custom binary never auto-chmodded');
	assertSame(0644, fileperms($outsideTarget) & 0777, 'custom binary permissions remain untouched');
	assertTrue(
		$inspectCustom['error'] !== null && strpos($inspectCustom['error'], 'chmod 755') !== false,
		'custom binary error includes actionable chmod 755 hint'
	);

	// Case E: Null-byte custom path rejected cleanly
	$inspectNull = SmartCropRunner::inspectBinary($permBinDir, "/tmp/bad\0path", false);
	assertSame(false, $inspectNull['available'], 'null-byte custom path rejected');

	@unlink($outsideTarget);
}
@rmdir($permBinDir);
@rmdir($permExtDir);
@rmdir($permTmpDir);

// ---------------------------------------------------------------------------
// 6. End-to-end integration test with real compiled smartcrop binary
// ---------------------------------------------------------------------------
$binaryPath = $argv[1] ?? (__DIR__ . '/../../rust/target/x86_64-unknown-linux-musl/release/smartcrop');
if(is_file($binaryPath) && is_executable($binaryPath)) {
	$tmpDir = sys_get_temp_dir() . '/imagesmartcrop_php_test_' . getmypid();
	$cacheDir = $tmpDir . '/cache';
	@mkdir($tmpDir, 0755, true);

	// Inspect binary via custom path
	$info = SmartCropRunner::inspectBinary($tmpDir, $binaryPath, true);
	assertTrue($info['available'], 'real binary available');
	assertTrue($info['version'] !== null && str_starts_with($info['version'], 'smartcrop'), 'real binary reports version');
	$binVer = (string) $info['version'];

	// Generate a test image with shell metacharacters in filename to prove zero shell interpolation!
	$imgPath = $tmpDir . '/photo $(touch pwned) 1.jpg';
	$gd = imagecreatetruecolor(640, 400);
	$sky = imagecolorallocate($gd, 130, 180, 230);
	$ground = imagecolorallocate($gd, 65, 95, 60);
	$subject = imagecolorallocate($gd, 235, 60, 45);
	imagefilledrectangle($gd, 0, 0, 639, 140, $sky);
	imagefilledrectangle($gd, 0, 141, 639, 399, $ground);
	imagefilledrectangle($gd, 420, 90, 560, 310, $subject);
	imagejpeg($gd, $imgPath, 92);
	imagedestroy($gd);

	// First crop call: cache miss -> runs analyze + crop
	$t0 = microtime(true);
	$res1 = SmartCropRunner::computeCrop(
		$binaryPath,
		$binVer,
		$imgPath,
		640,
		400,
		800,
		800,
		$cacheDir,
		1042,
		SmartCropRunner::ZENSALLY_DEFAULTS
	);
	$tAnalyzeAndCropMs = (microtime(true) - $t0) * 1000.0;

	assertTrue($res1['ok'], 'first computeCrop succeeded: ' . ($res1['error'] ?? ''));
	assertSame(false, $res1['cacheHit'], 'first call was a metadata cache miss');
	assertTrue(!file_exists($tmpDir . '/pwned') && !file_exists('pwned'), 'no shell injection executed');
	assertTrue($res1['rect'] !== null, 'first crop rect non-null');

	// Second call (different aspect 9:16 + Maximal mode): MUST reuse cached metadata!
	$t1 = microtime(true);
	$res2 = SmartCropRunner::computeCrop(
		$binaryPath,
		$binVer,
		$imgPath,
		640,
		400,
		450,
		800,
		$cacheDir,
		1042,
		array_merge(SmartCropRunner::ZENSALLY_DEFAULTS, ['cropMode' => 'maximal', 'cutWeight' => 5.0])
	);
	$tCachedCropMs = (microtime(true) - $t1) * 1000.0;

	assertTrue($res2['ok'], 'second computeCrop succeeded: ' . ($res2['error'] ?? ''));
	assertSame(true, $res2['cacheHit'], 'second call hit persistent metadata cache');

	// Verify GD cropExtra application produces exact requested output dimensions
	if($res1['rect'] !== null) {
		$r = $res1['rect'];
		$src = imagecreatefromjpeg($imgPath);
		$cropped = imagecrop($src, ['x' => $r['x'], 'y' => $r['y'], 'width' => $r['width'], 'height' => $r['height']]);
		assertTrue($cropped !== false, 'GD imagecrop applied returned rect cleanly');
		assertSame($r['width'], imagesx($cropped), 'GD cropped width matches rect');
		assertSame($r['height'], imagesy($cropped), 'GD cropped height matches rect');
		imagedestroy($cropped);
		imagedestroy($src);
	}

	// Corrupt cached metadata JSON -> MUST recover automatically by re-running analyze once
	$paths = SmartCropRunner::buildMetadataCachePaths($cacheDir, 1042, $imgPath, $binVer);
	file_put_contents($paths['path'], '{corrupted json');
	$res3 = SmartCropRunner::computeCrop(
		$binaryPath,
		$binVer,
		$imgPath,
		640,
		400,
		1600,
		900,
		$cacheDir,
		1042,
		SmartCropRunner::ZENSALLY_DEFAULTS
	);
	assertTrue($res3['ok'], 'corrupted cache recovered cleanly: ' . ($res3['error'] ?? ''));

	// Replacing original image (new mtime/size) MUST invalidate cache and delete old cache file
	$oldCacheFile = $paths['path'];
	touch($imgPath, time() + 5);
	clearstatcache(true, $imgPath);
	$res4 = SmartCropRunner::computeCrop(
		$binaryPath,
		$binVer,
		$imgPath,
		640,
		400,
		400,
		300,
		$cacheDir,
		1042,
		SmartCropRunner::ZENSALLY_DEFAULTS
	);
	assertTrue($res4['ok'], 'modified image re-analyzed cleanly');
	assertSame(false, $res4['cacheHit'], 'modified image caused cache miss');
	assertTrue(!file_exists($oldCacheFile), 'old cache file cleaned up after image replacement');

	// Cleanup lifecycle methods
	$deletedImg = SmartCropRunner::cleanupMetadataForImage($cacheDir, 1042, basename($imgPath));
	assertTrue($deletedImg >= 1, 'cleanupMetadataForImage removed cached metadata');
	SmartCropRunner::cleanupMetadataForPage($cacheDir, 1042);
	assertTrue(!is_dir($cacheDir . '/p1042'), 'cleanupMetadataForPage removed page cache dir');

	// Corrupt source image fails gracefully for native ProcessWire fallback
	$corruptImg = $tmpDir . '/broken.jpg';
	file_put_contents($corruptImg, 'definitely not a jpeg');
	$resBad = SmartCropRunner::computeCrop(
		$binaryPath,
		$binVer,
		$corruptImg,
		640,
		400,
		400,
		300,
		$cacheDir,
		1042,
		SmartCropRunner::ZENSALLY_DEFAULTS
	);
	assertSame(false, $resBad['ok'], 'corrupt image returns ok=false for fallback');

	// Warm the requested future ratios without creating actual image variants.
	$ratios = SmartCropRunner::normalizePrecomputeRatios('16:9, 1920:1080, 1:1, no, 0:1, 200:1');
	assertSame(['16:9', '1:1'], $ratios, 'ratio list validates and normalizes duplicates');
	$defaults = SmartCropRunner::ZENSALLY_DEFAULTS;
	$warm = SmartCropRunner::computeCrop($binaryPath, $binVer, $imgPath, 640, 400, 400, 300, $cacheDir, 2043, $defaults, 30, 10, $ratios);
	assertTrue($warm['ok'], 'warming preserves requested off-list crop');
	$paths = SmartCropRunner::buildMetadataCachePaths($cacheDir, 2043, $imgPath, $binVer);
	$rc = $paths['path'] . '.rects';
	$oldCache = json_decode((string) file_get_contents($rc), true);
	$savedRects = $oldCache['rects'] ?? [];
	assertSame($ratios, array_keys($savedRects), 'both configured ratios were stored');
	$expected = SmartCropRunner::computeCrop($binaryPath, $binVer, $imgPath, 640, 400, 320, 180, $cacheDir, 2043, $defaults);
	// A non-existent executable proves that the ratio hit never starts the solver.
	$hit = SmartCropRunner::computeCrop('/nonexistent/cli', $binVer, $imgPath, 640, 400, 320, 180, $cacheDir, 2043, $defaults, 30, 10, $ratios);
	assertTrue($hit['ok'] && $hit['cacheHit'], 'cached ratio avoids the CLI');
	assertSame($expected['rect'], $hit['rect'], 'cached ratio matches directly solved coordinates');
	$changed = $defaults;
	$changed['cropMode'] = 'maximal';
	assertTrue(SmartCropRunner::computeCrop($binaryPath, $binVer, $imgPath, 640, 400, 320, 180, $cacheDir, 2043, $changed, 30, 10, $ratios)['ok'], 'solver change recomputes crops');
	assertTrue(($oldCache['signature'] ?? null) !== (json_decode((string) file_get_contents($rc), true)['signature'] ?? null), 'solver change replaces the ratio cache');
	SmartCropRunner::cleanupMetadataForImage($cacheDir, 2043, basename($imgPath));
	assertTrue(!is_file($rc), 'image cleanup removes the ratio cache');
	SmartCropRunner::cleanupMetadataForPage($cacheDir, 2043);

	// Timeout enforcement check
	if(is_executable('/bin/sleep')) {
		$tStart = microtime(true);
		$timeoutRes = SmartCropRunner::runCommand(['/bin/sleep', '5'], 1);
		assertTrue($timeoutRes['timedOut'], 'proc_open enforces timeout cleanly');
		assertTrue((microtime(true) - $tStart) < 3.0, 'timed-out process terminated promptly');
	}

	// Concurrent metadata write safety (3 simultaneous workers via flock + atomic rename)
	$workerCode = 'require ' . var_export(realpath(__DIR__ . '/../../SmartCropRunner.php'), true)
		. '; $r = ProcessWire\\SmartCropRunner::ensureMetadataCache($argv[1], $argv[2], $argv[3], $argv[4], 2042); echo json_encode($r);';
	$procs = array();
	$workerPipes = array();
	for($i = 0; $i < 3; $i++) {
		$procs[$i] = proc_open(
			[PHP_BINARY, '-r', $workerCode, '--', $binaryPath, $binVer, $imgPath, $cacheDir],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$workerPipes[$i]
		);
	}
	$workerHits = 0;
	for($i = 0; $i < 3; $i++) {
		$wOut = stream_get_contents($workerPipes[$i][1]);
		fclose($workerPipes[$i][1]);
		fclose($workerPipes[$i][2]);
		$wRc = proc_close($procs[$i]);
		$wJson = json_decode((string) $wOut, true);
		assertSame(0, $wRc, "concurrent worker {$i} exited cleanly");
		assertTrue(is_array($wJson) && !empty($wJson['ok']), "concurrent worker {$i} succeeded");
		if(!empty($wJson['cacheHit'])) {
			$workerHits++;
		}
	}
	assertTrue($workerHits >= 1, 'concurrent flock prevented duplicate neural analysis');
	SmartCropRunner::cleanupMetadataForPage($cacheDir, 2042);

	// Cleanup temp dir
	@unlink($imgPath);
	@unlink($corruptImg);
	@rmdir($cacheDir);
	@rmdir($tmpDir);

	printf(
		"PHP integration timings: analyze+crop=%.1f ms, cached crop=%.1f ms\n",
		$tAnalyzeAndCropMs,
		$tCachedCropMs
	);
} else {
	echo "NOTE: Skipped live binary integration tests (binary not found at {$binaryPath}).\n";
}

echo "PHP tests finished: {$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
