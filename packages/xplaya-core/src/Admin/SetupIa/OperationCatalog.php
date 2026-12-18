<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin\SetupIa;

/**
 * La lista cerrada de operaciones que un plan puede pedir, con el tipo de
 * cada argumento. Cualquier operación fuera de este catálogo se rechaza: el
 * plan es salida de un modelo de lenguaje, así que el ejecutor solo debe
 * poder llegar a lo que está enumerado acá.
 *
 * Tipos de argumento: 'string', 'bool', 'list' (arreglo de valores
 * secuencial) y 'map' (arreglo asociativo).
 */
final class OperationCatalog
{
    /**
     * @var array<string, array{required: array<string, string>, optional: array<string, string>}>
     */
    private const OPERATIONS = [
        'createEntity' => [
            'required' => ['name' => 'string', 'table' => 'string'],
            'optional' => ['label' => 'string', 'labelPlural' => 'string', 'ownScope' => 'bool', 'teamScope' => 'bool', 'editableByDefault' => 'bool'],
        ],
        'enableCustomization' => [
            'required' => ['name' => 'string'],
            'optional' => [],
        ],
        'addField' => [
            'required' => ['entity' => 'string', 'name' => 'string', 'column' => 'string', 'type' => 'string'],
            'optional' => [
                'nullable' => 'bool', 'default' => 'string', 'personalData' => 'bool', 'label' => 'string',
                'labelPlural' => 'string', 'helpText' => 'string', 'linkTemplate' => 'string',
                'validationPattern' => 'string', 'datePrecision' => 'string', 'extraColumns' => 'string',
                'autonumberPrefix' => 'string', 'autonumberPad' => 'string', 'autonumberStart' => 'string',
            ],
        ],
        'addCurrencyField' => [
            'required' => ['entity' => 'string', 'baseName' => 'string', 'baseColumn' => 'string'],
            'optional' => ['label' => 'string', 'labelPlural' => 'string', 'required' => 'bool', 'requiredDefault' => 'string', 'personalData' => 'bool', 'helpText' => 'string'],
        ],
        'addEnumValue' => [
            'required' => ['entity' => 'string', 'field' => 'string', 'value' => 'string', 'label' => 'string'],
            'optional' => [],
        ],
        'setFieldEnumSource' => [
            'required' => ['entity' => 'string', 'field' => 'string', 'sourceEntity' => 'string'],
            'optional' => [],
        ],
        'setFieldActions' => [
            'required' => ['entity' => 'string', 'field' => 'string'],
            'optional' => ['responseField' => 'string'],
        ],
        'setFieldRequired' => [
            'required' => ['entity' => 'string', 'field' => 'string', 'required' => 'bool'],
            'optional' => ['requiredDefault' => 'string'],
        ],
        'setFieldReadOnly' => [
            'required' => ['entity' => 'string', 'field' => 'string', 'readOnly' => 'bool'],
            'optional' => [],
        ],
        'setFieldDefaultExpression' => [
            'required' => ['entity' => 'string', 'field' => 'string', 'expression' => 'string'],
            'optional' => [],
        ],
        'setFieldDependencies' => [
            'required' => ['entity' => 'string', 'rules' => 'list'],
            'optional' => [],
        ],
        'createRelation' => [
            'required' => ['manyEntity' => 'string', 'oneEntity' => 'string', 'belongsToName' => 'string', 'hasManyName' => 'string', 'fkColumn' => 'string'],
            'optional' => [],
        ],
        'createOneToOneRelation' => [
            'required' => ['manyEntity' => 'string', 'oneEntity' => 'string', 'belongsToName' => 'string', 'hasManyName' => 'string', 'fkColumn' => 'string'],
            'optional' => [],
        ],
        'createManyToManyRelation' => [
            'required' => ['entityA' => 'string', 'nameOnA' => 'string', 'entityB' => 'string', 'nameOnB' => 'string', 'viaTable' => 'string'],
            'optional' => [],
        ],
        'setEntityFormula' => [
            'required' => ['entity' => 'string', 'script' => 'string'],
            'optional' => [],
        ],
        'addAutomationRule' => [
            'required' => ['entity' => 'string', 'name' => 'string', 'event' => 'string', 'conditions' => 'list', 'actions' => 'list'],
            'optional' => ['executionMode' => 'string', 'schedule' => 'string', 'repeatPolicy' => 'string'],
        ],
        'definePrintTemplate' => [
            'required' => ['entity' => 'string', 'name' => 'string', 'body' => 'string'],
            'optional' => ['header' => 'string', 'footer' => 'string', 'paperSize' => 'string', 'orientation' => 'string', 'fileName' => 'string'],
        ],
        'defineReport' => [
            'required' => ['entity' => 'string', 'name' => 'string', 'chart' => 'string', 'measures' => 'list'],
            'optional' => [
                'groupBy' => 'string', 'groupGranularity' => 'string', 'seriesBy' => 'string', 'seriesGranularity' => 'string',
                'filters' => 'map', 'periodField' => 'string', 'format' => 'string', 'measureFormats' => 'map', 'levels' => 'list',
            ],
        ],
        'defineDashboard' => [
            'required' => ['name' => 'string', 'panels' => 'list'],
            'optional' => ['roles' => 'list'],
        ],
        'placeReport' => [
            'required' => ['report' => 'string', 'entity' => 'string', 'destination' => 'string'],
            'optional' => [],
        ],
        'setListColumns' => [
            'required' => ['entity' => 'string', 'columns' => 'list'],
            'optional' => ['widths' => 'map'],
        ],
        'setSmallListColumns' => [
            'required' => ['entity' => 'string', 'columns' => 'list'],
            'optional' => ['widths' => 'map'],
        ],
        'setDetailLayout' => [
            'required' => ['entity' => 'string', 'rows' => 'list'],
            'optional' => [],
        ],
        'setSmallDetailLayout' => [
            'required' => ['entity' => 'string', 'rows' => 'list'],
            'optional' => [],
        ],
        'addEntityToModule' => [
            'required' => ['entity' => 'string'],
            'optional' => [],
        ],
    ];

    public static function has(string $op): bool
    {
        return isset(self::OPERATIONS[$op]);
    }

    /** @return array<int, string> */
    public static function names(): array
    {
        return array_keys(self::OPERATIONS);
    }

    /** @return array<string, string> argumento => tipo */
    public static function required(string $op): array
    {
        return self::OPERATIONS[$op]['required'] ?? [];
    }

    /** @return array<string, string> argumento => tipo */
    public static function optional(string $op): array
    {
        return self::OPERATIONS[$op]['optional'] ?? [];
    }
}
