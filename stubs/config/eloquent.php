<?php

/**
 * ################################
 * Setting DB connection with illuminate
 */

use Illuminate\Database\Capsule\Manager as Capsule;

$selected = conf()->DB->use;

$capsule = new Capsule;
$capsule->addConnection([
   "driver" => conf()->DB->environment->{$selected}->driver,
   "host" => conf()->DB->environment->{$selected}->host,
   "port" => conf()->DB->environment->{$selected}->port ?? null,
   // session time zone (zone name or offset); null keeps the server's
   "timezone" => conf()->DB->environment->{$selected}->timezone ?? null,
   "database" => conf()->DB->environment->{$selected}->database,
   "username" => conf()->DB->environment->{$selected}->user,
   "password" => conf()->DB->environment->{$selected}->password,
   "charset" => conf()->DB->environment->{$selected}->charset,
   "collation" => conf()->DB->environment->{$selected}->collation,
]);
// without a dispatcher Eloquent never fires model events (creating, saving, observers), silently
$capsule->setEventDispatcher(new Illuminate\Events\Dispatcher(new Illuminate\Container\Container()));
$capsule->setAsGlobal();
$capsule->bootEloquent();