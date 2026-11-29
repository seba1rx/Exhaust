<?php

use League\Plates\Engine;

/**
 * League\Plates template engine configuration.
 *
 * Returns a configured Engine instance.
 * App templates are loaded from the primary directory; framework templates
 * are registered under the 'framework' folder namespace (e.g. 'framework::error/404').
 */
// Base path of the app from Exhaust\Support\Paths (APP_ROOT, else the parent of
// the web root, else the current directory). Define APP_ROOT in public/index.php
// and in bin/engeen so the web server and the CLI resolve the same directory.
$base_path = \Exhaust\Support\Paths::base();

$tpl_engine_conf = app()->conf->template_engine->configuration;

$engine = new Engine("{$base_path}/{$tpl_engine_conf->pathToTemplates}");
$engine->addFolder('framework', "{$base_path}/{$tpl_engine_conf->pathToFrameworkTemplates}");

return $engine;
