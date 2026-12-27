// Entrypoint de AssetMapper. Importar CSS/JS desde aca
// es el patron documentado de Symfony para que se linkeen solo al
// renderizar {{ importmap('app') }} - no hace falta un <link>/<script>
// manual en el layout.
//
// Tabler se trae entero via `bin/console importmap:require`
// (jsDelivr, sin Node/npm) y se sirve auto-hospedado
// desde assets/vendor/, no desde un CDN en vivo. Su JS ya trae Bootstrap
// compilado adentro - nunca importar bootstrap aparte, se duplicaria.
import '@tabler/core/dist/css/tabler.min.css';
import '@tabler/icons-webfont/dist/tabler-icons.min.css';
import './styles/app.css';

// El bundle de Tabler no deja `bootstrap` como global: se importan las clases que se usan a mano.
import { Popover } from '@tabler/core/dist/js/tabler.min.js';

// Arrastrar y soltar del menu de navegacion (admin/menu/list.html.twig) -
// trae su propio paquete via `bin/console importmap:require sortablejs`
// (jsDelivr, sin Node/npm, mismo mecanismo que Tabler), auto-hospedado
// desde assets/vendor/ igual que el resto.
import Sortable from 'sortablejs';

// Editor de layout de detalle/formulario
// (admin/schema/entity_layout_detail.html.twig) - arrastrar Y redimensionar
// celdas en una grilla de 12 columnas es lo que SortableJS no resuelve
// (solo reordena listas); GridStack.js sí, con el mismo mecanismo de
// instalacion que el resto (`bin/console importmap:require gridstack` +
// `.../gridstack.min.css`, jsDelivr, auto-hospedado).
import { GridStack } from 'gridstack';
import 'gridstack/dist/gridstack.min.css';

// Toggle de tema claro/oscuro. El valor inicial ya lo aplica el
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

