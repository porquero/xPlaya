# 132 — Totales en el registro padre (campos de agregación)

Pedido: mantener en un registro padre el total de sus líneas (suma, cuenta o promedio) cuando una línea se crea, se edita o se borra.

## Cómo se resuelve

Una acción nueva de regla, `sumToParent`, en vez de un tipo de campo nuevo: el total sigue siendo un campo numérico común del padre (se puede hacer de solo lectura), y la regla lo mantiene.

```json
{"type": "sumToParent", "relation": "orden", "source": "total", "field": "subTotal"}
```

- `relation`: la relación «pertenece a» de la línea hacia su padre.
- `source`: el campo numérico de la línea que se suma. `field`: el campo numérico del padre donde se escribe.
- `function` (opcional): `sum` (por defecto), `count` (sin `source`) o `avg`.
- Cada vez **recalcula desde los registros** (suma de todas las líneas que apuntan a ese padre, la que cambió incluida), nunca suma o resta una diferencia: editar o borrar una línea no puede dejar el total descuadrado.
- Escribe en el padre como el sistema, así que funciona aunque el campo sea de solo lectura; el guardado del padre vuelve a correr su fórmula (por ejemplo, IVA y total sobre el subtotal) y sus propias reglas.

## Dos reglas por entidad hija

Una `afterCreateOrUpdate` y otra `afterDelete`, ambas en modo **atómico** (una regla eventual de borrado solo puede crear registros), con la misma acción. Se configuran en la pantalla de reglas (botón `sumToParent`) o con Setup IA (`defineRule`).

## Recorrer solo algunos registros

`forEachRelated` admite `"where"`: una fórmula leída contra cada registro de la relación; solo se visitan los que la cumplen (por ejemplo `"where": "ganada"`).

## Qué no hace

- Una línea que **cambia de padre** recalcula el nuevo padre, pero no el anterior; si se necesita, se agrega una segunda acción con la relación anterior o se evita cambiar el padre.
- No agrega filtros (sumar solo líneas de cierto estado): se resuelve con otra regla o con un informe.

## Piezas

`Access/Automation/{ActionType,RuleAction,AutomationRuleParser,AutomationRuleValidator,ActionRunner}.php` (`sumToParent()`), `Resources/views/admin/automations/form.html.twig`, `Resources/setup_ia/prompt-contexto.md`, `database/migraciones/132-total-en-el-padre.sql` (solo etiquetas).
