<?php

use \Smarty\Smarty;

// Base path of the app from Exhaust\Support\Paths (APP_ROOT, else the parent of
// the web root, else the current directory). Define APP_ROOT in public/index.php
// and in bin/engeen so the web server and the CLI resolve the same directory.
$base_path = \Exhaust\Support\Paths::base();
$tpl_engine_conf = app()->conf->template_engine->configuration;

$smarty = new Smarty();
$smarty->cache_lifetime = 300;

$smarty->setTemplateDir([
    "{$base_path}/{$tpl_engine_conf->pathToTemplates}",
    "{$base_path}/{$tpl_engine_conf->pathToFrameworkTemplates}",
]);

$smarty->setCompileDir("{$base_path}/{$tpl_engine_conf->pathToCompilation}");
$smarty->setCacheDir("{$base_path}/{$tpl_engine_conf->pathToCache}");
return $smarty;