// Picker de registros relacionados - un solo
// buscador para dos modos, montado sobre EntityPickerSearchController (GET
// /entities/{type}/picker?q=...):
//
//   - Modo single (data-single-for + data-single-display en el input de
//     búsqueda, ver entity/_form_fields.html.twig): click en un resultado
//     lo marca como selección pendiente (fila resaltada, botón
//     "Relacionar" del modal-footer habilitado) - recién al apretar
//     "Relacionar" se fija el id en el input oculto del campo BelongsTo,
//     se muestra la etiqueta y se cierra el modal. "Cancelar" cierra sin
//     aplicar nada - antes el click mismo cerraba el modal, sin
//     forma de arrepentirse ni de seguir mirando resultados.
//   - Modo multi (data-multi-chips, ver entity/detail.html.twig): click en
//     un resultado agrega un "chip" (input oculto name="ids[]" + label +
//     botón de quitar) al contenedor indicado, sin cerrar el modal - así
//     se arman varias relaciones HasMany antes de enviar el form de
//     "Relacionar" una sola vez.
//
// El modo multi además manda data-exclude-related-to-type/-id -
// la entidad/id desde la que se abrió el modal, para que el servidor deje
// afuera los registros que ya apuntan para acá (los que la tabla de arriba
// ya lista) en vez de volver a ofrecerlos - y, si el switch "Solo
// disponibles" (.relation-picker-only-unassigned, activado por defecto)
// está tildado, onlyUnassigned=1 además de eso: deja afuera lo que ya
// pertenece a CUALQUIER otro registro de la misma relación, para no
// reasignarlo sin querer.
//
// El cierre del modal en ambos modos lo hace siempre data-bs-dismiss
// (Cancelar en los dos; Relacionar en modo single) - se probó llamar a
// Modal.getOrCreateInstance().hide() a mano desde el propio click de
// "Relacionar" y no cerraba de forma confiable (Bootstrap tira un warning
// de foco/aria-hidden y a veces se queda abierto), así que ese método
// quedó afuera.
//
// Pedido de Cristian: la fila de cada resultado (mientras se busca, en
// renderResults() mas abajo) muestra las mismas columnas configuradas en
// layout/small-list de esa entidad (item.columns, EntityMeta::
// $smallListFields, B041) - antes era una sola etiqueta
// (Layout::listFields[0]). item.label sigue existiendo tal cual y sigue
// siendo lo unico que se usa DESPUES de confirmar una seleccion (el input
// de solo lectura en modo single, el texto de un chip en modo multi) -
// eso nunca cambio, solo la fila de la lista de resultados en si.
//
// Pedido de Cristian: "Agrega los labels de los campos como cabecera" -
// una fila fija (.relation-picker-header, creada aca mismo, no en los
// cuatro .html.twig - un solo lugar para las cuatro instancias) arriba de
// .relation-picker-results, con las etiquetas de esas mismas columnas
// (payload.columnLabels, ver EntityPickerSearchController - resueltas UNA
// vez por respuesta, no por fila). Vive AFUERA de resultsEl a proposito:
// renderResults() le hace innerHTML = '' en cada busqueda (ver mas abajo),
// asi que una cabecera adentro parpadearia/desapareceria con cada tecla.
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

        // Cabecera fija de columnas (ver el comentario grande de arriba) -
        // se crea una sola vez aca, oculta hasta que la primera respuesta
        // traiga columnLabels (runSearch() mas abajo la puebla/oculta).
        var headerEl = document.createElement('div');
        headerEl.className = 'relation-picker-header px-3 py-1 mb-1 text-muted text-uppercase small border-bottom';
        headerEl.style.display = 'none';
        resultsEl.parentNode.insertBefore(headerEl, resultsEl);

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
        } else {
            // B023: un picker de este mismo componente que NO vive dentro
            // de un modal (hoy solo "Equipos" en el formulario de edición
            // de User, entity/_user_extra_fields.html.twig - cualquier uso
            // futuro fuera de un modal comparte el mismo arreglo) nunca
            // tenía el equivalente de shown.bs.modal de arriba: el único
            // listener era 'input', así que hacía falta escribir algo
            // para ver CUALQUIER resultado - clickear/enfocar el campo
            // vacío no mostraba nada. Se lista una sola vez (`once`), al
            // primer foco, sin filtro - repetirlo en cada re-foco
            // posterior sería un fetch de más sin ganancia, ya que el
            // listener 'input' de arriba ya mantiene los resultados al
            // día mientras el usuario escribe.
            input.addEventListener('focus', function () {
                runSearch(input, resultsEl, input.value);
            }, { once: true });
        }

        if (confirmBtn) {
            // El cierre lo hace el propio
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
                field.dispatchEvent(new Event('change', { bubbles: true }));
            }
            if (display) {
                display.value = '';
            }
        });
    });

    // Quitar un "chip" ya elegido - por delegación en el contenedor, para
    // que funcione igual con los chips que agrega addChip() en vivo Y con
    // los que ya vienen renderizados por el servidor (ver el modal "Cambiar
    // equipos" en entity/detail.html.twig, que precarga los equipos
    // actuales del registro como chips removibles desde el arranque, sin
    // haber pasado nunca por addChip()).
    document.querySelectorAll('.relation-selected-chips').forEach(function (container) {
        container.addEventListener('click', function (event) {
            var button = event.target.closest('.btn-close');
            if (button && container.contains(button)) {
                button.closest('.badge').remove();
            }
        });
    });

    // B037: el iframe del modal "Nuevo {hijo}" (entity/detail.html.twig)
    // no trae "src" en el markup - se carga recien al ABRIR el modal
    // (shown.bs.modal) y se descarga a "about:blank" al CERRARLO
    // (hidden.bs.modal), mismo "cada apertura arranca de cero" que ya
    // aplica al resto de los pickers de este archivo (ver el comentario
    // grande mas arriba sobre shown.bs.modal). Sin esto, el formulario de
    // alta se cargaria una vez por cada seccion de registros relacionados
    // que la pagina tenga, en cuanto el detalle termina de renderizar -
    // nunca al abrir el modal - y un alta a medio llenar seguiria ahi la
    // proxima vez que el actor abriera el mismo modal sin haber guardado.
    document.querySelectorAll('.create-child-frame').forEach(function (iframe) {
        var modal = iframe.closest('.modal');
        if (!modal) {
            return;
        }

        modal.addEventListener('shown.bs.modal', function () {
            iframe.src = iframe.getAttribute('data-src');
        });
        modal.addEventListener('hidden.bs.modal', function () {
            iframe.src = 'about:blank';
        });
    });

    // "Crear nuevo" en el modal de un registro foráneo: alterna entre la
    // búsqueda y un iframe con el alta de la entidad destino. Al guardar, la
    // página embebida avisa por postMessage (ver
    // entity/_embedded_picker_success.html.twig) y el registro creado queda
    // seleccionado en el campo.
    document.querySelectorAll('.picker-create-toggle').forEach(function (toggle) {
        var modal = toggle.closest('.modal');
        if (!modal) {
            return;
        }

        var searchPane = modal.querySelector('.picker-search-pane');
        var createPane = modal.querySelector('.picker-create-pane');
        var frame = modal.querySelector('.picker-create-frame');
        var confirmBtn = modal.querySelector('.relation-picker-confirm');

        function showCreate(on) {
            searchPane.classList.toggle('d-none', on);
            createPane.classList.toggle('d-none', !on);
            toggle.classList.toggle('d-none', on);
            if (confirmBtn) {
                confirmBtn.classList.toggle('d-none', on);
            }
            // Más ancho al crear, para que el formulario respete su layout compacto en vez de apilar los campos.
            var dialog = modal.querySelector('.modal-dialog');
            if (dialog) { dialog.classList.toggle('xp-modal-wide', on); }
            frame.src = on ? frame.getAttribute('data-src') : 'about:blank';
        }

        toggle.addEventListener('click', function () {
            showCreate(true);
        });
        modal.addEventListener('hidden.bs.modal', function () {
            showCreate(false);
        });

        window.addEventListener('message', function (event) {
            if (event.origin !== window.location.origin || event.source !== frame.contentWindow || !event.data) {
                return;
            }

            if (event.data.type === 'xplaya-picker-cancel') {
                showCreate(false);
            } else if (event.data.type === 'xplaya-picker-created') {
                var searchInput = searchPane.querySelector('.relation-picker-search');
                setSingleValue(searchInput.getAttribute('data-single-for'), searchInput.getAttribute('data-single-display'), {
                    id: event.data.id,
                    label: event.data.label,
                });
                closePickerModal(modal);
            }
        });
    });

    // Cierra un modal de selección con el mismo mecanismo declarativo que
    // "Cancelar" (data-bs-dismiss): Modal.hide() a mano no cerraba de forma
    // confiable desde un click propio o un postMessage.
    function closePickerModal(modal) {
        var dismiss = modal ? modal.querySelector('[data-bs-dismiss="modal"].btn:not(.relation-picker-confirm)') : null;
        if (dismiss) {
            dismiss.click();
        }
    }

    function runSearch(input, resultsEl, term) {
        var entity = input.getAttribute('data-target-entity');
        if (!entity) {
            return;
        }

        // Loader pedido por Cristian, verbatim: "Agregar un loader en los
        // modals que se usan para seleccionar registros foraneos o
        // relacionados" - runSearch() es el UNICO punto de entrada de la
        // busqueda para los cuatro ejemplos que dio (el modal multi
        // "Seleccionar registros relacionados", #teams-modal, #assign-modal
        // y el picker BelongsTo de _form_fields.html.twig): los cuatro
        // comparten .relation-picker-search/.relation-picker-results, asi
        // que un solo cambio aca cubre los cuatro. Se pinta ANTES del
        // fetch, no despues - la fila de "Buscando..." reemplaza cualquier
        // resultado previo (o el "Sin resultados."/error de la busqueda
        // anterior) apenas arranca esta, y renderResults()/el .catch() de
        // mas abajo la reemplazan a su vez apenas la respuesta llega, con
        // el mismo resultsEl.innerHTML = '' que ya tenian los dos.
        resultsEl.innerHTML = '';
        var loading = document.createElement('div');
        loading.className = 'list-group-item text-muted';
        loading.innerHTML = '<span class="spinner-border spinner-border-sm me-2" role="status" aria-hidden="true"></span>Buscando…';
        resultsEl.appendChild(loading);

        var url = '/entities/' + encodeURIComponent(entity) + '/picker?q=' + encodeURIComponent(term);

        // El modal multi ("Seleccionar registros relacionados")
        // lleva estos dos data-* para que el servidor deje afuera lo que la
        // tabla de arriba ya lista - el picker single (BelongsTo) no los
        // tiene, y no manda nada de más.
        var excludeType = input.getAttribute('data-exclude-related-to-type');
        var excludeId = input.getAttribute('data-exclude-related-to-id');
        if (excludeType && excludeId) {
            url += '&excludeRelatedToType=' + encodeURIComponent(excludeType) + '&excludeRelatedToId=' + encodeURIComponent(excludeId);
        }

        // Relación desde la que se elige: el servidor aplica la regla de
        // selección de esa relación (si la tiene) a lo que ofrece.
        var forEntity = input.getAttribute('data-for-entity');
        var forRelation = input.getAttribute('data-for-relation');
        if (forEntity && forRelation) {
            url += '&forEntity=' + encodeURIComponent(forEntity) + '&forRelation=' + encodeURIComponent(forRelation);
        }

        // "Solo disponibles" - se relee al momento de buscar (en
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
                var columnWidths = (payload && payload.columnWidths) || [];
                renderHeader(resultsEl.previousElementSibling, (payload && payload.columnLabels) || [], columnWidths);
                renderResults(input, resultsEl, (payload && payload.data) || [], columnWidths);
            })
            .catch(function () {
                renderHeader(resultsEl.previousElementSibling, [], []);
                resultsEl.innerHTML = '';
                var error = document.createElement('div');
                error.className = 'list-group-item text-danger';
                error.textContent = 'Error al buscar.';
                resultsEl.appendChild(error);
            });
    }

    // Puebla (o esconde, sin columnLabels - respuesta vieja en cache, o
    // una entidad sin ninguna columna configurable, mismo caso que ya
    // degrada item.columns a [item.label] en renderResults()) la cabecera
    // fija de columnas. Aparte de runSearch()/renderResults() a proposito:
    // columnLabels llega una vez por respuesta, no por fila, y no depende
    // de si hubo resultados o no - el rotulo de las columnas es util
    // incluso con la busqueda en curso o sin coincidencias.
    //
    // Pedido de Cristian, con capturas: columnas iguales ("como grilla")
    // NO alcanzaba - ni siquiera ya siendo CSS grid, la cabecera y los
    // datos seguian sin relacion visible entre si. Resuelto como el
    // sugirio, estilo EspoCRM: ancho explicito por columna en % o px,
    // configurable en layout/list y layout/small-list
    // (EntityPickerSearchController manda columnWidths, un valor por
    // columna en el mismo orden que columnLabels/item.columns, null para
    // la que no tiene ancho guardado). gridTemplateColumnsFor() arma UN
    // string de grid-template-columns mezclando anchos explicitos con
    // 'minmax(0, 1fr)' para las que no tienen - compartido por la
    // cabecera y cada fila de renderResults(), para que las columnas CON
    // ancho quedaran exactamente iguales entre las dos (con solo 1fr
    // parejo, en teoria ya deberian haber coincidido - un ancho
    // explicito saca esa alineacion de la cuenta del navegador).
    function gridTemplateColumnsFor(widths, count) {
        var tracks = [];
        for (var i = 0; i < count; i++) {
            var width = widths && widths[i];
            tracks.push(width ? width : 'minmax(0, 1fr)');
        }
        return tracks.join(' ');
    }

    function renderHeader(headerEl, columnLabels, columnWidths) {
        if (!headerEl) {
            return;
        }

        headerEl.innerHTML = '';

        if (!columnLabels || columnLabels.length === 0) {
            headerEl.style.display = 'none';
            return;
        }

        headerEl.style.display = 'grid';
        headerEl.style.gridTemplateColumns = gridTemplateColumnsFor(columnWidths, columnLabels.length);
        headerEl.style.columnGap = '0.75rem';

        columnLabels.forEach(function (text, idx) {
            var cell = document.createElement('span');
            cell.className = idx === 0 ? '' : 'text-secondary';
            cell.style.overflow = 'hidden';
            cell.style.textOverflow = 'ellipsis';
            cell.style.whiteSpace = 'nowrap';
            cell.title = text;
            cell.textContent = text;
            headerEl.appendChild(cell);
        });
    }

    function renderResults(input, resultsEl, items, columnWidths) {
        resultsEl.innerHTML = '';

        // En modo single, el valor ya elegido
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

            // Pedido de Cristian: el resultado de la busqueda usa las
            // mismas columnas configuradas en layout/small-list de la
            // entidad (item.columns, ver EntityPickerSearchController),
            // no solo la etiqueta unica de antes - item.label sigue
            // existiendo tal cual y sigue siendo lo unico que se guarda/
            // muestra despues de CONFIRMAR una seleccion (el input de solo
            // lectura, un chip) - eso nunca cambio, solo la fila del
            // resultado mientras se busca. Si el servidor no manda
            // columns (respuesta vieja en cache, o una entidad sin
            // ninguna columna configurable), se cae a mostrar item.label
            // solo, para no dejar la fila en blanco.
            var cells = (item.columns && item.columns.length > 0) ? item.columns : [item.label];

            // Mismo grid-template-columns que renderHeader() (ver el
            // comentario sobre .relation-picker-header mas arriba) -
            // incluyendo los mismos anchos explicitos por columna
            // (columnWidths), para que cada columna quede alineada bajo
            // su etiqueta.
            row.style.display = 'grid';
            row.style.gridTemplateColumns = gridTemplateColumnsFor(columnWidths, cells.length);
            row.style.columnGap = '0.75rem';
            row.style.alignItems = 'center';

            cells.forEach(function (cellText, idx) {
                var cell = document.createElement('span');
                cell.className = idx === 0 ? 'fw-medium' : 'text-secondary small';
                cell.style.overflow = 'hidden';
                cell.style.textOverflow = 'ellipsis';
                cell.style.whiteSpace = 'nowrap';
                cell.title = cellText || '';
                cell.textContent = cellText || '\u2014';
                row.appendChild(cell);
            });

            if (singleFor && input.hasAttribute('data-single-immediate')) {
                // Variante sin paso de "confirmar" (ver el modal de "Cambiar
                // usuario asignado" en entity/detail.html.twig): ese modal
                // ya es en sí mismo la confirmación - "Guardar" es el único
                // botón que persiste algo - así que clickear un resultado
                // escribe el valor al toque, sin el estado "pendiente" que sí
                // necesita el picker de _form_fields.html.twig (ese vive
                // dentro del form grande de edición completo).
                row.addEventListener('click', function () {
                    setSingleValue(singleFor, input.getAttribute('data-single-display'), {
                        id: item.id,
                        label: item.label,
                    });
                    runSearch(input, resultsEl, input.value);
                });
            } else if (singleFor) {
                // Ya no se aplica ni se cierra al toque - sólo
                // queda "pendiente" hasta que el usuario confirme con el
                // botón "Relacionar" del modal-footer (o se arrepienta con
                // "Cancelar").
                // Menos clics: elegir un resultado lo aplica y cierra el modal
                // al toque (el botón "Seleccionar" queda como respaldo).
                row.addEventListener('click', function () {
                    var modal = input.closest('.modal');
                    setSingleValue(singleFor, input.getAttribute('data-single-display'), {
                        id: item.id,
                        label: item.label,
                    });
                    closePickerModal(modal);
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
            field.dispatchEvent(new Event('change', { bubbles: true }));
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
        // Un contenedor puede pedir otro nombre de campo (el formulario de
        // usuario envía _teamIds[] y _roleIds[]); sin él, 'ids[]' de siempre.
        hidden.name = container.getAttribute('data-chip-name') || 'ids[]';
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

// Diagrama vivo de "Nueva relación" (corregido tras un reporte real de
// etiquetas cruzadas Hijo/Padre): el icono central, las etiquetas de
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
    var viaTable = document.getElementById('relation-viaTable');
    var preview = document.getElementById('relation-preview');
    if (!form || !direction || !icon || !otherEntity) {
        return;
    }

    // data-entity-label es la etiqueta administrable de esta entidad; el
    // diagrama y el resumen en lenguaje llano la usan en vez del nombre
    // técnico, igual que el resto de la pantalla - el <select> de la
    // entidad relacionada aporta lo mismo por su lado leyendo el texto de
    // la opción elegida en vez de su value.
    var currentEntity = form.dataset.entityLabel || form.dataset.entity;

    var ICONS = {
        manyToOne: 'ti-arrows-join',
        oneToMany: 'ti-arrows-split',
        manyToMany: 'ti-arrows-exchange',
        oneToOneAsMany: 'ti-arrow-narrow-right',
        oneToOneAsOne: 'ti-arrow-narrow-left',
        '': 'ti-help-circle',
    };

    var belongsPrefix = document.getElementById('relation-belongsToName-prefix');
    var belongsOwnerLabel = document.getElementById('relation-belongsToName-owner');
    var belongsSuffix = document.getElementById('relation-belongsToName-suffix');
    var belongsTargetLabel = document.getElementById('relation-belongsToName-target');
    var hasManyPrefix = document.getElementById('relation-hasManyName-prefix');
    var hasManyOwnerLabel = document.getElementById('relation-hasManyName-owner');
    var hasManySuffix = document.getElementById('relation-hasManyName-suffix');
    var hasManySuffixPre = document.getElementById('relation-hasManyName-suffix-pre');
    var hasManySuffixPost = document.getElementById('relation-hasManyName-suffix-post');
    var hasManyTargetLabel = document.getElementById('relation-hasManyName-target');
    var fkColumnGroup = document.getElementById('relation-fkColumn-group');
    var viaTableGroup = document.getElementById('relation-viaTable-group');

    // Traduce la seleccion (relativa a "esta entidad") al mismo par
    // (many, one) que arma SchemaAddRelationPageController al procesar el
    // envio: direction=manyToOne implica que "esta entidad"
    // es el lado "muchos"; direction=oneToMany, lo contrario. Para
    // manyToMany no hay lado "muchos"/"uno" real - many/one acá son solo
    // "esta entidad"/"la otra", en el mismo orden que el controlador
    // manda a createManyToManyRelation(entityA=esta entidad, entityB=la otra).
    // B005: oneToOneAsMany/oneToOneAsOne son el mismo par many/one que
    // manyToOne/oneToMany - "muchos" acá solo significa "quien tiene la
    // columna FK", nunca que admita mas de un registro (ver
    // RelationGatewayInterface::insertOneToOne()).
    function sides() {
        var selected = otherEntity.options[otherEntity.selectedIndex];
        var other = (selected && selected.value ? selected.text : '') || 'la entidad relacionada';
        if (direction.value === 'oneToMany' || direction.value === 'oneToOneAsOne') {
            return { many: other, one: currentEntity };
        }
        return { many: currentEntity, one: other };
    }

    function update() {
        icon.className = 'ti ' + (ICONS[direction.value] || ICONS['']) + ' fs-2';

        var s = sides();
        var isManyToMany = direction.value === 'manyToMany';
        var isOneToOne = direction.value === 'oneToOneAsMany' || direction.value === 'oneToOneAsOne';

        if (fkColumnGroup) { fkColumnGroup.classList.toggle('d-none', isManyToMany); }
        if (viaTableGroup) { viaTableGroup.classList.toggle('d-none', !isManyToMany); }
        if (fkColumn) { fkColumn.required = !isManyToMany; }
        if (viaTable) { viaTable.required = isManyToMany; }

        // manyToMany no tiene "campo que apunta a"/"colección que agrupa" -
        // solo "nombre de la relación en cada lado", así que el sufijo
        // FK-específico ("apunta a X" / "agrupa los Y relacionados") se
        // oculta entero en vez de mostrar un texto que no aplica. Uno a
        // uno SÍ tiene columna FK (igual que manyToOne/oneToMany), pero el
        // lado recíproco es un campo singular, no una colección - el
        // sufijo cambia de texto ("agrupa los ... relacionados" ->
        // "identifica el/la ... relacionado") en vez de ocultarse.
        if (belongsPrefix) { belongsPrefix.textContent = isManyToMany ? 'Nombre de la relación en' : 'Nombre del campo en'; }
        if (belongsSuffix) { belongsSuffix.classList.toggle('d-none', isManyToMany); }
        if (belongsOwnerLabel) { belongsOwnerLabel.textContent = s.many; }
        if (belongsTargetLabel) { belongsTargetLabel.textContent = s.one; }
        if (hasManyPrefix) { hasManyPrefix.textContent = isManyToMany ? 'Nombre de la relación en' : (isOneToOne ? 'Nombre del campo en' : 'Nombre de la colección en'); }
        if (hasManySuffix) { hasManySuffix.classList.toggle('d-none', isManyToMany); }
        if (hasManySuffixPre) { hasManySuffixPre.textContent = isOneToOne ? ', identifica el/la' : ', agrupa los'; }
        if (hasManySuffixPost) { hasManySuffixPost.textContent = isOneToOne ? ' relacionado' : ' relacionados'; }
        if (hasManyOwnerLabel) { hasManyOwnerLabel.textContent = s.one; }
        if (hasManyTargetLabel) { hasManyTargetLabel.textContent = s.many; }

        if (!preview) {
            return;
        }

        if (isManyToMany) {
            if (!otherEntity.value || !belongsToName.value || !hasManyName.value || !viaTable.value) {
                preview.textContent = 'Completa el formulario para ver un resumen de la relación.';
                return;
            }
            preview.innerHTML = 'Se va a crear una tabla puente nueva <code>' + viaTable.value + '</code>. ' +
                'Desde <strong>' + s.many + '</strong> vas a poder listar sus <code>' + belongsToName.value + '</code> ' +
                '(los ' + s.one + ' relacionados), y desde <strong>' + s.one + '</strong> sus <code>' + hasManyName.value + '</code> ' +
                '(los ' + s.many + ' relacionados).';
            return;
        }

        if (!direction.value || !otherEntity.value || !belongsToName.value || !hasManyName.value || !fkColumn.value) {
            preview.textContent = 'Completa el formulario para ver un resumen de la relación.';
            return;
        }

        if (isOneToOne) {
            preview.innerHTML = '<strong>' + s.many + '</strong> tendrá un campo <code>' + belongsToName.value + 'Id</code> ' +
                '(columna <code>' + fkColumn.value + '</code>, con una restricción UNIQUE) que apunta a <strong>' + s.one + '</strong>. ' +
                'Desde <strong>' + s.one + '</strong> vas a poder ver su <code>' + hasManyName.value + '</code> ' +
                '(el ' + s.many + ' relacionado, como mucho uno).';
            return;
        }

        preview.innerHTML = '<strong>' + s.many + '</strong> tendrá un campo <code>' + belongsToName.value + 'Id</code> ' +
            '(columna <code>' + fkColumn.value + '</code>) que apunta a <strong>' + s.one + '</strong>. ' +
            'Desde <strong>' + s.one + '</strong> vas a poder listar sus <code>' + hasManyName.value + '</code> ' +
            '(los ' + s.many + ' relacionados).';
    }

    [direction, otherEntity, belongsToName, hasManyName, fkColumn, viaTable].forEach(function (el) {
        if (el) {
            el.addEventListener('input', update);
            el.addEventListener('change', update);
        }
    });

    update();
});

// Arrastrar y soltar del menu de navegacion: una instancia de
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

// Editor de layout de detalle/formulario
// (admin/schema/entity_layout_detail.html.twig) - GridStack sobre una grilla de
// 12 columnas mapea 1 a 1 con Access\Meta\DetailLayout: cada celda es un
// widget con (x, y, w) - "y" es el índice de fila, "x" la posición
// horizontal, "w" el ancho en doceavos. Guardar vuelve a leer ESE estado
// (nunca el JSON inicial) para no depender de que ninguna otra parte del
// DOM haya quedado sincronizada con GridStack.
document.addEventListener('DOMContentLoaded', function () {
    var gridEl = document.getElementById('entity-layout-grid');
    var root = document.getElementById('layout-editor-root');
    if (!gridEl || !root) {
        return;
    }

    var itemsDataEl = document.getElementById('layout-initial-items');
    var initialItems = itemsDataEl ? JSON.parse(itemsDataEl.textContent) : [];
    var csrfInput = document.getElementById('layout-editor-csrf');
    var csrfToken = csrfInput ? csrfInput.value : '';
    var saveUrl = root.getAttribute('data-save-url');
    var backUrl = root.getAttribute('data-back-url');
    var feedback = document.getElementById('layout-save-feedback');
    var availableFieldsList = document.getElementById('layout-available-fields');
    var availableFieldsFilter = document.getElementById('layout-available-fields-filter');
    var availableFieldsEmpty = document.getElementById('layout-available-fields-empty');

    // Compartido por el filtro de "Campos disponibles" y por el campo que
    // vuelve a esa lista al sacarlo de la grilla (este último tiene que
    // respetar un filtro ya tipeado, si no reaparecería igual aunque no
    // matchee - ver ambos usos más abajo).
    function normalize(text) {
        return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    }

    function matchesAvailableFieldsFilter(item) {
        if (!availableFieldsFilter) {
            return true;
        }
        var term = normalize(availableFieldsFilter.value.trim());
        if (term === '') {
            return true;
        }
        var haystack = normalize(
            (item.getAttribute('data-field-label') || '') + ' ' + (item.getAttribute('data-field-name') || '')
        );

        return haystack.indexOf(term) !== -1;
    }

    // Campos de monto con selector de moneda: su casilla "Selector de moneda"
    // decide si el selector se muestra pegado al monto.
    var currencyFieldNames = [];
    var currencyLabel = 'Selector de moneda';
    try {
        currencyFieldNames = JSON.parse(root.getAttribute('data-currency-fields') || '[]');
    } catch (e) {
        currencyFieldNames = [];
    }
    if (root.getAttribute('data-currency-label')) {
        currencyLabel = root.getAttribute('data-currency-label');
    }

    var labelLeftTitle = root.getAttribute('data-label-left') || 'Etiqueta a la izquierda';

    // Opciones por celda como íconos conmutables (activo = resaltado); el
    // borde grueso de la celda indica la posición de la etiqueta.
    function widgetContentHtml(cellType, label, fieldName, showCurrency, labelLeft) {
        var isSeparator = cellType === 'separator';
        var isField = !isSeparator && cellType !== 'report';
        var text = isSeparator ? 'Separador' : label;
        var currencyToggle = (isField && fieldName && currencyFieldNames.indexOf(fieldName) !== -1)
            ? '<button type="button" class="layout-opt layout-grid-item-currency' + (showCurrency === false ? '' : ' active') + '" title="' + currencyLabel + '"><i class="ti ti-coin"></i></button>'
            : '';
        var leftToggle = isField
            ? '<button type="button" class="layout-opt layout-grid-item-labelleft' + (labelLeft ? ' active' : '') + '" title="' + labelLeftTitle + '"><i class="ti ti-layout-sidebar"></i></button>'
            : '';

        return (
            '<div class="layout-grid-item-content' + (isSeparator ? ' layout-grid-item-separator' : '') + (isField && labelLeft ? ' label-left' : '') + '">'
            + '<span class="layout-grid-item-label">' + (isSeparator ? '<i class="ti ti-separator-horizontal"></i> ' : (cellType === 'report' ? '<i class="ti ti-chart-bar"></i> ' : '')) + text + '</span>'
            + '<span class="layout-grid-item-opts">' + leftToggle + currencyToggle + '</span>'
            + '<button type="button" class="btn btn-icon btn-sm layout-grid-item-remove" title="Quitar"><i class="ti ti-x"></i></button>'
            + '</div>'
        );
    }

    document.addEventListener('click', function (e) {
        var opt = e.target.closest('#layout-grid .layout-opt, .grid-stack .layout-opt');
        if (!opt) { return; }
        opt.classList.toggle('active');
        if (opt.classList.contains('layout-grid-item-labelleft')) {
            opt.closest('.layout-grid-item-content').classList.toggle('label-left', opt.classList.contains('active'));
        }
    });

    // Agrega un widget Y le marca (data-cell-type/data-field-name) qué es -
    // GridStack no guarda eso por su cuenta, y save() (más abajo) necesita
    // leerlo de vuelta del DOM, no solo x/y/w.
    function addLayoutWidget(grid, position, cellType, fieldName, label, showCurrency, labelLeft) {
        var el = grid.addWidget(Object.assign({}, position, {
            h: 1,
            content: widgetContentHtml(cellType, label, fieldName, showCurrency, labelLeft),
        }));
        el.setAttribute('data-cell-type', cellType);
        if (fieldName) {
            el.setAttribute('data-field-name', fieldName);
        }

        return el;
    }

    // Desde GridStack 9, `content` ya no se inyecta como HTML por defecto -
    // se trata como texto plano (proteccion XSS de la libreria), a menos que
    // se habilite explicitamente este callback. widgetContentHtml() de acá
    // arriba es HTML propio (nombre/etiqueta + boton "Quitar"), nunca datos
    // sin confiar, así que confiamos en el.innerHTML sin escapar de vuelta.
    GridStack.renderCB = function (el, w) {
        el.innerHTML = w.content;
    };

    var grid = GridStack.init({
        column: 12,
        cellHeight: 70,
        // `float: true` - sin esto GridStack aplica gravedad: empuja cada
        // celda hacia arriba para ocupar cualquier hueco horizontal libre en
        // la fila de encima, así que un campo nunca puede quedar solo en su
        // propia fila mientras haya lugar arriba (reportado en vivo:
        // angostar un campo y soltar otro debajo lo pegaba junto al primero
        // en vez de dejarlo en una fila propia). Con gravedad apagada cada
        // celda se queda exactamente donde el usuario la soltó o
        // redimensionó - fila vacía de por medio incluida.
        float: true,
        margin: 4,
        // Bug real (reportado en vivo): `acceptWidgets: true` le dice a
        // GridStack que solo acepte un drop externo cuyo elemento arrastrado
        // matchee el selector ".grid-stack-item" (su propio default cuando
        // el valor es `true`, no una lista blanca abierta) - las filas de
        // "Campos disponibles" son ".layout-available-field" comunes, nunca
        // ".grid-stack-item" (esa clase la agrega GridStack recién a las
        // celdas que YA están adentro de la grilla), así que la condición
        // interna de aceptación nunca daba true y el drop se descartaba en
        // silencio, sin error en consola. El selector tiene que ser el
        // MISMO que el que ya recibe GridStack.setupDragIn() más abajo.
        acceptWidgets: '.layout-available-field',
    }, gridEl);

    initialItems.forEach(function (item) {
        addLayoutWidget(
            grid,
            { x: item.x, y: item.y, w: item.w },
            item.type,
            item.name,
            item.label,
            item.showCurrency,
            item.labelLeft,
        );
    });

    // Quitar un campo/separador de la grilla.
    gridEl.addEventListener('click', function (event) {
        var button = event.target.closest('.layout-grid-item-remove');
        if (!button) {
            return;
        }
        var widgetEl = button.closest('.grid-stack-item');
        if (!widgetEl) {
            return;
        }

        // Un campo que se saca de la grilla vuelve a la lista de
        // "disponibles" - si no, quedaría irrecuperable sin recargar la
        // página.
        var fieldName = widgetEl.getAttribute('data-field-name');
        var fieldLabel = widgetEl.querySelector('.layout-grid-item-label');
        if (fieldName && availableFieldsList) {
            var restoredLabel = fieldLabel ? fieldLabel.textContent.trim() : fieldName;
            var restored = document.createElement('div');
            // Mismo markup que entity_layout_detail.html.twig arma en el
            // servidor para cada fila inicial - si difieren, un campo
            // restaurado pierde el botón "+" (o el filtro de abajo, que
            // busca por estos mismos atributos) hasta recargar la página.
            restored.className = 'list-group-item layout-available-field d-flex align-items-center gap-2';
            restored.setAttribute('data-field-name', fieldName);
            restored.setAttribute('data-field-label', restoredLabel);
            // Un informe vuelve a la lista como informe, no como campo.
            if (widgetEl.getAttribute('data-cell-type') === 'report') {
                restored.setAttribute('data-cell-type', 'report');
            }
            var restoredTitle = restoredLabel + ' (' + fieldName + ')';
            restored.innerHTML = '<i class="ti ti-grip-vertical text-secondary"></i>'
                // Misma clase que entity_layout_detail.html.twig arma en el
                // servidor (min-width:0 + ellipsis, ver app.css) - si
                // difieren, un campo restaurado vuelve a desbordar la fila
                // y a correr el botón "+" de nuevo, el bug que esto arregló.
                + '<span class="layout-available-field-label" title="' + restoredTitle + '">' + restoredLabel + ' <code class="text-secondary ms-1">' + fieldName + '</code></span>'
                + '<button type="button" class="btn btn-icon btn-sm layout-available-field-add" title="Agregar a la grilla"><i class="ti ti-plus"></i></button>';
            restored.classList.toggle('d-none', !matchesAvailableFieldsFilter(restored));
            availableFieldsList.appendChild(restored);
            if (availableFieldsEmpty && matchesAvailableFieldsFilter(restored)) {
                availableFieldsEmpty.classList.add('d-none');
            }
        }

        grid.removeWidget(widgetEl);
    });

    // Agrega un campo "disponible" a la grilla y lo saca de esa lista - lo
    // comparten el drop de GridStack y el botón "+" de abajo (pedido de
    // Cristian: con muchos campos, arrastrar uno que quedó lejos de la
    // grilla - la lista de "disponibles" no tiene techo de altura propio,
    // así que crece con la página entera - no siempre se puede "alcanzar"
    // arrastrando. El botón resuelve el caso sin arrastre; el filtro de
    // abajo lo complementa acortando la lista visible).
    function placeAvailableField(fieldName, fieldLabel, position, cellType) {
        addLayoutWidget(grid, position, cellType || 'field', fieldName, fieldLabel);

        var sourceListItem = availableFieldsList
            ? availableFieldsList.querySelector('.layout-available-field[data-field-name="' + fieldName + '"]')
            : null;
        if (sourceListItem) {
            sourceListItem.remove();
        }
    }

    // Un campo de un registro relacionado (ruta "relacion.campo"), elegido en
    // el selector encadenado: no está en "Campos disponibles", se agrega
    // directo a la grilla como fila nueva. Evita repetir una ruta ya puesta.
    window.xpAddLayoutField = function (path, pathLabel) {
        var already = gridEl.querySelector('.grid-stack-item[data-field-name="' + path + '"]');
        if (already) {
            return;
        }
        addLayoutWidget(grid, { x: 0, y: grid.getRow(), w: 6 }, 'field', path, pathLabel);
    };

    // Arrastrar un campo "disponible" hacia la grilla.
    GridStack.setupDragIn('.layout-available-field', { appendTo: 'body', helper: 'clone' });
    grid.on('dropped', function (event, previousWidget, newWidget) {
        var sourceEl = newWidget.el;
        var fieldName = sourceEl.getAttribute('data-field-name');
        var fieldLabel = sourceEl.getAttribute('data-field-label');
        var droppedType = sourceEl.getAttribute('data-cell-type') || 'field';
        if (!fieldName) {
            return;
        }

        // El elemento que soltó GridStack es el clon arrastrado desde la
        // lista de disponibles, sin el contenido de celda real todavía -
        // se reemplaza por un widget propio.
        grid.removeWidget(sourceEl, true);
        placeAvailableField(fieldName, fieldLabel, { x: newWidget.x, y: newWidget.y, w: newWidget.w || 6 }, droppedType);
    });

    // Agregar un campo "disponible" con un click, sin arrastrar - mismo
    // resultado que soltarlo en la grilla, como fila nueva de ancho 6 al
    // final (float: true ya deja cada celda donde cae, así que esto nunca
    // reacomoda nada existente). El usuario lo reordena/redimensiona
    // después arrastrando DENTRO de la grilla, un trayecto corto que nunca
    // tiene el problema de "no llegar" que sí tiene la lista larga de
    // disponibles.
    if (availableFieldsList) {
        availableFieldsList.addEventListener('click', function (event) {
            var button = event.target.closest('.layout-available-field-add');
            if (!button) {
                return;
            }
            var item = button.closest('.layout-available-field');
            if (!item) {
                return;
            }
            var fieldName = item.getAttribute('data-field-name');
            var fieldLabel = item.getAttribute('data-field-label');
            if (!fieldName) {
                return;
            }

            placeAvailableField(fieldName, fieldLabel, { x: 0, y: grid.getRow(), w: 6 }, item.getAttribute('data-cell-type') || 'field');
        });
    }

    // Filtro de "Campos disponibles" - mismo problema de arriba, otro
    // ángulo: con muchos campos, acortar la lista visible (por etiqueta O
    // por nombre lógico) deja a mano, sin scroll, el que se busca. Nunca
    // toca la grilla ni el estado de GridStack, solo esconde/muestra filas
    // de la lista de origen. Sin stripAccents compartido con el autocompletado
    // de field_new.html.twig a propósito (ese vive en su propio closure,
    // sin nada exportado) - mismo criterio de duplicación que ya rige en
    // los controladores de este proyecto.
    if (availableFieldsFilter && availableFieldsList) {
        availableFieldsFilter.addEventListener('input', function () {
            var visibleCount = 0;

            Array.prototype.forEach.call(
                availableFieldsList.querySelectorAll('.layout-available-field'),
                function (item) {
                    var matches = matchesAvailableFieldsFilter(item);
                    item.classList.toggle('d-none', !matches);
                    if (matches) {
                        visibleCount += 1;
                    }
                }
            );

            if (availableFieldsEmpty) {
                availableFieldsEmpty.classList.toggle('d-none', visibleCount !== 0);
            }
        });
    }

    var addSeparatorButton = document.getElementById('layout-add-separator');
    if (addSeparatorButton) {
        addSeparatorButton.addEventListener('click', function () {
            addLayoutWidget(grid, { x: 0, y: grid.getRow(), w: 12 }, 'separator', null, null);
        });
    }

    var saveButton = document.getElementById('layout-save-button');
    if (saveButton) {
        saveButton.addEventListener('click', function () {
            var items = Array.prototype.map.call(gridEl.querySelectorAll('.grid-stack-item'), function (el) {
                var node = el.gridstackNode || {};
                var cellType = el.getAttribute('data-cell-type') || 'field';

                var currencyBox = el.querySelector('.layout-grid-item-currency');
                var leftBox = el.querySelector('.layout-grid-item-labelleft');
                var cell = cellType === 'separator'
                    ? { type: 'separator', width: node.w || 12 }
                    : { type: cellType === 'report' ? 'report' : 'field', name: el.getAttribute('data-field-name'), width: node.w || 12 };
                if (currencyBox && !currencyBox.classList.contains('active')) {
                    cell.noCurrency = true;
                }
                if (leftBox && leftBox.classList.contains('active')) {
                    cell.labelLeft = true;
                }

                return {
                    x: node.x || 0,
                    y: node.y || 0,
                    cell: cell,
                };
            });

            var rowsByY = {};
            items.forEach(function (item) {
                rowsByY[item.y] = rowsByY[item.y] || [];
                rowsByY[item.y].push(item);
            });

            // El árbol solo guarda una LISTA de celdas por fila, nunca la
            // posición horizontal (x) de cada una - así que un campo que
            // arrancó después de la columna 0 (por ejemplo, alineado a la
            // derecha, con nada a su izquierda) pierde ese hueco al volver
            // a cargar el layout si no queda registrado como una celda
            // "spacer" propia, de puro ancho, sin contenido.
            var rows = Object.keys(rowsByY)
                .map(Number)
                .sort(function (a, b) { return a - b; })
                .map(function (y) {
                    var sorted = rowsByY[y].sort(function (a, b) { return a.x - b.x; });
                    var cells = [];
                    var cursor = 0;
                    sorted.forEach(function (entry) {
                        if (entry.x > cursor) {
                            cells.push({ type: 'spacer', width: entry.x - cursor });
                        }
                        cells.push(entry.cell);
                        cursor = entry.x + entry.cell.width;
                    });

                    return { cells: cells };
                });

            if (feedback) {
                feedback.classList.add('d-none');
            }

            fetch(saveUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ rows: rows, _csrf_token: csrfToken }),
            }).then(function (response) {
                return response.json().catch(function () { return {}; }).then(function (data) {
                    return { ok: response.ok, data: data };
                });
            }).then(function (result) {
                if (result.ok) {
                    window.location.href = backUrl;
                    return;
                }
                if (feedback) {
                    feedback.textContent = result.data.error || 'No se pudo guardar el layout.';
                    feedback.classList.remove('d-none');
                }
            }).catch(function () {
                if (feedback) {
                    feedback.textContent = 'No se pudo guardar el layout.';
                    feedback.classList.remove('d-none');
                }
            });
        });
    }
});

