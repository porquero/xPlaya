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

// Arrastrar y soltar del menu de navegacion (docs/28,
// admin/menu/list.html.twig) - trae su propio paquete via
// `bin/console importmap:require sortablejs` (jsDelivr, sin Node/npm,
// mismo mecanismo que Tabler - ver docs/15 §2), auto-hospedado desde
// assets/vendor/ igual que el resto.
import Sortable from 'sortablejs';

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

// Picker de registros relacionados (docs/21, docs/25, docs/26) - un solo
// buscador para dos modos, montado sobre EntityPickerSearchController (GET
// /entities/{type}/picker?q=...):
//
//   - Modo single (data-single-for + data-single-display en el input de
//     búsqueda, ver entity/_form_fields.html.twig): click en un resultado
//     lo marca como selección pendiente (fila resaltada, botón
//     "Relacionar" del modal-footer habilitado) - recién al apretar
//     "Relacionar" se fija el id en el input oculto del campo BelongsTo,
//     se muestra la etiqueta y se cierra el modal. "Cancelar" cierra sin
//     aplicar nada (docs/26 - antes el click mismo cerraba el modal, sin
//     forma de arrepentirse ni de seguir mirando resultados).
//   - Modo multi (data-multi-chips, ver entity/detail.html.twig): click en
//     un resultado agrega un "chip" (input oculto name="ids[]" + label +
//     botón de quitar) al contenedor indicado, sin cerrar el modal - así
//     se arman varias relaciones HasMany antes de enviar el form de
//     "Relacionar" una sola vez.
//
// El modo multi además manda data-exclude-related-to-type/-id (docs/25) -
// la entidad/id desde la que se abrió el modal, para que el servidor deje
// afuera los registros que ya apuntan para acá (los que la tabla de arriba
// ya lista) en vez de volver a ofrecerlos - y, si el switch "Solo
// disponibles" (.relation-picker-only-unassigned, activado por defecto)
// está tildado, onlyUnassigned=1 además de eso: deja afuera lo que ya
// pertenece a CUALQUIER otro registro de la misma relación, para no
// reasignarlo sin querer (docs/26).
//
// El cierre del modal en ambos modos lo hace siempre data-bs-dismiss
// (Cancelar en los dos; Relacionar en modo single) - se probó llamar a
// Modal.getOrCreateInstance().hide() a mano desde el propio click de
// "Relacionar" y no cerraba de forma confiable (Bootstrap tira un warning
// de foco/aria-hidden y a veces se queda abierto), así que ese método
// quedó afuera (docs/26).
document.addEventListener('DOMContentLoaded', function () {
    var searchInputs = document.querySelectorAll('.relation-picker-search');
    if (searchInputs.length === 0) {
        return;
    }

    searchInputs.forEach(function (input) {
        var resultsEl = input.parentElement ? input.parentElement.querySelector('.relation-picker-results') : null;
        if (!resultsEl) {
            return;
        }

        var modal = input.closest('.modal');
        var confirmBtn = modal ? modal.querySelector('.relation-picker-confirm') : null;
        var onlyUnassignedCheckbox = modal ? modal.querySelector('.relation-picker-only-unassigned') : null;

        var timer = null;
        input.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(function () {
                runSearch(input, resultsEl, input.value);
            }, 250);
        });

        if (onlyUnassignedCheckbox) {
            onlyUnassignedCheckbox.addEventListener('change', function () {
                runSearch(input, resultsEl, input.value);
            });
        }

        // El modal se puede volver a abrir muchas veces en una misma
        // página - cada apertura arranca de cero (búsqueda vacía, que
        // searchLabel() ya degrada a "listar sin filtrar", y ninguna
        // selección pendiente del modo single) en vez de arrastrar el
        // término/resultados/selección de la vez anterior.
        if (modal) {
            modal.addEventListener('shown.bs.modal', function () {
                input.value = '';
                if (confirmBtn) {
                    delete confirmBtn.dataset.pendingId;
                    delete confirmBtn.dataset.pendingLabel;
                    confirmBtn.disabled = true;
                }
                input.focus();
                runSearch(input, resultsEl, '');
            });
        }

        if (confirmBtn) {
            // docs/26 (corrección): el cierre lo hace el propio
            // data-bs-dismiss="modal" del botón (ver el comentario en
            // _form_fields.html.twig) - éste sólo aplica la selección
            // pendiente, en el mismo click, antes de que el data-api de
            // Bootstrap oculte el modal.
            confirmBtn.addEventListener('click', function () {
                if (confirmBtn.dataset.pendingId === undefined) {
                    return;
                }
                setSingleValue(input.getAttribute('data-single-for'), input.getAttribute('data-single-display'), {
                    id: confirmBtn.dataset.pendingId,
                    label: confirmBtn.dataset.pendingLabel,
                });
            });
        }
    });

    // Botón "quitar" de un campo de selección único (ver el botón
    // relation-clear en entity/_form_fields.html.twig) - vacía el input
    // oculto y el texto mostrado, sin abrir ningún modal.
    document.querySelectorAll('.relation-clear').forEach(function (button) {
        button.addEventListener('click', function () {
            var field = document.getElementById(button.getAttribute('data-clear-for'));
            var display = document.getElementById(button.getAttribute('data-clear-display'));
            if (field) {
                field.value = '';
            }
            if (display) {
                display.value = '';
            }
        });
    });

    function runSearch(input, resultsEl, term) {
        var entity = input.getAttribute('data-target-entity');
        if (!entity) {
            return;
        }

        var url = '/entities/' + encodeURIComponent(entity) + '/picker?q=' + encodeURIComponent(term);

        // docs/25: el modal multi ("Seleccionar registros relacionados")
        // lleva estos dos data-* para que el servidor deje afuera lo que la
        // tabla de arriba ya lista - el picker single (BelongsTo) no los
        // tiene, y no manda nada de más.
        var excludeType = input.getAttribute('data-exclude-related-to-type');
        var excludeId = input.getAttribute('data-exclude-related-to-id');
        if (excludeType && excludeId) {
            url += '&excludeRelatedToType=' + encodeURIComponent(excludeType) + '&excludeRelatedToId=' + encodeURIComponent(excludeId);
        }

        // docs/26: "Solo disponibles" - se relee al momento de buscar (en
        // vez de guardarse en una variable) porque el usuario lo puede
        // destildar sin cerrar el modal.
        var modal = input.closest('.modal');
        var onlyUnassignedCheckbox = modal ? modal.querySelector('.relation-picker-only-unassigned') : null;
        if (onlyUnassignedCheckbox) {
            url += '&onlyUnassigned=' + (onlyUnassignedCheckbox.checked ? '1' : '0');
        }

        fetch(url, {
            headers: { Accept: 'application/json' },
        })
            .then(function (response) {
                return response.json();
            })
            .then(function (payload) {
                renderResults(input, resultsEl, (payload && payload.data) || []);
            })
            .catch(function () {
                resultsEl.innerHTML = '';
                var error = document.createElement('div');
                error.className = 'list-group-item text-danger';
                error.textContent = 'Error al buscar.';
                resultsEl.appendChild(error);
            });
    }

    function renderResults(input, resultsEl, items) {
        resultsEl.innerHTML = '';

        // docs/26 (segunda vuelta): en modo single, el valor ya elegido
        // para este campo (lo que ya se ve en el input de sólo lectura de
        // al lado, o lo último que se confirmó en esta misma apertura del
        // modal) no vuelve a aparecer en la lista - volver a elegir lo
        // mismo no tiene sentido y confundía a Cristian ("¿por qué me
        // vuelve a mostrar el padre que ya tiene?"). A diferencia de "Solo
        // disponibles" (modo multi), esto no necesita un switch: nunca hay
        // un motivo legítimo para querer ver la selección actual entre los
        // resultados de una búsqueda de OTRO valor.
        var singleFor = input.getAttribute('data-single-for');
        if (singleFor) {
            var currentField = document.getElementById(singleFor);
            var currentValue = currentField ? currentField.value : '';
            if (currentValue) {
                items = items.filter(function (item) {
                    return item.id !== currentValue;
                });
            }
        }

        if (items.length === 0) {
            var empty = document.createElement('div');
            empty.className = 'list-group-item text-muted';
            empty.textContent = 'Sin resultados.';
            resultsEl.appendChild(empty);
            return;
        }

        var chipsId = input.getAttribute('data-multi-chips');

        items.forEach(function (item) {
            var row = document.createElement('button');
            row.type = 'button';
            row.className = 'list-group-item list-group-item-action';
            row.textContent = item.label;

            if (singleFor) {
                // docs/26: ya no se aplica ni se cierra al toque - sólo
                // queda "pendiente" hasta que el usuario confirme con el
                // botón "Relacionar" del modal-footer (o se arrepienta con
                // "Cancelar").
                row.addEventListener('click', function () {
                    var modal = input.closest('.modal');
                    var confirmBtn = modal ? modal.querySelector('.relation-picker-confirm') : null;

                    resultsEl.querySelectorAll('.list-group-item-action').forEach(function (el) {
                        el.classList.remove('active');
                    });
                    row.classList.add('active');

                    if (confirmBtn) {
                        confirmBtn.dataset.pendingId = item.id;
                        confirmBtn.dataset.pendingLabel = item.label;
                        confirmBtn.disabled = false;
                    }
                });
            } else if (chipsId) {
                if (chipHeldFor(chipsId, item.id)) {
                    row.disabled = true;
                    row.classList.add('disabled');
                }

                row.addEventListener('click', function () {
                    addChip(chipsId, item);
                    row.disabled = true;
                    row.classList.add('disabled');
                });
            }

            resultsEl.appendChild(row);
        });
    }

    function setSingleValue(fieldId, displayId, item) {
        var field = document.getElementById(fieldId);
        var display = document.getElementById(displayId);
        if (field) {
            field.value = item.id;
        }
        if (display) {
            display.value = item.label;
        }
    }

    function chipHeldFor(chipsId, itemId) {
        var container = document.getElementById(chipsId);
        return !!(container && container.querySelector('input[type=hidden][data-chip-id="' + cssEscapeAttr(itemId) + '"]'));
    }

    function addChip(chipsId, item) {
        var container = document.getElementById(chipsId);
        if (!container || chipHeldFor(chipsId, item.id)) {
            return;
        }

        var chip = document.createElement('span');
        chip.className = 'badge bg-blue-lt d-inline-flex align-items-center gap-1 p-2';

        var label = document.createElement('span');
        label.textContent = item.label;
        chip.appendChild(label);

        var hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'ids[]';
        hidden.value = item.id;
        hidden.setAttribute('data-chip-id', item.id);
        chip.appendChild(hidden);

        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'btn-close';
        remove.style.fontSize = '0.55rem';
        remove.setAttribute('aria-label', 'Quitar');
        remove.addEventListener('click', function () {
            chip.remove();
        });
        chip.appendChild(remove);

        container.appendChild(chip);
    }

    // Los atributos [data-x="..."] no toleran comillas dobles sin escapar
    // - los ids que genera IdGeneratorInterface nunca las llevan, pero
    // esto evita romper el selector si alguna vez cambia esa suposición.
    function cssEscapeAttr(value) {
        return String(value).replace(/"/g, '\\"');
    }
});

