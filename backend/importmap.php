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
    'automation_diagram' => ['path' => './assets/automation_diagram.js'],
    '@tabler/core/dist/css/tabler.min.css' => ['version' => '1.4.0', 'type' => 'css'],
    '@tabler/core/dist/js/tabler.min.js' => ['version' => '1.4.0'],
    '@tabler/icons-webfont/dist/tabler-icons.min.css' => ['version' => '3.46.0', 'type' => 'css'],
    'sortablejs' => ['version' => '1.15.7'],
    'gridstack' => ['version' => '14.0.0'],
    'gridstack/dist/gridstack.min.css' => ['version' => '14.0.0', 'type' => 'css'],
    'echarts' => ['path' => './assets/echarts.esm.min.js'],
    'bpmn-js/lib/NavigatedViewer' => ['version' => '18.33.1'],
    'bpmn-auto-layout' => ['version' => '1.3.0'],
    'inherits-browser' => ['version' => '0.1.0'],
    'min-dash' => ['version' => '5.1.0'],
    'diagram-js/lib/draw/BaseRenderer' => ['version' => '15.30.1'],
    'diagram-js/lib/util/ModelUtil' => ['version' => '15.30.1'],
    'diagram-js/lib/util/Elements' => ['version' => '15.30.1'],
    'diagram-js/lib/util/RenderUtil' => ['version' => '15.30.1'],
    'min-dom' => ['version' => '5.3.0'],
    'tiny-svg' => ['version' => '4.1.4'],
    'diagram-js/lib/util/SvgTransformUtil' => ['version' => '15.30.1'],
    'ids' => ['version' => '3.0.2'],
    'diagram-js/lib/util/Text' => ['version' => '15.30.1'],
    'diagram-js/lib/i18n/translate' => ['version' => '15.30.1'],
    'diagram-js/lib/layout/LayoutUtil' => ['version' => '15.30.1'],
    'diagram-js/lib/features/overlays' => ['version' => '15.30.1'],
    'diagram-js/lib/features/change-support' => ['version' => '15.30.1'],
    'diagram-js/lib/features/root-elements' => ['version' => '15.30.1'],
    'diagram-js/lib/util/EscapeUtil' => ['version' => '15.30.1'],
    'diagram-js/lib/command/CommandInterceptor' => ['version' => '15.30.1'],
    'diagram-js/lib/features/selection' => ['version' => '15.30.1'],
    'diagram-js' => ['version' => '15.30.1'],
    'bpmn-moddle' => ['version' => '10.3.1'],
    'diagram-js/lib/features/keep-selection-visible' => ['version' => '15.30.1'],
    'diagram-js/lib/navigation/keyboard-move' => ['version' => '15.30.1'],
    'diagram-js/lib/navigation/movecanvas' => ['version' => '15.30.1'],
    'diagram-js/lib/navigation/zoomscroll' => ['version' => '15.30.1'],
    'domify' => ['version' => '3.0.0'],
    'path-intersection' => ['version' => '4.2.1'],
    'didi' => ['version' => '12.0.0'],
    'object-refs' => ['version' => '0.4.0'],
    'moddle' => ['version' => '8.2.1'],
    'moddle-xml' => ['version' => '12.3.1'],
    'saxen' => ['version' => '11.2.0'],
    'bpmn-js/dist/assets/diagram-js.css' => ['version' => '18.33.1', 'type' => 'css'],
    'bpmn-js/dist/assets/bpmn-js.css' => ['version' => '18.33.1', 'type' => 'css'],
    'bpmn-js/dist/assets/bpmn-font/css/bpmn-embedded.css' => ['version' => '18.33.1', 'type' => 'css'],
];