// B044: icono "?" de ayuda al lado de un campo (entity/_form_fields.html.twig,
// FieldDefinition::$helpText) - Bootstrap Popover, a diferencia de
// dropdown/modal/tab/collapse, NO se auto-inicializa a partir de
// data-bs-toggle="popover" solo (esos otros cuatro sí tienen data-api
// propia) - hay que instanciarlo a mano, una vez por elemento.
document.addEventListener('DOMContentLoaded', function () {
    var helpIcons = document.querySelectorAll('[data-bs-toggle="popover"]');
    if (helpIcons.length === 0) {
        return;
    }

    helpIcons.forEach(function (el) {
        new Popover(el, { container: 'body' });
    });

    // Cierra cualquier popover de ayuda que haya quedado abierto al hacer
    // click en cualquier otro lado de la página - con trigger="click",
    // Bootstrap solo alterna el propio ícono al volver a clickearlo, nunca
    // cierra por un click afuera.
    document.addEventListener('click', function (event) {
        helpIcons.forEach(function (el) {
            if (el === event.target || el.contains(event.target)) {
                return;
            }
            var popover = Popover.getInstance(el);
            if (popover) {
                popover.hide();
            }
        });
    });
});

// Dependencia dinámica de campos: un campo se muestra, o se vuelve
// obligatorio, según el valor de otro. Las reglas llegan como JSON en
// #field-dependency-rules y las evalúa con el mismo criterio que el servidor
// (Access\FieldDependencyEvaluator); esto solo ayuda al usuario - al
// guardar, el servidor vuelve a evaluar todo. Un campo oculto se deshabilita
// para que no viaje en el envío, y cuenta como vacío para quien dependa de él.
document.addEventListener('DOMContentLoaded', function () {
    var holder = document.getElementById('field-dependency-rules');
    if (!holder) {
        return;
    }

    var rules;
    try {
        rules = JSON.parse(holder.dataset.rules);
    } catch (e) {
        return;
    }

    var visibleRules = {};
    var requiredRules = {};
    var readOnlyRules = {};
    rules.forEach(function (rule) {
        var bucket = (rule.effect === 'visible' || rule.effect === 'hidden') ? visibleRules : (rule.effect === 'readonly' ? readOnlyRules : requiredRules);
        (bucket[rule.targetField] = bucket[rule.targetField] || []).push(rule);
    });
    var targets = Object.keys(Object.assign({}, visibleRules, requiredRules, readOnlyRules));

    function isEmpty(value) {
        return value === null || value === '';
    }

    function isPlainNumber(value) {
        return /^-?(0|[1-9]\d*)(\.\d+)?$/.test(String(value));
    }

    function same(a, b) {
        var aEmpty = isEmpty(a);
        var bEmpty = isEmpty(b);
        if (aEmpty || bEmpty) {
            return aEmpty && bEmpty;
        }
        if (isPlainNumber(a) && isPlainNumber(b)) {
            return Math.abs(parseFloat(a) - parseFloat(b)) < 1e-9;
        }
        return String(a) === String(b);
    }

    // undefined = el campo no está en este formulario (no se puede decidir aquí).
    var recordState = (rules.filter(function (r) { return r.controllerField === '@record'; })[0] || {}).state;

    function rawValue(name) {
        if (name === '@record') {
            return recordState;
        }
        var el = document.getElementById('field-' + name);
        if (!el) {
            return undefined;
        }
        if (el.type === 'checkbox') {
            return el.checked ? '1' : '0';
        }
        return el.value;
    }

    function holds(rule, value) {
        switch (rule.operator) {
            case 'empty': return isEmpty(value);
            case 'notEmpty': return !isEmpty(value);
            case 'equals':
            case 'in': return rule.values.some(function (v) { return same(value, v); });
            case 'notIn': return !rule.values.some(function (v) { return same(value, v); });
        }
        return false;
    }

    function evaluate() {
        var memo = {};
        var inProgress = {};

        function isVisible(field) {
            var list = visibleRules[field];
            if (!list) {
                return true;
            }
            if (field in memo) {
                return memo[field];
            }
            if (inProgress[field]) {
                return true;
            }
            inProgress[field] = true;
            var decidable = true;
            var hasShow = false;
            var shown = false;
            var hiddenByRule = false;
            list.forEach(function (rule) {
                var value = effective(rule.controllerField);
                if (rule.effect !== 'hidden') {
                    hasShow = true;
                }
                if (value === undefined) {
                    decidable = false;
                } else if (holds(rule, value)) {
                    if (rule.effect === 'hidden') {
                        hiddenByRule = true;
                    } else {
                        shown = true;
                    }
                }
            });
            delete inProgress[field];
            memo[field] = decidable ? (!hiddenByRule && (!hasShow || shown)) : true;
            return memo[field];
        }

        function effective(field) {
            var raw = rawValue(field);
            if (raw === undefined) {
                return undefined;
            }
            return isVisible(field) ? raw : '';
        }

        var state = {};
        targets.forEach(function (field) {
            var visible = isVisible(field);
            var required = false;
            var readOnly = false;
            if (visible) {
                (requiredRules[field] || []).forEach(function (rule) {
                    var value = effective(rule.controllerField);
                    if (value !== undefined && holds(rule, value)) {
                        required = true;
                    }
                });
                (readOnlyRules[field] || []).forEach(function (rule) {
                    var value = effective(rule.controllerField);
                    if (value !== undefined && holds(rule, value)) {
                        readOnly = true;
                    }
                });
            }
            state[field] = { visible: visible, required: required && !readOnly, readOnly: readOnly };
        });
        return state;
    }

    function apply() {
        var state = evaluate();

        Object.keys(state).forEach(function (field) {
            var cell = document.querySelector('[data-field-cell="' + field + '"]');
            if (!cell) {
                return;
            }
            cell.classList.toggle('d-none', !state[field].visible);
            // Oculto o de solo lectura: los campos no viajan en el envío (el
            // servidor deja el valor guardado tal cual). En solo lectura
            // también se bloquean el buscador y el botón de quitar de una relación.
            cell.querySelectorAll('input[name], select[name], textarea[name]').forEach(function (el) {
                el.disabled = !state[field].visible || state[field].readOnly;
            });
            cell.querySelectorAll('button[data-bs-toggle="modal"], .relation-clear').forEach(function (el) {
                el.disabled = state[field].readOnly;
            });

            var label = cell.querySelector('label.form-label');
            if (label) {
                var mark = label.querySelector('.dep-required-mark');
                if (state[field].required && !mark) {
                    mark = document.createElement('span');
                    mark.className = 'dep-required-mark text-danger ms-1';
                    mark.textContent = '*';
                    label.insertBefore(mark, label.firstChild.nextSibling);
                } else if (!state[field].required && mark) {
                    mark.remove();
                }

                var lock = label.querySelector('.dep-readonly-mark');
                if (state[field].readOnly && !lock) {
                    lock = document.createElement('span');
                    lock.className = 'dep-readonly-mark badge bg-secondary-lt ms-1';
                    lock.textContent = 'Solo lectura';
                    label.appendChild(lock);
                } else if (!state[field].readOnly && lock) {
                    lock.remove();
                }
            }
        });

        // Una fila cuyas celdas quedaron todas ocultas no ocupa espacio.
        document.querySelectorAll('[data-layout-row]').forEach(function (row) {
            var cols = Array.prototype.slice.call(row.children);
            var hasField = cols.some(function (c) { return c.hasAttribute('data-field-cell'); });
            if (!hasField) {
                return;
            }
            var anyShown = cols.some(function (c) {
                if (c.classList.contains('d-none')) {
                    return false;
                }
                return c.hasAttribute('data-field-cell') || c.textContent.trim() !== '' || c.querySelector('hr') !== null;
            });
            row.classList.toggle('d-none', !anyShown);
        });
    }

    var form = holder.closest('form') || document;
    ['input', 'change'].forEach(function (type) {
        form.addEventListener(type, function (event) {
            if (event.target && event.target.id && event.target.id.indexOf('field-') === 0) {
                apply();
            }
        });
    });

    apply();
});

