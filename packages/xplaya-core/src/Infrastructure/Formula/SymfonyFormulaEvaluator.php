<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Formula;

use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\SyntaxError;
use Xplaya\Core\Access\Contract\EntityGatewayInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\ExpressionEvaluatorInterface;
use Xplaya\Core\Access\Contract\FormulaEvaluatorInterface;
use Xplaya\Core\Access\Exception\FormulaException;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldDefinition;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Access\Meta\FieldVisibility;
use Xplaya\Core\Access\Meta\RelationType;
use Xplaya\Core\Access\RowMapper;

/**
 * Real implementation of FormulaEvaluatorInterface, wrapping
 * Symfony's ExpressionLanguage. Lives in Infrastructure, never in Access,
 * Schema or Admin, because it is the one place in this feature that
 * actually imports Symfony (regla 13, CLAUDE.md) - DataAccess and
 * Admin\SchemaSynchronizer only ever see the interface.
 *
 * A script is a sequence of "campo: expresión" lines (§parseLines below),
 * NOT one big multi-statement program - ExpressionLanguage itself has no
 * notion of statements or assignment, it evaluates exactly one expression
 * to exactly one value. The "one script sets many fields" ergonomics
 * Cristian asked for come from this class evaluating each line as its own
 * independent ExpressionLanguage call and collecting the results, not from
 * a bigger scripting language - which is deliberate: the security model
 * (§ComputedFieldFunctions) never has to grow to cover assignment,
 * sequencing or control flow, only ever more read-only functions.
 *
 * related(relationName): the one deliberate, documented exception to
 * "every read goes through DataAccess with the actor's own ACL".
 * A computed field is a business rule an administrator authored, not a
 * query the current actor is making - its result has to be the same
 * regardless of who triggered the create/update that ran it, exactly
 * like a database trigger would be. So related() reads the target row
 * with EntityGatewayInterface::fetchRow($table, $id, scope: null) -
 * "null scope" already means "no ACL predicate" in that interface, this
 * is not a bypass invented here, just a legitimate call with no
 * restriction - and maps it through RowMapper::toPayload() with every
 * Standard field marked readable. The one wall this can never cross is
 * RowMapper's own hardcoded `Internal => false`: a formula can no more
 * read passwordHash off a related User than a normal API payload can.
 *
 * Only BelongsTo and LinkParent relations resolve: both are backed by a
 * column already present on the record being written (Contact.accountId,
 * Task.parentType/parentId). HasMany/ManyToMany/
 * PolymorphicChildren are the reverse direction (a collection on the
 * OTHER side) and cannot be resolved from a single record's own columns -
 * a documented limitation, not a bug.
 *
 * B036: related($fieldName) ALSO resolves a campo Lista con entidad
 * fuente (B034, FieldDefinition::$enumSourceEntity) when $fieldName does
 * not match any declared RelationDefinition - conceptually it is the same
 * thing ("una referencia a otro registro"), just a different mechanism
 * (B034 fue creado a proposito para EVITAR el buscador modal de B004 en un
 * catalogo chico como Moneda). La diferencia mecanica: una relacion real
 * vive en `{relationName}Id`, mientras que un campo Lista-con-fuente YA ES
 * el id - no hay ninguna columna "Id" aparte que lo acompañe, asi que acá
 * se lee `record[$fieldName]` directo, sin sufijo. Este camino es lo que
 * permite que un "campo tipo Moneda" (B036) sea, por dentro, tres campos
 * comunes y una linea de formula -
 * `montoConvertido: related("montoMonedaId") ? monto * related("montoMonedaId")['tasaConversion'] : null`
 * (el ternario es obligatorio, no cosmetico - ver el docblock de
 * Admin\SchemaSynchronizer::addCurrencyField() para por que un `?? null`
 * liso no alcanza) - en vez de un FieldType nuevo con columnas propias.
 */
final class SymfonyFormulaEvaluator implements FormulaEvaluatorInterface, ExpressionEvaluatorInterface
{
    private const RELATION_ID_SUFFIX = 'Id';
    private const RELATION_TYPE_SUFFIX = 'Type';

    private readonly ExpressionLanguage $language;

