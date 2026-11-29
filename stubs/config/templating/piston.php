<?php

/**
 * Piston template engine configuration.
 *
 * Returns the ordered list of directories Piston will search when resolving
 * a template name. App templates are checked first; framework templates second.
 */
// Base path of the app from Exhaust\Support\Paths (APP_ROOT, else the parent of
// the web root, else the current directory). Define APP_ROOT in public/index.php
// and in bin/engeen so the web server and the CLI resolve the same directory.
$base_path = \Exhaust\Support\Paths::base();

$tpl_engine_conf = app()->conf->template_engine->configuration;

return [
    realpath("{$base_path}/{$tpl_engine_conf->pathToTemplates}"),
    realpath("{$base_path}/{$tpl_engine_conf->pathToFrameworkTemplates}"),
];