// Filtro rápido de tablas: un <input data-table-filter="selector"> oculta las
// filas del cuerpo de esas tablas cuyo texto no contiene lo escrito (sin
// distinguir mayúsculas ni tildes). Una tabla sin ninguna coincidencia muestra
// una fila "Sin coincidencias". Las filas de "tabla vacía" (.empty) no se tocan.
document.addEventListener('DOMContentLoaded', function () {
    function normalize(text) {
        return (text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    }

    document.querySelectorAll('input[data-table-filter]').forEach(function (input) {
        var tables = document.querySelectorAll(input.getAttribute('data-table-filter'));
        var noMatch = new Map();

        function apply() {
            var term = normalize(input.value).trim();

            tables.forEach(function (table) {
                var body = table.tBodies[table.tBodies.length - 1];
                if (!body) {
                    return;
                }
                var shown = 0;
                var total = 0;
                // Una fila data-group-header titula las que siguen: su texto
                // cuenta para ellas y se oculta si no queda ninguna visible.
                var header = null;
                var rows = [];
                Array.prototype.forEach.call(table.tBodies, function (b) { rows.push.apply(rows, b.rows); });
                rows.forEach(function (row) {
                    if (row === noMatch.get(table) || row.querySelector('.empty')) {
                        return;
                    }
                    if (row.hasAttribute('data-group-header')) {
                        header = row;
                        row.classList.add('d-none');
                        return;
                    }
                    total++;
                    var text = (header ? header.textContent + ' ' : '') + row.textContent;
                    var visible = term === '' || normalize(text).indexOf(term) !== -1;
                    if (visible && header) {
                        header.classList.remove('d-none');
                    }
                    row.classList.toggle('d-none', !visible);
                    if (visible) {
                        shown++;
                    }
                });

                var message = noMatch.get(table);
                if (!message) {
                    message = document.createElement('tr');
                    var cell = document.createElement('td');
                    cell.colSpan = table.tHead && table.tHead.rows[0] ? table.tHead.rows[0].cells.length : 1;
                    cell.className = 'text-secondary text-center py-4';
                    cell.textContent = 'Sin coincidencias.';
                    message.appendChild(cell);
                    message.classList.add('d-none');
                    body.appendChild(message);
                    noMatch.set(table, message);
                }
                message.classList.toggle('d-none', !(term !== '' && total > 0 && shown === 0));
            });
        }

        input.addEventListener('input', apply);
    });
});

// Panel lateral de ayuda (_help_panel.html.twig). Los datos ya vienen
// resueltos del servidor en un bloque JSON: aqui solo se pinta, se abre y se
// cierra. El estado abierto/cerrado se guarda en sessionStorage para
// restaurarlo al navegar. Los titulos y resumenes se ponen como texto; los
// pasos traen HTML que el servidor ya escapo (solo negrita, cursiva, codigo).
document.addEventListener('DOMContentLoaded', function () {
    var dataNode = document.getElementById('xplaya-help-data');
    var panel = document.getElementById('xplaya-help-panel');
    var toggle = document.getElementById('xplaya-help-toggle');
    var body = document.getElementById('xplaya-help-body');
    var closeButton = document.getElementById('xplaya-help-close');
    if (!dataNode || !panel || !toggle || !body) {
        return;
    }

    var data;
    try {
        data = JSON.parse(dataNode.textContent);
    } catch (e) {
        return;
    }

    var STORAGE_KEY = 'xplayaHelpOpen';
    var view = { mode: 'context', key: null };
    var query = '';

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    }

    // Compara sin distinguir mayusculas ni tildes; conserva el largo del texto para
    // poder resaltar en el original lo que se encontro en el normalizado.
    function fold(text) {
        return text.split('').map(function (unit) {
            return unit.normalize('NFD').charAt(0).toLowerCase();
        }).join('');
    }

    function stepText(step) {
        if (step.text === undefined) {
            var probe = document.createElement('div');
            probe.innerHTML = step.html;
            step.text = fold(probe.textContent);
        }
        return step.text;
    }

    function stepMatches(step) {
        var needle = fold(query.trim());
        return needle === '' || stepText(step).indexOf(needle) !== -1;
    }

    // Envuelve en <mark> cada coincidencia dentro de los nodos de texto de `root`.
    function highlight(root) {
        var needle = fold(query.trim());
        if (needle === '') {
            return;
        }
        var walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
        var nodes = [];
        while (walker.nextNode()) {
            nodes.push(walker.currentNode);
        }
        nodes.forEach(function (node) {
            var folded = fold(node.data);
            var from = folded.indexOf(needle);
            if (from === -1) {
                return;
            }
            var fragment = document.createDocumentFragment();
            var last = 0;
            while (from !== -1) {
                fragment.appendChild(document.createTextNode(node.data.slice(last, from)));
                fragment.appendChild(el('mark', 'xplaya-help-mark', node.data.slice(from, from + needle.length)));
                last = from + needle.length;
                from = folded.indexOf(needle, last);
            }
            fragment.appendChild(document.createTextNode(node.data.slice(last)));
            node.parentNode.replaceChild(fragment, node);
        });
    }

    function stepItem(step, index, current) {
        var item = el('li', current ? 'is-current' : '');
        item.innerHTML = step.html;
        // Con el filtro activo faltan pasos: cada uno conserva su numero real.
        item.style.counterSet = 'help-step ' + (index + 1);
        if (current) {
            item.setAttribute('aria-current', 'step');
        }
        highlight(item);
        return item;
    }

    function link(text, onClick) {
        var button = el('button', 'btn btn-link p-0', text);
        button.type = 'button';
        button.addEventListener('click', onClick);
        return button;
    }

    function show(mode, key) {
        view = { mode: mode, key: key || null };
        render();
    }

    function renderEntry(entry, expanded) {
        var visible = entry.steps.map(function (step, index) { return index; }).filter(function (index) {
            return stepMatches(entry.steps[index]);
        });
        if (query.trim() !== '' && visible.length === 0) {
            return null;
        }
        var details = el('details', 'xplaya-help-entry');
        details.open = expanded || query.trim() !== '';
        details.appendChild(el('summary', null, entry.title));

        var inner = el('div', 'xplaya-help-entry-body');
        if (entry.summary) {
            inner.appendChild(el('p', 'xplaya-help-summary', entry.summary));
        }
        if (entry.current !== null) {
            inner.appendChild(el('div', 'xplaya-help-here', 'Estás aquí: paso ' + (entry.current + 1) + ' de ' + entry.steps.length));
        }
        var list = el('ol', 'xplaya-help-steps');
        visible.forEach(function (index) {
            list.appendChild(stepItem(entry.steps[index], index, index === entry.current));
        });
        inner.appendChild(list);

        if (entry.next) {
            var next = el('div', 'mt-2');
            next.appendChild(document.createTextNode('Después: '));
            next.appendChild(link(entry.next.title, function () { show('entry', entry.next.key); }));
            inner.appendChild(next);
        }

        details.appendChild(inner);
        return details;
    }

    function render() {
        results.textContent = '';

        if (view.mode === 'all') {
            results.appendChild(link('← Volver a esta pantalla', function () { show('context'); }));
            results.appendChild(el('h4', 'mt-3', 'Todas las ayudas'));
            var shown = 0;
            data.all.forEach(function (key) {
                var entry = data.entries[key];
                var hits = entry.steps.map(function (step, index) { return index; }).filter(function (index) {
                    return stepMatches(entry.steps[index]);
                });
                if (query.trim() !== '' && hits.length === 0) {
                    return;
                }
                shown += 1;
                var row = el('div', 'mb-2');
                row.appendChild(link(entry.title, function () { show('entry', key); }));
                if (query.trim() !== '') {
                    var found = el('ul', 'xplaya-help-hits');
                    hits.forEach(function (index) {
                        var hit = el('li');
                        hit.innerHTML = entry.steps[index].html;
                        highlight(hit);
                        found.appendChild(hit);
                    });
                    row.appendChild(found);
                } else if (entry.summary) {
                    row.appendChild(el('div', 'text-secondary small', entry.summary));
                }
                results.appendChild(row);
            });
            if (shown === 0) {
                results.appendChild(el('p', 'text-secondary mt-2', 'Ningún paso coincide.'));
            }
            return;
        }

        if (view.mode === 'entry' && data.entries[view.key]) {
            results.appendChild(link('← Volver a esta pantalla', function () { show('context'); }));
            var single = el('div', 'mt-3');
            var only = renderEntry(data.entries[view.key], true);
            single.appendChild(only || el('p', 'text-secondary', 'Ningún paso coincide.'));
            results.appendChild(single);
            results.appendChild(link('Todas las ayudas', function () { show('all'); }));
            return;
        }

        var drawn = 0;
        data.matching.forEach(function (key, index) {
            var node = renderEntry(data.entries[key], index === 0);
            if (node) {
                drawn += 1;
                results.appendChild(node);
            }
        });
        if (drawn === 0) {
            results.appendChild(el('p', 'text-secondary mt-2', 'Ningún paso coincide.'));
        }
        var all = el('div', 'mt-3');
        all.appendChild(link('Todas las ayudas', function () { show('all'); }));
        results.appendChild(all);
    }

    // El filtro vive fuera de lo que se vuelve a pintar, para no perder el foco al escribir.
    var filterWrap = el('div', 'xplaya-help-filter-wrap');
    var filter = el('input', 'form-control form-control-sm xplaya-help-filter');
    var filterLabel = panel.dataset.filterPlaceholder || 'Filtrar los pasos';
    filter.type = 'search';
    filter.placeholder = filterLabel;
    filter.setAttribute('aria-label', filterLabel);
    filter.autocomplete = 'off';
    var clearFilter = el('button', 'xplaya-help-filter-clear');
    clearFilter.type = 'button';
    clearFilter.hidden = true;
    clearFilter.setAttribute('aria-label', panel.dataset.clearLabel || 'Limpiar filtro');
    clearFilter.title = panel.dataset.clearLabel || 'Limpiar filtro';
    clearFilter.appendChild(el('i', 'ti ti-x'));
    filter.addEventListener('input', function () {
        query = filter.value;
        clearFilter.hidden = filter.value === '';
        render();
    });
    clearFilter.addEventListener('click', function () {
        filter.value = '';
        query = '';
        clearFilter.hidden = true;
        render();
        filter.focus();
    });
    filterWrap.appendChild(filter);
    filterWrap.appendChild(clearFilter);
    var results = el('div');
    body.textContent = '';
    body.appendChild(filterWrap);
    body.appendChild(results);

    var closingTimer = null;
    var reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');

    function setOpen(open, focusToggle) {
        window.clearTimeout(closingTimer);
        if (reducedMotion.matches) {
            panel.hidden = !open;
        } else if (open) {
            // Se abre desplegando el ancho, de 0 al ancho del panel.
            var wasHidden = panel.hidden;
            panel.hidden = false;
            if (wasHidden) {
                panel.style.width = '0px';
                void panel.offsetWidth;
            }
            panel.style.width = '';
        } else if (!panel.hidden) {
            panel.style.width = '0px';
            closingTimer = window.setTimeout(function () {
                panel.hidden = true;
                panel.style.width = '';
            }, 450);
        }
        document.body.classList.toggle('xplaya-help-open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        try {
            sessionStorage.setItem(STORAGE_KEY, open ? '1' : '0');
        } catch (e) {
            // sessionStorage can be unavailable (private mode); the panel still works.
        }
        if (open) {
            render();
        } else if (focusToggle) {
            toggle.focus();
        }
    }

    toggle.addEventListener('click', function () {
        setOpen(panel.hidden || panel.style.width === '0px', false);
    });
    if (closeButton) {
        closeButton.addEventListener('click', function () { setOpen(false, true); });
    }
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && !panel.hidden && panel.style.width !== '0px') {
            setOpen(false, true);
        }
    });

    var wasOpen = false;
    try {
        wasOpen = sessionStorage.getItem(STORAGE_KEY) === '1';
    } catch (e) {
        wasOpen = false;
    }
    if (wasOpen) {
        setOpen(true, false);
    }
});