// Diagrama vivo de "Nueva relación" (docs/24; ampliado tras el reporte
// Hijo/Padre - ver docs/24 actualizado): el icono central, las etiquetas de
// belongsToName/hasManyName y el resumen final se recalculan en vivo. La
// razon de fondo: belongsToName vive fisicamente del lado "muchos" pero debe
// nombrar a quien apunta (el lado "uno"), y hasManyName vive del lado "uno"
// pero nombra la coleccion de registros del lado "muchos" - ese cruce es
// justo lo que invita a nombrar el campo al reves de lo que corresponde, asi
// que en vez de depender de texto de ayuda generico, anotamos cada etiqueta
// con el nombre real de la entidad que le corresponde y mostramos un resumen
// en lenguaje llano de que campo se va a crear y hacia donde apunta.
document.addEventListener('DOMContentLoaded', function () {
    var form = document.querySelector('form[data-entity]');
    var direction = document.getElementById('relation-direction');
    var icon = document.getElementById('relation-type-icon');
    var otherEntity = document.getElementById('relation-otherEntity');
    var belongsToName = document.getElementById('relation-belongsToName');
    var hasManyName = document.getElementById('relation-hasManyName');
    var fkColumn = document.getElementById('relation-fkColumn');
    var preview = document.getElementById('relation-preview');
    if (!form || !direction || !icon || !otherEntity) {
        return;
    }

    var currentEntity = form.dataset.entity;

    var ICONS = {
        manyToOne: 'ti-arrows-join',
        oneToMany: 'ti-arrows-split',
        '': 'ti-help-circle',
    };

    var belongsOwnerLabel = document.getElementById('relation-belongsToName-owner');
    var belongsTargetLabel = document.getElementById('relation-belongsToName-target');
    var hasManyOwnerLabel = document.getElementById('relation-hasManyName-owner');
    var hasManyTargetLabel = document.getElementById('relation-hasManyName-target');

    // Traduce la seleccion (relativa a "esta entidad") al mismo par
    // (many, one) que arma SchemaAddRelationPageController al procesar el
    // envio - ver docs/20 SS1: direction=manyToOne implica que "esta entidad"
    // es el lado "muchos"; direction=oneToMany, lo contrario.
    function sides() {
        var other = otherEntity.value || 'la entidad relacionada';
        if (direction.value === 'oneToMany') {
            return { many: other, one: currentEntity };
        }
        return { many: currentEntity, one: other };
    }

    function update() {
        icon.className = 'ti ' + (ICONS[direction.value] || ICONS['']) + ' fs-2';

        var s = sides();
        if (belongsOwnerLabel) { belongsOwnerLabel.textContent = s.many; }
        if (belongsTargetLabel) { belongsTargetLabel.textContent = s.one; }
        if (hasManyOwnerLabel) { hasManyOwnerLabel.textContent = s.one; }
        if (hasManyTargetLabel) { hasManyTargetLabel.textContent = s.many; }

        if (!preview) {
            return;
        }
        if (!direction.value || !otherEntity.value || !belongsToName.value || !hasManyName.value || !fkColumn.value) {
            preview.textContent = 'Completa el formulario para ver un resumen de la relación.';
            return;
        }
        preview.innerHTML = '<strong>' + s.many + '</strong> tendrá un campo <code>' + belongsToName.value + 'Id</code> ' +
            '(columna <code>' + fkColumn.value + '</code>) que apunta a <strong>' + s.one + '</strong>. ' +
            'Desde <strong>' + s.one + '</strong> vas a poder listar sus <code>' + hasManyName.value + '</code> ' +
            '(los ' + s.many + ' relacionados).';
    }

    [direction, otherEntity, belongsToName, hasManyName, fkColumn].forEach(function (el) {
        if (el) {
            el.addEventListener('input', update);
            el.addEventListener('change', update);
        }
    });

    update();
});

