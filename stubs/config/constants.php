<?php

/**
 * Define here your global vars in the global scope
 *
 * define("MY_VAR", "MY VAULE");
 *
 * Paths come from Exhaust\Support\Paths (APP_ROOT, else the parent of the
 * web root, else the current directory), so they are the same from the
 * web server and from bin/engeen. Define APP_ROOT in public/index.php and
 * bin/engeen to make it explicit.
 */
define("ENGEEN_VIEWS", \Exhaust\Support\Paths::base('resources/engeen_templates'));
define("VIEWS", \Exhaust\Support\Paths::base('resources/templates'));
define("CURTAINS", \Exhaust\Support\Paths::base('resources/html_curtains'));