// Sidebar menu groups stay open when they lose focus (Bootstrap's
// auto-close is switched off on their toggles in the layout); a group only
// closes when another group is opened or its own toggle is clicked again.
document.addEventListener('show.bs.dropdown', function (event) {
    var opening = event.target.closest('.navbar-vertical .navbar-nav > .dropdown');
    if (!opening) {
        return;
    }
    document.querySelectorAll('.navbar-vertical .navbar-nav > .dropdown').forEach(function (group) {
        if (group === opening) {
            return;
        }
        var toggle = group.querySelector('.dropdown-toggle');
        var menu = group.querySelector('.dropdown-menu');
        if (!menu || !menu.classList.contains('show')) {
            return;
        }
        // Cerrar por la vía normal de Bootstrap, para que el cierre se anime
        // (efecto acordeón) en vez de desaparecer de golpe.
        var instance = toggle && window.bootstrap && window.bootstrap.Dropdown
            ? window.bootstrap.Dropdown.getInstance(toggle)
            : null;
        if (instance) {
            instance.hide();
            return;
        }
        if (toggle) {
            toggle.classList.remove('show');
            toggle.setAttribute('aria-expanded', 'false');
        }
        menu.classList.remove('show');
    });
});

// Tarjetas de informes: el script que las dibuja (y ECharts) se descarga solo si la pagina tiene alguna.
if (document.querySelector('[data-report-widget]')) {
    import('report_widget').then(function (module) { module.initReportWidgets(document); });
}

// Diagrama BPMN de las reglas automáticas: bpmn-js se descarga solo en esa pantalla.
if (document.querySelector('[data-automation-diagram]')) {
    import('automation_diagram').then(function (module) { module.initAutomationDiagram(document); });
}

