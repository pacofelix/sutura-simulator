<?php

define('WP_USE_THEMES', false);
require '/Applications/MAMP/htdocs/wordpress/wp-load.php';

$v = '/Applications/MAMP/htdocs/wordpress/wp-content/uploads/videocore/gesture-jobs/c2ddc795-c84b-437d-96b6-013a196f455c/input.mp4';
if (!is_readable($v)) {
    fwrite(STDERR, "No video\n");
    exit(1);
}

$bridge = VideoCore_Bridge::create();
$r = $bridge->gesture_cli(['info', '--input', $v], 120);
echo json_encode($r, JSON_PRETTY_PRINT) . PHP_EOL;