    public function __construct(
        private readonly EntityGatewayInterface $gateway,
        private readonly EntityMetaProviderInterface $entities,
        private readonly RowMapper $mapper,
    ) {
        $this->language = new ExpressionLanguage(null, [new ComputedFieldFunctions()]);

        // Aparte del provider: necesita cerrar sobre $this->resolveRelated(),
        // y el evaluator de una funcion registrada recibe siempre el mismo
        // array $values que se le paso a evaluate() - por eso
        // resolveRelated() viaja adentro de $values bajo una clave propia
        // en vez de vivir en un provider sin estado.
        $this->language->register(
            'related',
            static fn (): string => throw new \LogicException('related() is not compilable - evaluate() only.'),
            static fn (array $values, string $relationName): ?array => ($values['__related'])($relationName),
        );

        // currentUser() exists only for a field's default expression: it needs
        // the person saving, who is not part of the record. lookup() exists
        // there and in automation rules. Anywhere else they are an error, not
        // a silent null.
        $this->language->register(
            'currentUser',
            static fn (): string => throw new \LogicException('currentUser() is not compilable - evaluate() only.'),
            static function (array $values): string {
                $userId = $values['__currentUser'] ?? null;
                if ($userId === null) {
                    throw new FormulaException('currentUser() solo se puede usar en el valor por defecto de un campo.');
                }

                return $userId;
            },
        );
        $this->language->register(
            'lookup',
            static fn (): string => throw new \LogicException('lookup() is not compilable - evaluate() only.'),
            static function (array $values, string $entity, array $filters, ?string $field = null): mixed {
                $lookup = $values['__lookup'] ?? null;
                if ($lookup === null) {
                    throw new FormulaException('lookup() solo se puede usar en el valor por defecto de un campo y en las reglas.');
                }

                return $lookup($entity, $filters, $field);
            },
        );

        // previous() and target() exist only for automation rules: they read
        // the change that triggered the rule, which travels in $values like
        // related()'s resolver does. In an entity formula there is no such
        // change, and asking for one is an error rather than a silent null.
        foreach (['previous' => '__previous', 'target' => '__target'] as $function => $key) {
            $this->language->register(
                $function,
                static fn (): string => throw new \LogicException(sprintf('%s() is not compilable - evaluate() only.', $function)),
                static function (array $values, string $field) use ($function, $key): mixed {
                    $source = $values[$key] ?? null;
                    if ($source === null) {
                        throw new FormulaException(sprintf('%s() solo se puede usar en una regla automática.', $function));
                    }

                    return $source[$field] ?? null;
                },
            );
        }
    }

    /**
     * One expression, one value: what an automation rule needs for a
     * condition, an adjustment or an assignment. See ExpressionEvaluatorInterface.
     *
     * @param array<string, mixed> $record
     * @param array{previous?: array<string, mixed>, target?: array<string, mixed>, created?: array<string, string>, currentUserId?: string, lookup?: \Closure(string, array<string, mixed>, ?string): mixed} $context
     */
    public function evaluateExpression(string $expression, EntityMeta $meta, array $record, array $context = []): mixed
    {
        try {
            return $this->language->evaluate($expression, [
                ...$record,
                'created' => $context['created'] ?? [],
                '__related' => fn (string $relationName): ?array => $this->resolveRelated($meta, $record, $relationName),
                '__previous' => $context['previous'] ?? null,
                '__target' => $context['target'] ?? null,
                '__currentUser' => $context['currentUserId'] ?? null,
                '__lookup' => $context['lookup'] ?? null,
            ]);
        } catch (FormulaException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new FormulaException(sprintf('Expresión "%s" de "%s": %s', $expression, $meta->name, $e->getMessage()), previous: $e);
        }
    }

    public function validateExpression(string $expression, EntityMeta $meta): void
    {
        try {
            $this->language->parse($expression, [...$this->referenceableFieldNames($meta), 'id', 'created']);
        } catch (SyntaxError $e) {
            throw new FormulaException(sprintf('Expresión "%s" de "%s": %s', $expression, $meta->name, $e->getMessage()), previous: $e);
        }
    }

    public function evaluate(string $script, EntityMeta $meta, array $record): array
    {
        $computed = [];

        foreach ($this->parseLines($script) as [$lineNumber, $fieldName, $expression]) {
            try {
                $value = $this->language->evaluate($expression, [
                    ...$record,
                    '__related' => fn (string $relationName): ?array => $this->resolveRelated($meta, $record, $relationName),
                ]);
            } catch (FormulaException $e) {
                throw $e;
            } catch (\Throwable $e) {
                throw new FormulaException(sprintf(
                    'Línea %d ("%s") de la fórmula de "%s": %s',
                    $lineNumber,
                    $fieldName,
                    $meta->name,
                    $e->getMessage(),
                ), previous: $e);
            }

            $computed[$fieldName] = $value;
            // Un campo ya calculado queda visible para la siguiente línea -
            // mismo comportamiento que tiene el Formula de
            // EspoCRM dentro de un mismo guardado.
            $record[$fieldName] = $value;
        }

        return $computed;
    }