// Distribución de los paneles de un tablero (admin/dashboards/form.html.twig):
// la misma grilla de 12 columnas que el layout de detalle, ahora con alto. Cada
// panel es un widget (x, y, w, h); guardar lee el estado de GridStack.
document.addEventListener('DOMContentLoaded', function () {
    var gridEl = document.getElementById('dashboard-layout-grid');
    var root = document.getElementById('dashboard-layout-root');
    if (!gridEl || !root) {
        return;
    }

    var cells = JSON.parse(document.getElementById('dashboard-layout-cells').textContent);
    var maxHeight = parseInt(root.getAttribute('data-max-height'), 10) || 12;
    var feedback = document.getElementById('dashboard-layout-feedback');
    var saveButton = document.getElementById('dashboard-layout-save');

    // «Quitar» posts to the panel's delete route through a throwaway form.
    gridEl.addEventListener('click', function (event) {
        var button = event.target.closest('.dashboard-layout-remove');
        if (!button) {
            return;
        }
        if (!window.confirm('¿Quitar este panel del tablero? Los cambios de distribución sin guardar se pierden.')) {
            return;
        }
        var item = button.closest('.grid-stack-item');
        var form = document.createElement('form');
        form.method = 'post';
        form.action = item.getAttribute('data-delete-url');
        var token = document.createElement('input');
        token.type = 'hidden';
        token.name = '_csrf_token';
        token.value = root.getAttribute('data-delete-token');
        form.appendChild(token);
        document.body.appendChild(form);
        form.submit();
    });

    GridStack.renderCB = function (el, w) {
        el.innerHTML = w.content;
    };

    function escapeHtml(text) {
        return String(text).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    var grid = GridStack.init({ column: 12, cellHeight: 44, margin: 4, float: true, maxRow: 0 }, gridEl);
    cells.forEach(function (cell) {
        var el = grid.addWidget({
            x: cell.x, y: cell.y, w: cell.w, h: cell.h, maxH: maxHeight,
            content: '<div class="layout-grid-item-content"><span class="layout-grid-item-label">' + escapeHtml(cell.title) + '</span><small class="text-secondary dashboard-layout-size"></small>'
                + '<div class="dashboard-layout-controls">'
                + (cell.report ? '<label class="form-check mb-0" title="Permite ver los registros detrás de cada cifra"><input class="form-check-input dashboard-layout-drill" type="checkbox"' + (cell.drillDown ? ' checked' : '') + '><span class="form-check-label">Ver detalle</span></label>' : '')
                + '<button type="button" class="btn btn-sm btn-outline-danger dashboard-layout-remove" title="Quitar del tablero"><i class="ti ti-trash"></i></button>'
                + '</div></div>',
        });
        el.setAttribute('data-panel-id', cell.id);
        el.setAttribute('data-delete-url', cell.deleteUrl);
        el.setAttribute('data-report', cell.report ? '1' : '0');
    });

    // Each panel shows its size (columns × rows) while it is moved or resized.
    function showSizes() {
        gridEl.querySelectorAll('.grid-stack-item').forEach(function (item) {
            var label = item.querySelector('.dashboard-layout-size');
            if (label && item.gridstackNode) {
                label.textContent = item.gridstackNode.w + ' × ' + item.gridstackNode.h;
            }
        });
    }
    grid.on('change', showSizes);
    showSizes();

    // While a panel is moved or resized the page must not scroll: neither the
    // wheel, nor touch, nor GridStack's own auto-scroll near the screen edge.
    var lockedScroll = null;
    function keepScroll() {
        var scroller = document.scrollingElement || document.documentElement;
        if (lockedScroll && scroller.scrollTop !== lockedScroll.top) {
            scroller.scrollTop = lockedScroll.top;
        }
    }
    function stopWheel(event) {
        event.preventDefault();
    }
    function lockScroll() {
        if (lockedScroll) {
            return;
        }
        lockedScroll = { top: (document.scrollingElement || document.documentElement).scrollTop };
        window.addEventListener('scroll', keepScroll, true);
        window.addEventListener('wheel', stopWheel, { passive: false });
        window.addEventListener('touchmove', stopWheel, { passive: false });
    }
    function unlockScroll() {
        lockedScroll = null;
        window.removeEventListener('scroll', keepScroll, true);
        window.removeEventListener('wheel', stopWheel);
        window.removeEventListener('touchmove', stopWheel);
    }
    grid.on('dragstart', lockScroll);
    grid.on('resizestart', lockScroll);
    grid.on('dragstop', unlockScroll);
    grid.on('resizestop', unlockScroll);
    // A drag released outside the grid may not report its stop.
    window.addEventListener('mouseup', function () { window.setTimeout(unlockScroll, 0); });

    function show(message, kind) {
        feedback.className = 'alert alert-' + kind;
        feedback.textContent = message;
    }

    saveButton.addEventListener('click', function () {
        var items = gridEl.querySelectorAll('.grid-stack-item');
        var body = {
            _csrf_token: root.getAttribute('data-csrf'),
            cells: Array.prototype.map.call(items, function (item) {
                var node = item.gridstackNode;
                var cell = { id: item.getAttribute('data-panel-id'), x: node.x, y: node.y, w: node.w, h: node.h };
                var drill = item.querySelector('.dashboard-layout-drill');
                if (drill) {
                    cell.drillDown = drill.checked;
                }
                return cell;
            }),
        };

        saveButton.disabled = true;
        fetch(root.getAttribute('data-save-url'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify(body),
        }).then(function (response) {
            return response.json().then(function (json) {
                if (!response.ok) {
                    throw new Error(json.error || 'No se pudo guardar la distribución.');
                }
                show('Distribución guardada.', 'success');
            });
        }).catch(function (error) {
            show(error.message || 'No se pudo guardar la distribución.', 'danger');
        }).then(function () {
            saveButton.disabled = false;
        });
    });
});

// Efecto acordeón común: todo menú desplegable y las guías de la ayuda abren y
// cierran animando la altura (sin fundidos). Con movimiento reducido, al instante.
(function () {
    var reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
    var DURATION = 440;

    function clear(el) {
        el.style.height = '';
        el.style.overflow = '';
        el.style.transition = '';
    }

    function expand(el) {
        var full = el.scrollHeight;
        el.style.overflow = 'hidden';
        el.style.height = '0px';
        void el.offsetHeight;
        el.style.transition = 'height ' + DURATION + 'ms ease';
        el.style.height = full + 'px';
        window.setTimeout(function () { clear(el); }, DURATION + 20);
    }

    function collapse(el, done) {
        el.style.overflow = 'hidden';
        el.style.height = el.offsetHeight + 'px';
        void el.offsetHeight;
        el.style.transition = 'height ' + DURATION + 'ms ease';
        el.style.height = '0px';
        window.setTimeout(function () {
            done();
            clear(el);
        }, DURATION);
    }

    function menuOf(toggle) {
        var node = toggle.nextElementSibling;
        while (node && !node.classList.contains('dropdown-menu')) {
            node = node.nextElementSibling;
        }
        return node || (toggle.parentElement ? toggle.parentElement.querySelector('.dropdown-menu') : null);
    }

    // Con el menú lateral en columna de íconos, el submenú es un panel flotante
    // que sale entero: sin acordeón.
    function inRail(menu) {
        var mode = document.documentElement.getAttribute('data-xp-layout');
        return !!menu && (mode === 'no-menu' || mode === 'bare') && window.innerWidth >= 992 && !!menu.closest('aside.navbar-vertical');
    }

    // Bootstrap dispara estos eventos sobre el botón que abre el menú.
    document.addEventListener('shown.bs.dropdown', function (event) {
        var menu = menuOf(event.target);
        if (inRail(menu)) {
            return;
        }
        if (menu && !reduced.matches) {
            expand(menu);
        }
        // Si el grupo queda fuera de la vista (menú largo), desplaza el contenedor
        // lo justo para que se vean sus elementos al terminar de desplegarse.
        if (menu) {
            window.setTimeout(function () {
                if (menu.classList.contains('show')) {
                    menu.scrollIntoView({
                        block: 'nearest',
                        behavior: reduced.matches ? 'auto' : 'smooth'
                    });
                }
            }, reduced.matches ? 0 : DURATION + 30);
        }
    });

    document.addEventListener('hide.bs.dropdown', function (event) {
        var menu = menuOf(event.target);
        if (!menu || inRail(menu) || reduced.matches || menu.dataset.closing === '1' || !menu.classList.contains('show')) {
            return;
        }
        event.preventDefault();
        menu.dataset.closing = '1';
        collapse(menu, function () {
            var instance = window.bootstrap && window.bootstrap.Dropdown
                ? window.bootstrap.Dropdown.getInstance(event.target)
                : null;
            if (instance) {
                instance.hide();
            } else {
                menu.classList.remove('show');
            }
            delete menu.dataset.closing;
        });
    });

    // Guías de la ayuda (<details>): el contenido se pliega y despliega igual.
    document.addEventListener('click', function (event) {
        var summary = event.target.closest ? event.target.closest('.xplaya-help-entry > summary') : null;
        if (!summary || reduced.matches) {
            return;
        }
        var details = summary.parentElement;
        var content = details.querySelector('.xplaya-help-entry-body');
        if (!content || details.dataset.animating === '1') {
            return;
        }
        event.preventDefault();
        details.dataset.animating = '1';
        if (details.open) {
            collapse(content, function () {
                details.open = false;
                delete details.dataset.animating;
            });
        } else {
            details.open = true;
            expand(content);
            window.setTimeout(function () { delete details.dataset.animating; }, DURATION + 20);
        }
    });
})();

// Matrix field editor: add and remove rows, keeping input names indexed.
(function () {
    function reindex(editor) {
        var name = editor.dataset.name;
        editor.querySelectorAll('[data-matrix-rows] > tr').forEach(function (tr, i) {
            tr.querySelectorAll('[data-col]').forEach(function (input) {
                input.name = name + '[' + i + '][' + input.dataset.col + ']';
            });
        });
    }

    document.addEventListener('click', function (event) {
        var add = event.target.closest('[data-matrix-add]');
        var remove = event.target.closest('[data-matrix-remove]');
        var editor = (add || remove) && event.target.closest('[data-matrix-editor]');
        if (!editor) {
            return;
        }
        if (add) {
            var template = editor.querySelector('[data-matrix-template]');
            editor.querySelector('[data-matrix-rows]').appendChild(template.content.cloneNode(true));
        } else {
            remove.closest('tr').remove();
        }
        reindex(editor);
    });

    // Rows rendered by the server carry their names already; mark their inputs so reindex() can rewrite them.
    document.querySelectorAll('[data-matrix-editor]').forEach(function (editor) {
        editor.querySelectorAll('[data-matrix-rows] input[name]').forEach(function (input) {
            var m = input.name.match(/\[([^\]]+)\]$/);
            if (m) {
                input.dataset.col = m[1];
            }
        });
    });
})();

// Campo de archivos multiples: sube cada archivo elegido y deja los ids, separados por comas, en el campo oculto.
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-files-field]').forEach(function (box) {
        var input = box.querySelector('[data-files-input]');
        var value = box.querySelector('[data-files-value]');
        var list = box.querySelector('[data-files-list]');
        var template = box.querySelector('[data-files-item]');
        var errorEl = box.querySelector('[data-files-error]');
        var form = box.closest('form');
        var pending = 0;
        var errors = [];

        function showErrors() {
            errorEl.textContent = errors.join(' ');
            errorEl.hidden = errors.length === 0;
        }

        // El valor sale siempre de la lista visible; las filas que aun suben no tienen id.
        function sync() {
            value.value = Array.prototype.map.call(list.querySelectorAll('[data-file-id]'), function (item) {
                return item.dataset.fileId;
            }).join(',');
        }

        function upload(file) {
            var item = template.content.firstElementChild.cloneNode(true);
            var nameEl = item.querySelector('[data-file-name]');
            nameEl.textContent = box.dataset.uploading + ' ' + file.name;
            list.appendChild(item);

            var data = new FormData();
            data.append('file', file);
            data.append('entity', box.dataset.entity);
            data.append('field', box.dataset.field);
            data.append('recordId', box.dataset.record);
            data.append('_csrf_token', box.dataset.token);
            box.dataset.busy = String(++pending);

            return fetch(box.dataset.uploadUrl, { method: 'POST', body: data, credentials: 'same-origin' })
                .then(function (response) { return response.json().then(function (body) { return { ok: response.ok, body: body }; }); })
                .then(function (result) {
                    if (!result.ok) {
                        throw new Error(result.body.error || 'No se pudo subir el archivo.');
                    }
                    item.dataset.fileId = result.body.id;
                    nameEl.textContent = result.body.name;
                    sync();
                })
                .catch(function (error) {
                    item.remove();
                    errors.push(file.name + ': ' + error.message);
                    showErrors();
                })
                .finally(function () {
                    if (--pending === 0) { delete box.dataset.busy; }
                });
        }

        function add(picker) {
            var files = Array.prototype.slice.call(picker.files);
            picker.value = '';
            errors = [];
            showErrors();
            // De a uno, para que queden en el orden elegido.
            files.reduce(function (chain, file) {
                return chain.then(function () { return upload(file); });
            }, Promise.resolve());
            if (files.length > 0) { box.dataset.busy = '1'; }
        }

        input.addEventListener('change', function () { add(input); });

        var camera = box.querySelector('[data-files-camera]');
        if (camera) {
            camera.addEventListener('change', function () { add(camera); });
        }

        list.addEventListener('click', function (event) {
            var button = event.target.closest('[data-file-remove]');
            if (!button) { return; }
            button.closest('li').remove();
            sync();
        });

        if (form) {
            form.addEventListener('submit', function (event) {
                if (box.dataset.busy) {
                    event.preventDefault();
                }
            });
        }
    });
});