// Arrastrar y soltar del menu de navegacion (docs/28): una instancia de
// Sortable por cada [data-menu-sortable] - la de nivel superior y una por
// cada grupo. Nunca comparten "group" de SortableJS a proposito: eso es lo
// que impide soltar un item adentro de la lista equivocada (ver el
// docblock de MenuGatewayInterface::reorder() - un grupo se reordena
// entero entre el resto de nivel superior, pero sus items de adentro solo
// se reordenan entre si). handle: '.menu-drag-handle' evita que arrastrar
// la fila de un grupo confunda a SortableJS con su propia lista anidada de
// hijos - cada fila tiene su propio icono de agarre, nunca comparten uno.
document.addEventListener('DOMContentLoaded', function () {
    var lists = document.querySelectorAll('[data-menu-sortable]');
    if (lists.length === 0) {
        return;
    }

    var csrfInput = document.getElementById('menu-admin-csrf');
    var csrfToken = csrfInput ? csrfInput.value : '';

    lists.forEach(function (list) {
        new Sortable(list, {
            handle: '.menu-drag-handle',
            animation: 150,
            onEnd: function () {
                var parentId = list.getAttribute('data-parent-id') || null;
                var orderedIds = Array.prototype.map.call(
                    list.querySelectorAll(':scope > li[data-id]'),
                    function (li) { return li.getAttribute('data-id'); }
                );

                fetch('/admin/menu/reorder', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ parentId: parentId, orderedIds: orderedIds, _csrf_token: csrfToken }),
                }).then(function (response) {
                    if (!response.ok) {
                        // El DOM ya cambio de orden (SortableJS lo hace
                        // antes de este callback) pero el servidor lo
                        // rechazo - recargar es mas simple y confiable que
                        // deshacer el drag a mano.
                        window.location.reload();
                    }
                }).catch(function () {
                    window.location.reload();
                });
            },
        });
    });
});