    public function validate(string $script, EntityMeta $meta): void
    {
        $names = $this->referenceableFieldNames($meta);

        foreach ($this->parseLines($script) as [$lineNumber, $fieldName, $expression]) {
            $field = $meta->fieldByLogicalName($fieldName);
            if ($field === null || $field->visibility === FieldVisibility::Internal) {
                throw new FormulaException(sprintf(
                    'Línea %d: "%s" no es un campo de "%s".',
                    $lineNumber,
                    $fieldName,
                    $meta->name,
                ));
            }

            try {
                $this->language->parse($expression, $names);
            } catch (SyntaxError $e) {
                throw new FormulaException(sprintf(
                    'Línea %d ("%s"): %s',
                    $lineNumber,
                    $fieldName,
                    $e->getMessage(),
                ), previous: $e);
            }
        }
    }

    /**
     * Un script es una lista de entradas "campoLógico: expresión". Cada entrada
     * empieza en una línea con ese formato; las líneas siguientes continúan la
     * expresión mientras queden paréntesis sin cerrar o la línea no abra una
     * entrada nueva, así una expresión larga puede escribirse en varias líneas.
     * Líneas vacías y las que empiezan con "#" se ignoran; un mismo campo no
     * puede aparecer dos veces - las dos cosas son errores de guardado
     * (validate()), no silenciosos.
     *
     * @return array<int, array{0: int, 1: string, 2: string}> [línea, campo, expresión]
     */
    private function parseLines(string $script): array
    {
        /** @var list<array{0: int, 1: string, 2: string}> $entries */
        $entries = [];

        foreach (preg_split('/\r\n|\r|\n/', $script) as $index => $rawLine) {
            $lineNumber = $index + 1;
            $line = trim($rawLine);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $last = count($entries) - 1;
            $startsEntry = preg_match('/^[A-Za-z_][A-Za-z0-9_]*\s*:/', $line) === 1;

            if ($last >= 0 && (!$startsEntry || self::openParentheses($entries[$last][2]) > 0)) {
                $entries[$last][2] .= "\n" . $line;
                continue;
            }

            if (!$startsEntry) {
                throw new FormulaException(sprintf(
                    'Línea %d: falta ":" - el formato es "campo: expresión".',
                    $lineNumber,
                ));
            }

            [$fieldName, $expression] = explode(':', $line, 2);
            $entries[] = [$lineNumber, trim($fieldName), trim($expression)];
        }

        $result = [];
        $seen = [];
        foreach ($entries as [$lineNumber, $fieldName, $expression]) {
            if ($expression === '') {
                throw new FormulaException(sprintf('Línea %d: "campo: expresión" incompleta.', $lineNumber));
            }

            if (isset($seen[$fieldName])) {
                throw new FormulaException(sprintf('El campo "%s" aparece más de una vez en el script.', $fieldName));
            }
            $seen[$fieldName] = true;

            $result[] = [$lineNumber, $fieldName, $expression];
        }

        return $result;
    }

    /** Parentheses opened and not yet closed, ignoring any inside quoted text. */
    private static function openParentheses(string $expression): int
    {
        $depth = 0;
        $quote = null;
        $length = strlen($expression);
        for ($i = 0; $i < $length; $i++) {
            $char = $expression[$i];
            if ($quote !== null) {
                if ($char === '\\') {
                    $i++;
                } elseif ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === "'" || $char === '"') {
                $quote = $char;
            } elseif ($char === '(') {
                $depth++;
            } elseif ($char === ')') {
                $depth--;
            }
        }

        return $depth;
    }

    /**
     * Internal (passwordHash, isAdmin) fields never become referenceable
     * in una expresión - la misma pared que RowMapper::toPayload() aplica
     * de salida, acá aplicada de entrada: ni siquiera se puede ESCRIBIR
     * una fórmula que los mencione, mucho menos leerlos vía related().
     *
     * @return array<int, string>
     */
    private function referenceableFieldNames(EntityMeta $meta): array
    {
        return array_values(array_map(
            static fn (FieldDefinition $f): string => $f->logicalName,
            array_filter($meta->fields, static fn (FieldDefinition $f): bool => $f->visibility !== FieldVisibility::Internal),
        ));
    }

