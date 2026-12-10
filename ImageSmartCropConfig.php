<?php namespace ProcessWire;

require_once __DIR__ . '/SmartCropRunner.php';

/**
 * Native ProcessWire ModuleConfig for ImageSmartCrop.
 *
 * Uses standard ProcessWire Inputfields and exposes all Zensally SatCropConfig
 * solver parameters with their native defaults.
 *
 * @license MIT
 */
class ImageSmartCropConfig extends ModuleConfig {

	/**
	 * Default configuration values (using native Zensally SatCropConfig defaults).
	 */
	public function getDefaults(): array {
		return array_merge(
			array(
				'enabled' => 1,
				'precomputeRatios' => '',
				'customBinaryPath' => '',
				'analyzeTimeout' => 30,
				'cropTimeout' => 10,
				'resetDefaults' => 0,
			),
			SmartCropRunner::ZENSALLY_DEFAULTS
		);
	}

	/**
	 * Build module configuration Inputfields.
	 */
	public function getInputfields(): InputfieldWrapper {
		$inputfields = parent::getInputfields();
		$modules = $this->wire()->modules;
		$sanitizer = $this->wire()->sanitizer;

		/** @var ImageSmartCrop $module */
		$module = $modules->get('ImageSmartCrop');
		$status = $module->resolveBinary(true);

		// --- Binary Status Panel ---
		/** @var InputfieldMarkup $fStatus */
		$fStatus = $modules->get('InputfieldMarkup');
		$fStatus->name = 'binaryStatus';
		$fStatus->label = 'Binary Availability & Compatibility Status';

		$esc = static fn(string $v): string => $sanitizer->entities($v);
		$rows = array();
		$rows[] = '<tr><td><strong>Status</strong></td><td>'
			. ($status['available']
				? '<span style="color:#1b7a3d;font-weight:600;">Ready</span>'
				: '<span style="color:#b42318;font-weight:600;">Unavailable (falling back to native ProcessWire cropping)</span>')
			. '</td></tr>';
		$rows[] = '<tr><td><strong>Detected Platform</strong></td><td><code>' . $esc($status['platform']) . '</code></td></tr>';
		$rows[] = '<tr><td><strong>Expected Binary</strong></td><td><code>' . $esc($status['expectedName'] ?? 'Unsupported platform') . '</code></td></tr>';
		$rows[] = '<tr><td><strong>Resolved Path</strong></td><td><code>' . $esc($status['path'] ?? 'Not resolved') . '</code> (' . $esc($status['source']) . ')</td></tr>';
		$rows[] = '<tr><td><strong>PHP proc_open()</strong></td><td>' . ($status['procOpenAvailable'] ? 'Available' : 'Disabled') . '</td></tr>';
		if(!empty($status['autoChmodSucceeded'])) {
			$rows[] = '<tr><td><strong>Permissions</strong></td><td>Execute permission was automatically restored on the bundled binary.</td></tr>';
		}
		if($status['version'] !== null) {
			$rows[] = '<tr><td><strong>Binary Version</strong></td><td><code>' . $esc($status['version']) . '</code></td></tr>';
		}
		if($status['error'] !== null) {
			$rows[] = '<tr><td><strong>Details &amp; Resolution</strong></td><td>' . $esc($status['error']) . '</td></tr>';
		}
		$rows[] = '<tr><td><strong>Metadata Cache</strong></td><td><code>' . $esc($module->getMetadataCacheDir()) . '</code></td></tr>';

		$fStatus->value = '<table class="AdminDataList" style="width:100%"><tbody>' . implode('', $rows) . '</tbody></table>';
		$inputfields->add($fStatus);

		// --- Basic Settings ---
		/** @var InputfieldFieldset $fsBasic */
		$fsBasic = $modules->get('InputfieldFieldset');
		$fsBasic->label = 'Basic Settings';
		$fsBasic->icon = 'sliders';
		$fsBasic->description = 'Settings in site/config.php take precedence at runtime over values saved here or under Advanced Zensally Solver Settings.';

		/** @var InputfieldCheckbox $fEnabled */
		$fEnabled = $modules->get('InputfieldCheckbox');
		$fEnabled->name = 'enabled';
		$fEnabled->label = 'Enable automatic smart cropping';
		$fEnabled->description = 'Automatically compute content-aware crops when images are resized to a target aspect ratio without a manual ProcessWire focus point or explicit cropping directive.';
		$fEnabled->autocheck = 1;
		$fsBasic->add($fEnabled);

		/** @var InputfieldRadios $fMode */
		$fMode = $modules->get('InputfieldRadios');
		$fMode->name = 'cropMode';
		$fMode->label = 'Crop Mode';
		$fMode->description = 'Select the Zensally crop strategy. Both modes reuse the same cached CropAnalyzerV2 metadata.';
		$fMode->addOption('minimal', 'Minimal (Default) — Preserve as much of the frame as possible while avoiding awkward cuts.');
		$fMode->addOption('maximal', 'Maximal — Zoom tightly onto the primary subject or face with configurable padding.');
		$fMode->required = true;
		$fsBasic->add($fMode);

		/** @var InputfieldText $fRatios */
		$fRatios = $modules->get('InputfieldText');
		$fRatios->name = 'precomputeRatios';
		$fRatios->label = 'Precompute Crop Ratios';
		$fRatios->description = 'Optional: prepare crop coordinates with the first smart crop of an image. This does not create resized image files.';
		$fRatios->notes = 'Example: 16:9, 4:3, 1:1. Up to six distinct ratios. Leave empty to compute crops on demand.';
		$fsBasic->add($fRatios);

		/** @var InputfieldText $fCustomPath */
		$fCustomPath = $modules->get('InputfieldText');
		$fCustomPath->name = 'customBinaryPath';
		$fCustomPath->label = 'Custom Binary Path (Optional)';
		$fCustomPath->description = 'Leave empty to automatically detect the matching binary inside this module\'s bin/ directory. Set an absolute path to place the binary outside the public webroot.';
		$fCustomPath->notes = 'Example: /home/account/bin/smartcrop-linux-x86_64';
		$fsBasic->add($fCustomPath);

		$inputfields->add($fsBasic);

		// --- Advanced Solver Settings ---
		/** @var InputfieldFieldset $fsAdv */
		$fsAdv = $modules->get('InputfieldFieldset');
		$fsAdv->label = 'Advanced Zensally Solver Settings';
		$fsAdv->icon = 'cogs';
		$fsAdv->collapsed = Inputfield::collapsedYes;
		$fsAdv->description = 'Native Zensally SatCropConfig parameters. Defaults match Zensally\'s built-in SatCropConfig::default(). Changing these values generates new image variations while reusing existing neural analysis metadata.';

		$d = SmartCropRunner::ZENSALLY_DEFAULTS;

		/** @var InputfieldInteger $fBand */
		$fBand = $modules->get('InputfieldInteger');
		$fBand->name = 'band';
		$fBand->label = 'Border Band Width (band)';
		$fBand->description = 'Width in 64x48 analysis grid cells along each crop border evaluated for edge-cut penalties.';
		$fBand->notes = "Zensally default: {$d['band']} (range: 1–64).";
		$fBand->min = 1;
		$fBand->max = 64;
		$fBand->columnWidth = 50;
		$fsAdv->add($fBand);

		/** @var InputfieldFloat $fCut */
		$fCut = $modules->get('InputfieldFloat');
		$fCut->name = 'cutWeight';
		$fCut->label = 'Edge-Cut Penalty Weight (cut_weight)';
		$fCut->description = 'Penalty for slicing through foreground silhouettes, faces, or high-energy contours at the crop border. Higher values more aggressively avoid cutting subjects.';
		$fCut->notes = "Zensally default: {$d['cutWeight']}.";
		$fCut->min = 0;
		$fCut->precision = 3;
		$fCut->columnWidth = 50;
		$fsAdv->add($fCut);

		/** @var InputfieldFloat $fThirds */
		$fThirds = $modules->get('InputfieldFloat');
		$fThirds->name = 'thirdsWeight';
		$fThirds->label = 'Rule-of-Thirds Weight (thirds_weight)';
		$fThirds->description = 'Bonus for placing salient focal energy near the crop\'s interior rule-of-thirds intersections.';
		$fThirds->notes = "Zensally default: {$d['thirdsWeight']}.";
		$fThirds->min = 0;
		$fThirds->precision = 3;
		$fThirds->columnWidth = 50;
		$fsAdv->add($fThirds);

		/** @var InputfieldFloat $fHorizon */
		$fHorizon = $modules->get('InputfieldFloat');
		$fHorizon->name = 'horizonWeight';
		$fHorizon->label = 'Horizon Alignment Weight (horizon_weight)';
		$fHorizon->description = 'Bonus for aligning strong horizontal horizon lines near the upper or lower third lines of the crop.';
		$fHorizon->notes = "Zensally default: {$d['horizonWeight']}.";
		$fHorizon->min = 0;
		$fHorizon->precision = 3;
		$fHorizon->columnWidth = 50;
		$fsAdv->add($fHorizon);

		// Maximal-mode-only parameters (verified in Zensally sat_crop.rs).
		/** @var InputfieldFloat $fUncap */
		$fUncap = $modules->get('InputfieldFloat');
		$fUncap->name = 'uncapturedWeight';
		$fUncap->label = 'Uncaptured Subject Penalty (uncaptured_weight)';
		$fUncap->description = 'Maximal mode only. Penalty for leaving primary subject energy outside the zoomed crop.';
		$fUncap->notes = "Zensally default: {$d['uncapturedWeight']}.";
		$fUncap->min = 0;
		$fUncap->precision = 3;
		$fUncap->columnWidth = 50;
		$fUncap->showIf = 'cropMode=maximal';
		$fsAdv->add($fUncap);

		/** @var InputfieldFloat $fArea */
		$fArea = $modules->get('InputfieldFloat');
		$fArea->name = 'areaWeight';
		$fArea->label = 'Crop Area Penalty (area_weight)';
		$fArea->description = 'Maximal mode only. Penalty proportional to crop area fraction; higher values encourage tighter zoom.';
		$fArea->notes = "Zensally default: {$d['areaWeight']}.";
		$fArea->min = 0;
		$fArea->precision = 3;
		$fArea->columnWidth = 50;
		$fArea->showIf = 'cropMode=maximal';
		$fsAdv->add($fArea);

		/** @var InputfieldFloat $fPadding */
		$fPadding = $modules->get('InputfieldFloat');
		$fPadding->name = 'zoomPadding';
		$fPadding->label = 'Subject Zoom Padding (zoom_padding)';
		$fPadding->description = 'Maximal mode only. Breathing room added around the detected subject as a fraction of subject size.';
		$fPadding->notes = "Zensally default: {$d['zoomPadding']} (range: 0.0–10.0).";
		$fPadding->min = 0;
		$fPadding->max = 10;
		$fPadding->precision = 3;
		$fPadding->columnWidth = 50;
		$fPadding->showIf = 'cropMode=maximal';
		$fsAdv->add($fPadding);

		/** @var InputfieldFloat $fMinFloor */
		$fMinFloor = $modules->get('InputfieldFloat');
		$fMinFloor->name = 'minScaleFloor';
		$fMinFloor->label = 'Minimum Scale Floor (min_scale_floor)';
		$fMinFloor->description = 'Maximal mode only. Lower bound on zoomed crop size as a fraction of the largest possible aspect fit.';
		$fMinFloor->notes = "Zensally default: {$d['minScaleFloor']} (range: 0.01–1.0).";
		$fMinFloor->min = 0.01;
		$fMinFloor->max = 1.0;
		$fMinFloor->precision = 3;
		$fMinFloor->columnWidth = 50;
		$fMinFloor->showIf = 'cropMode=maximal';
		$fsAdv->add($fMinFloor);

		/** @var InputfieldInteger $fAnalyzeTimeout */
		$fAnalyzeTimeout = $modules->get('InputfieldInteger');
		$fAnalyzeTimeout->name = 'analyzeTimeout';
		$fAnalyzeTimeout->label = 'Analysis Timeout (seconds)';
		$fAnalyzeTimeout->description = 'Maximum execution time allowed for initial CropAnalyzerV2 image analysis.';
		$fAnalyzeTimeout->min = 5;
		$fAnalyzeTimeout->max = 120;
		$fAnalyzeTimeout->columnWidth = 50;
		$fsAdv->add($fAnalyzeTimeout);

		/** @var InputfieldInteger $fCropTimeout */
		$fCropTimeout = $modules->get('InputfieldInteger');
		$fCropTimeout->name = 'cropTimeout';
		$fCropTimeout->label = 'Crop Solver Timeout (seconds)';
		$fCropTimeout->description = 'Maximum execution time allowed for solving a crop from cached metadata.';
		$fCropTimeout->min = 2;
		$fCropTimeout->max = 60;
		$fCropTimeout->columnWidth = 50;
		$fsAdv->add($fCropTimeout);

		/** @var InputfieldCheckbox $fReset */
		$fReset = $modules->get('InputfieldCheckbox');
		$fReset->name = 'resetDefaults';
		$fReset->label = 'Reset crop mode and all solver parameters to native Zensally defaults';
		$fReset->description = 'Check this box and click Submit to restore Zensally\'s native SatCropConfig::default() values in the database. Settings in site/config.php still take precedence.';
		$fReset->autocheck = 1;
		$fsAdv->add($fReset);

		$inputfields->add($fsAdv);

		return $inputfields;
	}
}