// Campo Archivo: sube el archivo elegido al instante y deja su id en el campo oculto.
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-file-field]').forEach(function (box) {
        var input = box.querySelector('[data-file-input]');
        var value = box.querySelector('[data-file-value]');
        var current = box.querySelector('[data-file-current]');
        var nameEl = box.querySelector('[data-file-name]');
        var errorEl = box.querySelector('[data-file-error]');
        var form = box.closest('form');

        function showError(message) {
            errorEl.textContent = message || '';
            errorEl.hidden = !message;
        }

        box.querySelector('[data-file-clear]').addEventListener('click', function () {
            value.value = '';
            current.hidden = true;
            input.value = '';
            showError('');
        });

        // "Tomar foto": segundo selector, con la camara del celular, que reutiliza el mismo envio.
        var camera = box.querySelector('[data-file-camera]');
        if (camera) {
            camera.addEventListener('change', function () {
                if (!camera.files[0]) { return; }
                try {
                    var transfer = new DataTransfer();
                    transfer.items.add(camera.files[0]);
                    input.files = transfer.files;
                } catch (e) { return; }
                input.dispatchEvent(new Event('change'));
            });
        }

        input.addEventListener('change', function () {
            var file = input.files[0];
            if (!file) {
                return;
            }
            showError('');
            var data = new FormData();
            data.append('file', file);
            data.append('entity', box.dataset.entity);
            data.append('field', box.dataset.field);
            data.append('recordId', box.dataset.record);
            data.append('_csrf_token', box.dataset.token);
            nameEl.textContent = box.dataset.uploading;
            current.hidden = false;
            box.dataset.busy = '1';
            fetch(box.dataset.uploadUrl, { method: 'POST', body: data, credentials: 'same-origin' })
                .then(function (response) { return response.json().then(function (body) { return { ok: response.ok, body: body }; }); })
                .then(function (result) {
                    if (!result.ok) {
                        throw new Error(result.body.error || 'No se pudo subir el archivo.');
                    }
                    value.value = result.body.id;
                    nameEl.textContent = result.body.name;
                })
                .catch(function (error) {
                    value.value = '';
                    current.hidden = true;
                    input.value = '';
                    showError(error.message);
                })
                .finally(function () { delete box.dataset.busy; });
        });

        if (form) {
            form.addEventListener('submit', function (event) {
                if (box.dataset.busy) {
                    event.preventDefault();
                }
            });
        }
    });
});

// JSON editors: a button makes the editor fill the whole window; Escape or the same button goes back.
(function () {
    function setFull(editor, full) {
        editor.classList.toggle('is-fullscreen', full);
        document.body.classList.toggle('json-editor-open', full);
        var button = editor.querySelector('[data-json-expand]');
        if (button) {
            var text = full ? button.dataset.labelExit : button.dataset.labelEnter;
            button.title = text;
            button.setAttribute('aria-label', text);
            var icon = button.querySelector('i');
            if (icon) {
                icon.className = full ? 'ti ti-arrows-minimize' : 'ti ti-arrows-maximize';
            }
        }
        var area = editor.querySelector('textarea');
        if (area) {
            area.focus();
            area.dispatchEvent(new Event('scroll'));
        }
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest ? event.target.closest('[data-json-expand]') : null;
        if (!button) {
            return;
        }
        var editor = button.closest('.json-editor');
        setFull(editor, !editor.classList.contains('is-fullscreen'));
    });

    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') {
            return;
        }
        var open = document.querySelector('.json-editor.is-fullscreen');
        if (open) {
            setFull(open, false);
        }
    });
})();

// Campo Ubicacion: "Usar mi posicion" llena "latitud,longitud" con el GPS del dispositivo.
document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-location-use]');
    if (!button) { return; }
    var box = button.closest('[data-location-field]');
    var input = box.querySelector('[data-location-input]');
    var error = box.parentElement.querySelector('[data-location-error]');
    error.hidden = true;
    if (!navigator.geolocation) {
        error.textContent = 'Tu dispositivo no permite obtener la posición.';
        error.hidden = false;
        return;
    }
    button.disabled = true;
    navigator.geolocation.getCurrentPosition(function (position) {
        input.value = position.coords.latitude.toFixed(6) + ',' + position.coords.longitude.toFixed(6);
        button.disabled = false;
    }, function () {
        error.textContent = 'No se pudo obtener la posición. Revisa el permiso de ubicación del navegador.';
        error.hidden = false;
        button.disabled = false;
    }, { enableHighAccuracy: true, timeout: 15000 });
});

// Grilla editable de registros hijos (entity/_related_grid.html.twig): se edita
// celda por celda, Enter baja a la fila siguiente, se valida en el navegador
// antes de enviar y un solo "Guardar cambios" manda todo junto.
(function () {
    function initGrid(form) {
        var tbody = form.querySelector('tbody');
        var saveBtn = form.querySelector('.grid-save');
        var addBtn = form.querySelector('.grid-add');
        var status = form.querySelector('.grid-status');
        var template = form.querySelector('template.grid-new-row');
        var counter = 0;
        var committed = false;

        function rows() { return Array.prototype.slice.call(tbody.querySelectorAll('tr[data-row-id]')); }
        function fieldsOf(tr) { return Array.prototype.slice.call(tr.querySelectorAll('[data-field]')); }

        function markDirty(tr) {
            if (!tr.hasAttribute('data-new')) { tr.dataset.dirty = '1'; }
            refresh();
        }

        function refresh() {
            var pending = rows().some(function (tr) {
                return tr.dataset.dirty === '1' || tr.hasAttribute('data-new') || tr.dataset.delete === '1';
            });
            saveBtn.disabled = !pending;
            if (!pending) { status.textContent = ''; }
        }

        function valueOf(el) {
            if (el.dataset.kind === 'checkbox') { return el.checked ? '1' : '0'; }
            return el.value;
        }

        function clearErrors(tr) {
            tr.querySelectorAll('.is-invalid').forEach(function (e) { e.classList.remove('is-invalid'); });
            tr.querySelectorAll('.grid-cell-error').forEach(function (e) { e.textContent = ''; });
        }

        function showCellError(el, message) {
            el.classList.add('is-invalid');
            var box = el.closest('td').querySelector('.grid-cell-error');
            if (box) { box.textContent = message; }
        }

        // Validación en el navegador, antes de enviar nada.
        function validate(tr) {
            var ok = true;
            clearErrors(tr);
            fieldsOf(tr).forEach(function (el) {
                var kind = el.dataset.kind;
                var value = valueOf(el).trim();
                if (el.hasAttribute('required') && kind !== 'checkbox' && value === '') {
                    showCellError(el.type === 'hidden' ? el.parentElement.querySelector('.relation-display') : el, form.dataset.msgRequired);
                    ok = false;
                } else if (value !== '' && kind === 'decimal' && !/^-?\d+([.,]\d+)?$/.test(value)) {
                    showCellError(el, form.dataset.msgNumber);
                    ok = false;
                } else if (value !== '' && kind === 'number' && !/^-?\d+$/.test(value)) {
                    showCellError(el, form.dataset.msgNumber);
                    ok = false;
                } else if (el.validity && !el.validity.valid && el.type !== 'hidden') {
                    showCellError(el, el.validationMessage || form.dataset.msgNumber);
                    ok = false;
                }
            });
            return ok;
        }

        form.addEventListener('input', function (e) {
            var tr = e.target.closest('tr[data-row-id]');
            if (tr && e.target.matches('[data-field]')) { markDirty(tr); }
        });
        form.addEventListener('change', function (e) {
            var tr = e.target.closest('tr[data-row-id]');
            if (tr && e.target.matches('[data-field]')) { markDirty(tr); }
        });

        // Teclado: Enter baja a la misma columna de la fila siguiente (Mayús+Enter sube).
        form.addEventListener('keydown', function (e) {
            if (e.key !== 'Enter' || !e.target.matches('input[data-field]:not([type=hidden]), select[data-field]')) { return; }
            e.preventDefault();
            var tr = e.target.closest('tr[data-row-id]');
            var column = e.target.dataset.field;
            var list = rows();
            var next = list[list.indexOf(tr) + (e.shiftKey ? -1 : 1)];
            var target = next ? next.querySelector('[data-field="' + column + '"]:not([type=hidden])') : null;
            if (target) { target.focus(); if (target.select) { target.select(); } }
        });

        // Selector de relación: se apunta el modal compartido al campo de esta fila.
        form.addEventListener('click', function (e) {
            var pick = e.target.closest('.grid-pick');
            if (pick) {
                var modal = document.getElementById(pick.dataset.modal);
                var search = modal ? modal.querySelector('.relation-picker-search') : null;
                if (!search) { return; }
                // El propio botón abre el modal (data-bs-toggle): aquí solo se apunta el buscador al campo de esta fila.
                search.setAttribute('data-single-for', pick.dataset.hiddenId);
                search.setAttribute('data-single-display', pick.dataset.displayId);
                return;
            }

            var del = e.target.closest('.grid-delete');
            if (del) {
                var tr = del.closest('tr[data-row-id]');
                if (tr.hasAttribute('data-new')) {
                    tr.remove();
                } else {
                    var marked = tr.dataset.delete === '1';
                    tr.dataset.delete = marked ? '0' : '1';
                    tr.classList.toggle('table-danger', !marked);
                    fieldsOf(tr).forEach(function (el) { el.disabled = !marked; });
                }
                refresh();
            }
        });

        if (addBtn && template) {
            addBtn.addEventListener('click', function () {
                var empty = tbody.querySelector('.grid-empty');
                if (empty) { empty.remove(); }
                counter += 1;
                var key = 'n' + counter;
                var holder = document.createElement('tbody');
                holder.innerHTML = template.innerHTML.split('__KEY__').join(key);
                var tr = holder.querySelector('tr');
                tr.dataset.rowId = key;
                tbody.appendChild(tr);
                var first = tr.querySelector('[data-field]:not([type=hidden])');
                if (first) { first.focus(); }
                refresh();
            });
        }

        // Guarda la grilla. Resuelve true si no quedó nada por guardar. Con
        // fromParent=true (guardado del registro padre) no recarga la página.
        function save(fromParent) {
            var payload = { _csrf_token: form.dataset.csrf, rows: {}, 'new': {}, 'delete': [] };
            var valid = true;
            var deleting = false;

            rows().forEach(function (tr) {
                var id = tr.dataset.rowId;
                if (tr.dataset.delete === '1') {
                    payload['delete'].push(id);
                    deleting = true;
                    return;
                }
                if (tr.hasAttribute('data-new')) {
                    if (!validate(tr)) { valid = false; return; }
                    var fresh = {};
                    fieldsOf(tr).forEach(function (el) { fresh[el.dataset.field] = valueOf(el); });
                    payload['new'][id] = fresh;
                } else if (tr.dataset.dirty === '1') {
                    if (!validate(tr)) { valid = false; return; }
                    var changed = {};
                    fieldsOf(tr).forEach(function (el) { changed[el.dataset.field] = valueOf(el); });
                    payload.rows[id] = changed;
                }
            });

            if (!valid) {
                var bad = form.querySelector('.is-invalid');
                if (bad && bad.scrollIntoView) { bad.scrollIntoView({ block: 'center' }); }
                return Promise.resolve(false);
            }
            if (deleting && !window.confirm(form.dataset.msgConfirmDelete)) { return Promise.resolve(false); }
            if (!Object.keys(payload.rows).length && !Object.keys(payload['new']).length && !payload['delete'].length) {
                status.textContent = form.dataset.msgNochanges;
                return Promise.resolve(true);
            }

            saveBtn.disabled = true;
            return fetch(form.dataset.saveUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                body: JSON.stringify(payload),
            }).then(function (r) { return r.json(); }).then(function (data) {
                if (data.error) { status.textContent = data.error; saveBtn.disabled = false; return false; }
                var failed = Object.keys(data.errors || {});
                if (failed.length === 0) {
                    status.textContent = form.dataset.msgSaved;
                    committed = true;
                    if (!fromParent) { window.location.reload(); }
                    return true;
                }
                // Lo que sí se guardó sale de la grilla (o queda limpio); lo que falló se queda con su motivo.
                rows().forEach(function (tr) {
                    var id = tr.dataset.rowId;
                    if (data.errors[id]) {
                        clearErrors(tr);
                        var first = tr.querySelector('.grid-cell-error');
                        if (first) { first.textContent = data.errors[id].join(' '); }
                        tr.querySelectorAll('[data-field]:not([type=hidden])').forEach(function (el) { el.classList.add('is-invalid'); });
                    } else if (tr.hasAttribute('data-new') || tr.dataset.delete === '1') {
                        tr.remove();
                    } else if (tr.dataset.dirty === '1') {
                        tr.dataset.dirty = '0';
                        clearErrors(tr);
                    }
                });
                status.textContent = form.dataset.msgErrors + ' (' + failed.length + ')';
                refresh();
                var firstBad = form.querySelector('.is-invalid');
                if (firstBad && firstBad.scrollIntoView) { firstBad.scrollIntoView({ block: 'center' }); }
                return false;
            }).catch(function () {
                status.textContent = form.dataset.msgErrors;
                saveBtn.disabled = false;
                return false;
            });
        }

        saveBtn.addEventListener('click', function () { save(false); });

        // Lo usan el aviso de cambios sin guardar y el botón Guardar del registro padre.
        form.xpGrid = {
            isDirty: function () {
                return !committed && rows().some(function (tr) {
                    return tr.dataset.dirty === '1' || tr.hasAttribute('data-new') || tr.dataset.delete === '1';
                });
            },
            save: function () { return save(true); }
        };

        refresh();
    }

    document.addEventListener('DOMContentLoaded', function () {
        document.querySelectorAll('form.related-grid').forEach(initGrid);
    });

    function gridForms() {
        return Array.prototype.slice.call(document.querySelectorAll('form.related-grid')).filter(function (f) { return f.xpGrid; });
    }
    // ¿Hay filas de alguna grilla con cambios sin guardar?
    window.xpGridsDirty = function () {
        return gridForms().some(function (f) { return f.xpGrid.isDirty(); });
    };
    // Guarda en orden todas las grillas con cambios; resuelve true si todas quedaron guardadas.
    window.xpGridsSave = function () {
        var pending = gridForms().filter(function (f) { return f.xpGrid.isDirty(); });
        return pending.reduce(function (chain, f) {
            return chain.then(function (ok) { return ok ? f.xpGrid.save() : false; });
        }, Promise.resolve(true));
    };
    // Salir de la pantalla con filas editadas sin guardar: aviso nativo del navegador.
    window.addEventListener('beforeunload', function (event) {
        if (!window.xpGridLeaving && window.xpGridsDirty()) {
            event.preventDefault();
            event.returnValue = '';
        }
    });

    // "Editar grilla" abre la grilla en el detalle del padre; "Cancelar" descarta lo editado.
    document.addEventListener('click', function (e) {
        var open = e.target.closest('.grid-open');
        if (open) {
            var card = open.closest('.card');
            card.querySelector('.related-grid-editor').classList.remove('d-none');
            card.querySelector('.related-grid-readonly').classList.add('d-none');
            card.querySelectorAll('.grid-open').forEach(function (b) { b.classList.add('d-none'); });
            return;
        }
        if (e.target.closest('.grid-cancel')) {
            window.xpGridLeaving = true;
            window.location.reload();
        }
    });
})();

