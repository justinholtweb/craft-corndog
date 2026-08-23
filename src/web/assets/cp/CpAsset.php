<?php

namespace justinholtweb\corndog\web\assets\cp;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset as CraftCpAsset;

/**
 * Control panel styling and behaviour for the log, the message screen and the test form.
 *
 * No build step: one hand-written stylesheet and one classic IIFE. Editing either needs
 * `craft clear-caches/cp-resources`, or Craft keeps serving the previously published copy.
 */
class CpAsset extends AssetBundle
{
    public $sourcePath = __DIR__ . '/dist';

    public $depends = [CraftCpAsset::class];

    public $css = ['corndog-cp.css'];

    public $js = ['corndog-cp.js'];
}
