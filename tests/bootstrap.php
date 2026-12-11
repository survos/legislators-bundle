<?php

declare(strict_types=1);

// The bundle's own vendor/ when installed standalone, else mono's; MONO_AUTOLOAD points a vendor-less mono worktree
// at another checkout's. This bundle's sources are registered first either way.
$autoload = getenv('MONO_AUTOLOAD') ?: (is_file(__DIR__.'/../vendor/autoload.php') ? __DIR__.'/../vendor/autoload.php' : __DIR__.'/../../../vendor/autoload.php');
$loader = require $autoload;
$loader->addPsr4('Survos\\LegislatorsBundle\\', __DIR__.'/../src/', true);
$loader->addPsr4('Survos\\LegislatorsBundle\\Tests\\', __DIR__.'/', true);
