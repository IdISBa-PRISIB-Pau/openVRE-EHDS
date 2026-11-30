<?php

// Cron entry point: expire permits past their end date and remove the dataset links from the projects.
//   php scripts/ehds_expire.php        (e.g. hourly, inside the front_end container)

require_once __DIR__ . "/../vendor/autoload.php";
require_once __DIR__ . "/../config/globals.inc.php";
foreach (glob(__DIR__ . "/../public/phplib/*.php") as $lib) {
    require_once $lib;
}

$_SESSION = [];
echo ehdsExpirePermits() . " permit(s) expired\n";
