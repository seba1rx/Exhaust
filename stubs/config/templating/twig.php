<?php

// Base path of the app from Exhaust\Support\Paths (APP_ROOT, else the parent of
// the web root, else the current directory). Define APP_ROOT in public/index.php
// and in bin/engeen so the web server and the CLI resolve the same directory.
$base_path = \Exhaust\Support\Paths::base();
$tpl_engine_conf = app()->conf->template_engine->configuration;
$templatesBaseDir = [
    "{$base_path}/{$tpl_engine_conf->pathToTemplates}",
    "{$base_path}/{$tpl_engine_conf->pathToFrameworkTemplates}",
];
$compilationDir = "{$base_path}/{$tpl_engine_conf->pathToCompilation}";

$loader = new \Twig\Loader\FilesystemLoader($templatesBaseDir);
$twig = new \Twig\Environment($loader, [
    'cache' => $compilationDir,
    // 'cache' => false, // disable the cache
    'debug' => $tpl_engine_conf->options->debug,
    'strict_variables' => $tpl_engine_conf->options->strict_variables,
]);
$twig->addGlobal(name: 'DEBUG_FRONTEND', value: DEBUG_FRONTEND);

return $twig;