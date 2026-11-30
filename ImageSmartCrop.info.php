<?php namespace ProcessWire;

/**
 * Module info for ImageSmartCrop.
 *
 * @license MIT
 */

$info = array(
	'title' => 'ImageSmartCrop',
	'version' => '0.1.0',
	'summary' => 'Automatic content-aware smart cropping for ProcessWire using a local Zensally CropAnalyzerV2 CLI binary.',
	'author' => 'ImageSmartCrop Contributors',
	'href' => 'https://github.com/processwire-community/ImageSmartCrop',
	'icon' => 'crop',
	'autoload' => true,
	'singular' => true,
	'requires' => array(
		'ProcessWire>=3.0.180',
		'PHP>=8.0.0',
	),
);