    /**
     * Resolves related("a") or a path of hops related("a.b"): each hop is read
     * from the record the previous one returned. A hop may be a belongsTo, a
     * linkParent, a Lista field with a source entity, or a hasOne (the other
     * side of a one-to-one, found through the foreign key it holds).
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>|null
     */
    private function resolveRelated(EntityMeta $meta, array $record, string $relationName): ?array
    {
        $currentMeta = $meta;
        $currentRecord = $record;
        $row = null;

        foreach (explode('.', $relationName) as $hop) {
            [$row, $currentMeta] = $this->resolveHop($currentMeta, $currentRecord, $hop, $relationName);
            if ($row === null || $currentMeta === null) {
                return null;
            }
            $currentRecord = $row;
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $record
     * @return array{0: ?array<string, mixed>, 1: ?EntityMeta} the payload row and the meta of its entity
     */
    private function resolveHop(EntityMeta $meta, array $record, string $relationName, string $fullPath): array
    {
        $relation = $meta->relation($relationName);

        if ($relation !== null && $relation->type === RelationType::HasOne) {
            $targetMeta = $this->entities->has($relation->targetEntity) ? $this->entities->get($relation->targetEntity) : null;
            $counterpart = $relation->counterpartName !== null ? $targetMeta?->relation($relation->counterpartName) : null;
            $ownId = $record['id'] ?? null;
            if ($targetMeta === null || $counterpart === null || $ownId === null) {
                throw new FormulaException(sprintf('related("%s"): no se puede resolver la relación hasOne "%s".', $fullPath, $relationName));
            }

            $rows = $this->gateway->fetchRows($targetMeta->table, null, [$targetMeta->columnFor($counterpart->name . self::RELATION_ID_SUFFIX) => (string) $ownId], [], 1, 0);
            if ($rows === []) {
                return [null, null];
            }

            return [$this->mapper->toPayload($targetMeta, $rows[0], $targetMeta->securableFieldNames()), $targetMeta];
        }

        if ($relation !== null) {
            $targetEntityName = match ($relation->type) {
                RelationType::BelongsTo => $relation->targetEntity,
                RelationType::LinkParent => $record[$relationName . self::RELATION_TYPE_SUFFIX] ?? null,
                default => throw new FormulaException(sprintf(
                    'related("%s"): la relación es de tipo "%s" - solo belongsTo, hasOne y linkParent se pueden leer '
                    . 'desde una fórmula, porque son las únicas que resuelven por una columna que el '
                    . 'registro ya trae al momento de escribirse.',
                    $relationName,
                    $relation->type->value,
                )),
            };

            $targetId = $record[$relationName . self::RELATION_ID_SUFFIX] ?? null;
        } else {
            // B036: sin relación declarada con ese nombre, ¿es un campo
            // Lista con entidad fuente (B034)? Ver el docblock de la clase
            // para la diferencia mecánica con el caso de arriba - acá el
            // propio campo YA es el id, sin sufijo "Id".
            $field = $meta->fieldByLogicalName($relationName);
            if ($field === null || $field->type !== FieldType::Enum || $field->enumSourceEntity === null) {
                throw new FormulaException(sprintf(
                    'related("%s"): "%s" no es una relación ni un campo Lista con entidad fuente de "%s".',
                    $relationName,
                    $relationName,
                    $meta->name,
                ));
            }

            $targetEntityName = $field->enumSourceEntity;
            $targetId = $record[$relationName] ?? null;
        }

        if ($targetId === null || $targetEntityName === null || $targetEntityName === '') {
            return [null, null];
        }

        if (!$this->entities->has($targetEntityName)) {
            throw new FormulaException(sprintf(
                'related("%s"): apunta a la entidad "%s", que no existe.',
                $relationName,
                $targetEntityName,
            ));
        }

        $targetMeta = $this->entities->get($targetEntityName);

        // scope: null = sin predicado de ACL, deliberado (ver docblock de
        // la clase) - EntityGatewayInterface ya trata null como "sin
        // restricción", no es un caso especial inventado acá.
        $row = $this->gateway->fetchRow($targetMeta->table, (string) $targetId, null);
        if ($row === null) {
            return [null, null];
        }

        return [$this->mapper->toPayload($targetMeta, $row, $targetMeta->securableFieldNames()), $targetMeta];
    }
}