// Distribución de la pantalla (menú lateral / historial flotante). El valor
// inicial lo fija el script de base.html.twig; aquí se atienden los botones
// y el historial flotante. Solo se guarda en este navegador.
document.addEventListener('DOMContentLoaded', function () {
    var html = document.documentElement;
    var buttons = document.querySelectorAll('.xp-layout-options [data-xp-layout]');
    var side = document.querySelector('.xp-side-col');
    var tab = document.getElementById('xp-history-tab');
    var hoverOpened = false;
    function floating() {
        var m = html.getAttribute('data-xp-layout');
        return m === 'float-history' || m === 'bare';
    }

    function setOpen(open) {
        if (!side) {
            return;
        }
        side.classList.toggle('is-open', open);
        if (open) {
            html.setAttribute('data-xp-history-open', '');
        } else {
            html.removeAttribute('data-xp-history-open');
        }
    }

    function sync() {
        var mode = html.getAttribute('data-xp-layout') || '';
        buttons.forEach(function (b) {
            var on = b.getAttribute('data-xp-layout') === mode;
            b.classList.toggle('active', on);
            b.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
        if (side && (mode === 'float-history' || mode === 'bare')) {
            html.setAttribute('data-xp-has-history', '');
        } else {
            html.removeAttribute('data-xp-has-history');
        }
        hoverOpened = false;
        setOpen(false);
        syncRail(mode === 'no-menu' || mode === 'bare');
    }

    // Menú en columna de íconos: los submenús salen como panel flotante junto
    // al ícono y se cierran al hacer clic fuera. En el modo normal, el grupo
    // activo vuelve a quedar desplegado.
    var rail = false;
    function closeFlyouts() {
        document.querySelectorAll('aside.navbar-vertical .dropdown-menu.show').forEach(function (m) {
            m.classList.remove('show', 'xp-open');
            var t = m.parentElement.querySelector('.dropdown-toggle');
            if (t) { t.setAttribute('aria-expanded', 'false'); t.classList.remove('show'); }
        });
    }
    function syncRail(on) {
        rail = on;
        if (on) {
            closeFlyouts();
        } else {
            document.querySelectorAll('aside.navbar-vertical .nav-item.dropdown.active > .dropdown-menu').forEach(function (m) {
                m.classList.add('show');
                m.classList.remove('xp-open');
                m.style.top = '';
            });
        }
    }
    document.querySelectorAll('aside.navbar-vertical .nav-link').forEach(function (a) {
        var title = a.querySelector('.nav-link-title');
        if (title && !a.getAttribute('title')) { a.setAttribute('data-xp-title', title.textContent.trim()); }
        a.addEventListener('click', function () {
            if (!rail || !a.classList.contains('dropdown-toggle')) { return; }
            var menu = a.parentElement.querySelector('.dropdown-menu');
            // Bootstrap alterna "show" en su propio manejador; se ubica ya hecho.
            setTimeout(function () {
                document.querySelectorAll('aside.navbar-vertical .dropdown-menu.show').forEach(function (m) { if (m !== menu) { m.classList.remove('show', 'xp-open'); } });
                if (menu && menu.classList.contains('show')) {
                    menu.classList.add('xp-open');
                    var r = a.getBoundingClientRect();
                    menu.style.top = Math.max(8, Math.min(r.top, window.innerHeight - menu.offsetHeight - 8)) + 'px';
                }
            }, 0);
        });
    });
    document.addEventListener('click', function (event) {
        if (rail && !event.target.closest('aside.navbar-vertical')) { closeFlyouts(); }
    });

    buttons.forEach(function (b) {
        b.addEventListener('click', function (event) {
            // El menú de ajustes sigue abierto para poder probar las opciones.
            event.stopPropagation();
            var mode = b.getAttribute('data-xp-layout');
            if (html.getAttribute('data-xp-layout') === mode) {
                html.removeAttribute('data-xp-layout');
                localStorage.removeItem('xplaya-layout');
            } else {
                html.setAttribute('data-xp-layout', mode);
                localStorage.setItem('xplaya-layout', mode);
            }
            sync();
        });
    });

    if (tab) {
        tab.addEventListener('click', function (event) {
            event.stopPropagation();
            hoverOpened = false;
            setOpen(true);
        });
        // Al acercar el cursor a su ícono, el historial se asoma; si no se
        // hace clic en él, se repliega al sacar el cursor.
        // Con un pequeño retardo, para que no salte al pasar el cursor de largo.
        var hoverTimer = null;
        tab.addEventListener('mouseenter', function () {
            clearTimeout(hoverTimer);
            hoverTimer = setTimeout(function () {
                hoverOpened = true;
                setOpen(true);
            }, 200);
        });
        tab.addEventListener('mouseleave', function () { clearTimeout(hoverTimer); });
    }
    if (side) {
        side.addEventListener('mouseleave', function () {
            if (hoverOpened) {
                hoverOpened = false;
                setOpen(false);
            }
        });
        side.addEventListener('click', function () { hoverOpened = false; });
    }

    // Clic fuera del historial flotante, o Escape: se oculta.
    document.addEventListener('click', function (event) {
        if (!side || !side.classList.contains('is-open') || !floating()) {
            return;
        }
        if (side.contains(event.target) || (tab && tab.contains(event.target)) || event.target.closest('.modal, .modal-backdrop, .popover')) {
            return;
        }
        setOpen(false);
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && side && side.classList.contains('is-open') && floating()) {
            setOpen(false);
        }
    });

    sync();
});

// Casillas en tablas (listados, grillas): Mayús + clic marca o desmarca todo el
// tramo entre la última casilla tocada y esta, en la misma columna, hacia abajo
// o hacia arriba. Las filas intermedias toman el estado que quedó en la casilla clicada.
(function () {
    var anchors = new WeakMap();

    function columnOf(box) {
        var cell = box.closest('td');
        return cell ? cell.cellIndex : -1;
    }

    document.addEventListener('click', function (event) {
        var box = event.target;
        if (!box || box.type !== 'checkbox' || !box.closest('tbody') || box.disabled) {
            return;
        }
        var table = box.closest('table');
        var column = columnOf(box);
        if (!table || column < 0) {
            return;
        }

        var previous = anchors.get(table);
        if (event.shiftKey && previous && previous.column === column && previous.box !== box && table.contains(previous.box)) {
            var boxes = Array.prototype.slice.call(table.querySelectorAll('tbody tr')).map(function (tr) {
                var cell = tr.cells[column];
                var candidate = cell ? cell.querySelector('input[type=checkbox]') : null;
                return candidate && !candidate.disabled ? candidate : null;
            });
            var from = boxes.indexOf(previous.box);
            var to = boxes.indexOf(box);
            if (from !== -1 && to !== -1) {
                var low = Math.min(from, to);
                var high = Math.max(from, to);
                for (var i = low; i <= high; i++) {
                    if (boxes[i] && boxes[i].checked !== box.checked) {
                        boxes[i].checked = box.checked;
                        boxes[i].dispatchEvent(new Event('change', { bubbles: true }));
                    }
                }
            }
            // Evita que el navegador deje texto seleccionado por el Mayús + clic.
            if (window.getSelection) { window.getSelection().removeAllRanges(); }
        }
        anchors.set(table, { column: column, box: box });
    });
})();

// Listado de reglas automáticas: arrastrar dentro de un grupo (nunca entre
// grupos ni entre atómicas y eventuales, que corren en momentos distintos).
// "Aplicar orden" aparece en el título del grupo mientras el orden difiera del
// guardado; las flechas se ocultan entretanto porque descartarían lo arrastrado.
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('tbody[data-rule-group]').forEach(function (body) {
        var form = body.querySelector('[data-order-form]');
        function rows() { return Array.prototype.slice.call(body.querySelectorAll('tr[data-rule-id]')); }
        function order() { return rows().map(function (tr) { return tr.dataset.ruleId; }); }
        var saved = order().join();

        new Sortable(body, {
            handle: '.rule-drag-handle',
            draggable: 'tr[data-rule-id]',
            animation: 150,
            onMove: function (event) {
                return event.related.dataset.mode === event.dragged.dataset.mode;
            },
            onEnd: function () {
                var changed = order().join() !== saved;
                rows().forEach(function (tr, index) {
                    tr.querySelector('[data-rule-position]').textContent = index + 1;
                });
                body.querySelectorAll('[data-move-form]').forEach(function (move) {
                    move.classList.toggle('invisible', changed);
                });
                form.classList.toggle('d-none', !changed);
            }
        });

        form.addEventListener('submit', function () {
            form.querySelectorAll('input[name="ids[]"]').forEach(function (input) { input.remove(); });
            order().forEach(function (id) {
                var input = document.createElement('input');
                input.type = 'hidden';
                input.name = 'ids[]';
                input.value = id;
                form.appendChild(input);
            });
        });
    });
});

// Campo Sí/No mostrado como icono en listado y detalle: un clic lo enciende o
// apaga y lo guarda. Se muestra el valor que devuelve el servidor. Con
// data-value el botón envía siempre ese valor y con data-once sirve una vez
// (completar una tarea desde su fila).
document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-bool-toggle]');
    if (!button || button.disabled) {
        return;
    }
    event.preventDefault();
    button.disabled = true;

    var body = new URLSearchParams({
        _csrf_token: button.dataset.csrf,
        field: button.dataset.field,
        value: button.dataset.value || (button.getAttribute('aria-pressed') === 'true' ? '0' : '1'),
    });

    fetch(button.dataset.boolToggle, { method: 'POST', body: body, headers: { Accept: 'application/json' } })
        .then(function (response) {
            return response.json().catch(function () { return {}; }).then(function (data) {
                if (!response.ok || data.value === undefined) { throw new Error(data.error || button.dataset.error); }
                return data;
            });
        })
        .then(function (data) {
            // Una tabla con modo grilla guarda la fila completa: se recarga
            // para que la grilla no quede con el valor anterior.
            if (button.hasAttribute('data-reload')) {
                window.location.reload();
                return;
            }
            button.classList.toggle('is-on', data.value);
            button.setAttribute('aria-pressed', data.value ? 'true' : 'false');
            button.title = data.value ? button.dataset.on : button.dataset.off;
            var row = button.closest('.list-group-item');
            var badge = row && row.querySelector('[data-row-status]');
            if (badge && data.status) {
                badge.textContent = data.status.label;
                badge.style.background = data.status.color || '';
                badge.style.color = data.status.color ? '#fff' : '';
                button.title = data.status.label;
            }
            if (button.hasAttribute('data-once')) {
                button.removeAttribute('data-bool-toggle');
            }
            button.disabled = false;
        })
        .catch(function (error) {
            button.disabled = false;
            window.alert(error.message);
        });
});

// Padre polimórfico (tipo + registro, ver entity/_form_fields.html.twig): el
// buscador sigue al tipo elegido y el tipo solo se envía junto a un registro.
document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('[data-parent-link]').forEach(function (group) {
        var select = group.querySelector('[data-parent-type-select]');
        var typeValue = group.querySelector('[data-parent-type-value]');
        var record = typeValue.nextElementSibling;
        var display = group.querySelector('.relation-display');
        var search = group.querySelector('.relation-picker-search');
        var button = group.querySelector('[data-parent-search]');

        select.addEventListener('change', function () {
            typeValue.value = '';
            record.value = '';
            display.value = '';
            search.setAttribute('data-target-entity', select.value);
            button.disabled = select.value === '';
            typeValue.dispatchEvent(new Event('change', { bubbles: true }));
        });
        record.addEventListener('change', function () {
            typeValue.value = record.value === '' ? '' : select.value;
        });
    });
});
