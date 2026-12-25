<?php

declare(strict_types=1);

$public = dirname(__DIR__).'/public';
$path = rawurldecode(explode('?', $_SERVER['REQUEST_URI'], 2)[0]);
if (preg_match('~^/assets/(?:login\.(?:css|js)|uat\.css|workflow\.js|flatpickr-4\.6\.13(?:\.min\.(?:css|js)|-th\.js))$~D', $path)) {
    $asset = realpath($public.$path);
    if ($asset !== false && $asset === realpath($public).DIRECTORY_SEPARATOR.'assets'.DIRECTORY_SEPARATOR.basename($path) && is_file($asset)) {
        return false;
    }
}

// Public application routes occupy a single path segment (plus explicit 5-stage workflow subpaths).
$allowedMultiSegment = ['/cases/new', '/investigations/new', '/investigations/save', '/inquiries/new', '/csc/tracking', '/csc/tracking/save', '/csc/penalties'];
$isAllowedPath = in_array($path, $allowedMultiSegment, true)
    || preg_match('~^/cases/[1-9][0-9]*/delete$~D', $path) === 1
    || preg_match('~^/investigations/[1-9][0-9]*(?:/delete)?$~D', $path) === 1
    || preg_match('~^/inquiries/[1-9][0-9]*(?:/(?:view|delete))?$~D', $path) === 1
    || preg_match('~^/csc/penalties/[1-9][0-9]*/order-modal$~D', $path) === 1
    || preg_match('~^/(?:[a-z][a-z0-9_-]*(?:\.php)?)?$~D', $path) === 1;
if (!$isAllowedPath) {
    http_response_code(404);
    return true;
}

// Give Runtime the front controller as the executing script for every route.
$_SERVER['SCRIPT_FILENAME'] = $public.'/index.php';
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
require dirname(__DIR__).'/public/index.php';
