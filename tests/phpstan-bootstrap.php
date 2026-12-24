<?php

declare(strict_types=1);

// What CodeIgniter defines while it boots, for PHPStan only.
require_once __DIR__.'/../vendor/codeigniter4/framework/system/Common.php';

if (!defined('CI_DEBUG')) {
    define('CI_DEBUG', false);
}
