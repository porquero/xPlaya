<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Meta;

use Xplaya\Core\Access\Query\QueryCriteria;

/**
 * One field of an entity, and the ONE place the camelCase (logical) /
 * snake_case (physical column) split lives - matching EspoCRM, where the
 * ORM/API/metadata speak camelCase (`creditLimit`) and the database column
 * stays snake_case (`credit_limit`).
 *
 * $logicalName is what role_permission_field.field, i18n dictionary keys,
 * QueryCriteria filters/orderBy keys, and DataAccess's create()/update()
 * payloads all use from now on. $column is a persistence-layer detail -
 * only Infrastructure/Persistence and this class itself should ever read
 * it. Nothing else in `core/` should hardcode a snake_case name again.
 *
 * @api
 */
final class FieldDefinition
{
    public function __construct(
        public readonly string $logicalName,
        public readonly string $column,
        public readonly FieldType $type,
        public readonly FieldVisibility $visibility = FieldVisibility::Standard,
        public readonly bool $nullable = true,
        /**
         * Whether this field holds personal data about an identifiable
         * person, in the data-protection sense.
         *
         * This is a SEPARATE axis from permissions and the two must not be
         * conflated: it does not make a field harder to read, and a field
         * being readable says nothing about whether it is personal. It
         * exists so the system can answer "what personal data do we hold
         * about this person" and "erase it", governed by its own role
         * permission - exactly how EspoCRM separates Data Privacy from
         * CRUD and field-level access.
         */
        public readonly bool $isPersonalData = false,
        /**
         * Solo tiene sentido cuando $type === FieldType::String - null en
         * cualquier otro caso, forzado por
         * Admin\SchemaSynchronizer::addField(). Ver FieldFormat para qué
         * cambia (widget, render de detalle, validación al guardar) y qué
         * no (almacenamiento: sigue siendo el mismo VARCHAR de siempre).
         */
        public readonly ?FieldFormat $format = null,
        /**
         * Solo tiene sentido cuando $type === FieldType::Enum, y solo para
         * un campo ADMINISTRADO (con fila en `field_definition`) - vacío
         * para cualquier otro tipo, y también vacío para un `Enum`
         * hardcodeado en código (Task.status, User.userType) o para uno
         * administrado sin ningún valor cargado todavía en su catálogo. Un
         * `Enum` con esta lista vacía se comporta como texto libre
         * (Http\EntityFormFields::build() cae al widget genérico) - ver
         * FieldEnumOption.
         *
         * @var array<int, FieldEnumOption>
         */
        public readonly array $enumOptions = [],
        /**
         * "Requerido": una regla de NEGOCIO, deliberadamente separada de
         * $nullable. $nullable describe la columna física - lo que la
         * base de datos exige - y solo cambia vía el motor de NOT NULL de
         * Admin\SchemaSynchronizer::editField(), que ya no se expone en
         * ninguna pantalla de administración. $required
         * es lo que un administrador decide y puede cambiar en cualquier
         * momento sin tocar el DDL - "que description sea obligatorio en
         * el futuro (o no)" sin que eso implique una migración de columna.
         * Access\RowMapper::toColumns() es quien la hace cumplir, así que
         * cubre tanto el formulario web como la API externa (ambos
         * convergen en DataAccess::create()/update()) - nunca la base de
         * datos, que puede seguir siendo anulable aunque $required sea
         * true.
         */
        public readonly bool $required = false,
        /**
         * Valor de respaldo de negocio para cuando $required es true y el
         * payload llega vacío/ausente - NO es un DEFAULT de columna: nunca
         * pasa por addColumn()/modifyColumn(), así que puede existir incluso
         * en tipos que jamás podrían tener un DEFAULT real en MySQL/MariaDB
         * (Texto largo) o que no se validan contra ningún catálogo (Lista).
         * null aquí, con $required en true, significa "sin respaldo": un
         * payload vacío se rechaza en vez de completarse en silencio.
         */
        public readonly ?string $requiredDefault = null,
        /**
         * Nombre de OTRA entidad de la que este campo `Enum` saca sus
         * opciones EN VIVO (B034, lookup dinámico contra sus registros) -
         * mutuamente excluyente con $enumOptions de arriba:
         * Schema\DbEntityMetaProvider nunca puebla los dos a la vez para el
         * mismo campo, así que un consumidor que ya chequea
         * `$enumOptions !== []` para el catálogo estático no necesita
         * chequear esto también para saber que no hay catálogo cargado.
         * Solo tiene sentido cuando $type === FieldType::Enum, igual que
         * $enumOptions - y, como ese, vacío para un Enum hardcodeado en
         * código.
         *
         * A diferencia del catálogo estático, esta clase no resuelve
         * ninguna opción por su cuenta (sigue sin hacer I/O, ver el
         * docblock de Http\EntityFormFields) - el controlador de turno
         * (EntityCreatePageController/EntityEditPageController) es quien
         * consulta esto y arma las opciones en vivo, con el actor real,
         * mismo patrón que ya usan para assignedUserId/$assignableUsers.
         * Va al final del constructor (como $requiredDefault) en vez de
         * junto a $enumOptions, a propósito - todo *Definition de código
         * (AccountDefinition, TaskDefinition, etc.) y DbEntityMetaProvider
         * llaman a este constructor posicionalmente, así que insertar un
         * parámetro nuevo en el medio correría $required/$requiredDefault
         * un lugar sin que ningún error lo avise.
         */
        public readonly ?string $enumSourceEntity = null,
        /**
         * B035: solo tiene sentido cuando $format === FieldFormat::Link -
         * null en cualquier otro caso, forzado por Admin\SchemaSynchronizer::
         * addField() (que también rechaza un Link SIN plantilla: a
         * diferencia de $format, esta es obligatoria para todo campo nuevo).
         * NULL en un campo Link es el único caso legítimo después de creado
         * - cualquier fila `Link` (antes "Url") sembrada antes de B035, que
         * cada consumidor trata como LinkTemplate::Url (ver el docblock de
         * FieldFormat). Ver LinkTemplate para qué cambia según la plantilla
         * elegida: el link que arma el detalle (mailto:/tel:/https:.../
         * wa.me/) y la validación al guardar.
         */
        public readonly ?LinkTemplate $linkTemplate = null,
        /**
         * Expresión regular (sin delimitadores, ej. `^[A-Z]{2}\d{6}$`) que
         * un valor PRESENTE debe cumplir para guardarse - solo tiene
         * sentido cuando $type es String o Text (Admin\SchemaSynchronizer::
         * addField() lo valida, y también rechaza un patrón que no
         * compila como regex antes de guardarlo, para no descubrir un
         * patrón roto recién en el primer intento de guardado de un
         * registro). Ortogonal a $format: un campo puede tener los dos a
         * la vez (Access\RowMapper::toColumns() aplica ambas
         * validaciones), o el patrón solo, sin ningún $format - la forma
         * genérica de "validar el formato de ingreso" para cualquier
         * campo de texto, más allá de los formatos ya canjeados
         * (Teléfono/Correo/Link) que traen su propia validación
         * incorporada.
         */
        public readonly ?string $validationPattern = null,
        /**
         * B044: texto de ayuda opcional para este campo - puro texto de UI,
         * sin ningun efecto en validacion/almacenamiento (a diferencia de
         * $format/$linkTemplate/$validationPattern, que si condicionan que
         * valor vale). Cuando no es null/vacio, el formulario de alta/edicion
         * de un registro (Http\EntityFormFields::build(), cualquier tipo de
         * campo - no solo String/Text) agrega un icono "?" al lado de la
         * etiqueta que, al hacer click, muestra este texto - Access\RowMapper
         * nunca lo lee, no participa de toColumns(). A diferencia de
         * $linkTemplate/$validationPattern (congelados para siempre tras
         * crear el campo, regla 11), este SI se puede editar despues desde
         * /admin/schema/.../fields/{field}/edit
         * (Admin\SchemaSynchronizer::editField()) - es metadata cosmetica
         * pura, sin ninguna implicancia de esquema/datos que justifique
         * congelarla.
         */
        public readonly ?string $helpText = null,
        /**
         * B045: solo tiene sentido cuando $type === FieldType::Date - null
         * en cualquier otro tipo, forzado por Admin\SchemaSynchronizer::
         * addField(). Ver Access\Meta\DatePrecision para qué decide (el
         * widget del formulario - `<input type="date">` vs. `<input
         * type="month">`, Http\EntityFormFields::build() - y qué tan
         * preciso es el texto mostrado en listado/detalle,
         * DateDisplayFormat::render() vs. renderMonthYear()) y qué NO
         * (almacenamiento: las dos precisiones comparten la misma columna
         * DATE). NULL en un campo Date es el único caso legítimo DESPUÉS
         * de creado - todo Date nuevo nace con un valor explícito, Full
         * por defecto si el administrador no eligió nada - y se trata
         * como Full en todos los consumidores.
         *
         * Congelada para siempre tras crear el campo, mismo motivo que
         * $linkTemplate/$validationPattern (ver el docblock del enum):
         * field_edit.html.twig no la ofrece.
         */
        public readonly ?DatePrecision $datePrecision = null,
        /**
         * Expresión (mismo lenguaje que las fórmulas, más currentUser() y
         * lookup()) que calcula el valor por defecto de un registro NUEVO:
         * precarga el formulario de alta y completa el campo cuando el alta
         * no lo trae (por ejemplo, desde la API). Un valor puesto por la
         * persona siempre gana. Aplica a cualquier tipo de campo y se puede
         * editar en cualquier momento. Va al final del constructor por el
         * mismo motivo que los parámetros de arriba.
         */
        public readonly ?string $defaultExpression = null,
        /**
         * "Solo lectura" para las personas y las integraciones externas: el
         * formulario muestra el campo sin poder editarlo y un guardado que
         * intente escribirlo se rechaza. El sistema (fórmulas, reglas
         * automáticas) sí lo puede escribir, así que sirve para campos que
         * el sistema calcula o mantiene. Es un eje aparte de $computed (que
         * nadie escribe a mano, ni siquiera una regla) y de los permisos de
         * rol. Va al final del constructor por el mismo motivo que los
         * parámetros de arriba.
         */
        public readonly bool $readOnly = false,
        /**
         * Convierte un campo Lista en una paleta de botones de acción: su
         * valor es la lista (separada por comas) de las acciones que ESTE
         * registro ofrece, tomadas del catálogo del campo, y este es el
         * nombre del campo donde se guarda la que la persona elige. Quien
         * elige una acción escribe solo ese campo de respuesta, que solo
         * acepta una de las acciones ofrecidas y, una vez escrito, ya no
         * cambia. Es el único campo de botones de una entidad que apunta a
         * un destino dado. Va al final del constructor por el mismo motivo
         * que los parámetros de arriba.
         */
        public readonly ?string $actionsTarget = null,
        /**
         * Las columnas de un campo Matriz (solo para $type === Matrix): cada
         * fila del valor es un mapa de nombre de columna a valor. Congeladas
         * tras crear el campo, igual que el tipo. Va al final del constructor
         * por el mismo motivo que los parámetros de arriba.
         *
         * @var list<MatrixColumn>
         */
        public readonly array $matrixColumns = [],
        /**
         * Una matriz que funciona como botones de acción: cada fila es una
         * acción (código, etiqueta, y las columnas extra que quiera el
         * administrador) y la fila con `seleccionado` en sí es la respuesta.
         * Solo tiene sentido en $type === Matrix. Una vez elegida una
         * acción, la elección ya no cambia. Va al final del constructor por
         * el mismo motivo que los parámetros de arriba.
         */
        public readonly bool $matrixActions = false,
    ) {
    }

    /** The matrix columns the engine works with: the declared ones plus, for action buttons, the audience. */
    public function effectiveMatrixColumns(): array
    {
        return MatrixColumn::effective($this->matrixColumns, $this->matrixActions);
    }
}
