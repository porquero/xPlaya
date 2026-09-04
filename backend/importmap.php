<?php

/**
 * Importmap de esta instancia (docs/13, AssetMapper). Un solo entrypoint,
 * a proposito: no hay interactividad de cliente todavia (login/logout son
 * formularios puros) - cuando haga falta JS real, entra en assets/app.js
 * o en una entrada nueva aca.
 */
return [
    'app' => [
        'path' => './assets/app.js',
        'entrypoint' => true,
    ],
];
