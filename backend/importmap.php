<?php

/**
 * Returns the importmap for this application.
 *
 * - "path" is a path inside the asset mapper system. Use the
 *     "debug:asset-map" command to see the full list of paths.
 *
 * - "entrypoint" (JavaScript only) set to true for any module that will
 *     be used as an "entrypoint" (and passed to the importmap() Twig function).
 *
 * The "importmap:require" command can be used to add new entries to this file.
 */
return [
    'app' => ['path' => './assets/app.js', 'entrypoint' => true],
    'report_widget' => ['path' => './assets/report_widget.js'],
    '@tabler/core/dist/css/tabler.min.css' => ['version' => '1.4.0', 'type' => 'css'],
    '@tabler/core/dist/js/tabler.min.js' => ['version' => '1.4.0'],
    '@tabler/icons-webfont/dist/tabler-icons.min.css' => ['version' => '3.46.0', 'type' => 'css'],
    'sortablejs' => ['version' => '1.15.7'],
    'gridstack' => ['version' => '14.0.0'],
    'gridstack/dist/gridstack.min.css' => ['version' => '14.0.0', 'type' => 'css'],
    'echarts' => ['path' => './assets/echarts.esm.min.js'],
];
