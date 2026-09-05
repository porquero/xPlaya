// Entrypoint de AssetMapper (docs/13, docs/15). Importar CSS/JS desde aca
// es el patron documentado de Symfony para que se linkeen solo al
// renderizar {{ importmap('app') }} - no hace falta un <link>/<script>
// manual en el layout.
//
// Tabler (docs/15) se trae entero via `bin/console importmap:require`
// (jsDelivr, sin Node/npm - ver docs/15 §2) y se sirve auto-hospedado
// desde assets/vendor/, no desde un CDN en vivo. Su JS ya trae Bootstrap
// compilado adentro - nunca importar bootstrap aparte, se duplicaria.
import '@tabler/core/dist/css/tabler.min.css';
import '@tabler/icons-webfont/dist/tabler-icons.min.css';
import './styles/app.css';

import '@tabler/core/dist/js/tabler.min.js';

// Toggle de tema claro/oscuro (docs/16). El valor inicial ya lo aplica el
// script inline de base.html.twig (antes de que cargue este módulo, para
// evitar flash); esto sólo atiende el click y persiste el cambio.
document.addEventListener('DOMContentLoaded', function () {
    var toggle = document.getElementById('theme-toggle');
    if (!toggle) {
        return;
    }

    toggle.addEventListener('click', function () {
        var html = document.documentElement;
        var next = html.getAttribute('data-bs-theme') === 'dark' ? 'light' : 'dark';
        html.setAttribute('data-bs-theme', next);
        localStorage.setItem('xplaya-theme', next);
    });
});
