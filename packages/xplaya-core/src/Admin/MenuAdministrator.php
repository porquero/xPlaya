<?php

declare(strict_types=1);

namespace Xplaya\Core\Admin;

use Xplaya\Core\Access\Contract\MenuGatewayInterface;

/**
 * The business logic behind creating/editing/deleting/moving items on
 * `/admin/menu` (B010) - what used to be handled as "SQL
 * a mano": crear un grupo nuevo, editar la etiqueta/ícono/requiresAdmin
 * de cualquier item, borrar un item, y mover un item 'entity'/'route'/
 * 'link' entre grupos (o de vuelta al nivel superior). Mismo molde que
 * `PermissionAdministrator`/`SchemaSynchronizer`: cero imports de Symfony
 * (regla 13), solo `MenuGatewayInterface` - toda validación que de otro
 * modo aparecería como un error SQL crudo, o como un menú roto en
 * silencio (ver delete()), pasa acá, en PHP, antes de que el gateway
 * corra una sola sentencia.
 *
 * `createLink()` agrega un cuarto `kind` de item, 'link', para
 * una URL cualquiera (interna, empezando con "/", o externa,
 * "http(s)://...") que no corresponde a ninguna entidad ni ruta de
 * Symfony - pensado para enlaces a herramientas externas o páginas que
 * el motor no sirve. A diferencia de 'entity'/'route' (donde
 * entityType/routeName son identidad congelada, ver updateItem()), la
 * URL de un 'link' SÍ es editable después de creado: no apunta a código
 * real, es dato que un admin puede necesitar corregir (typo, cambio de
 * destino).
 *
 * Deliberadamente NO cubre setVisible()/reorder(): esas dos ya
 * eran gateway puro, sin ninguna validación de negocio que mover acá -
 * MenuAdminToggleVisibleController y MenuAdminReorderController siguen
 * hablándole directo a MenuGatewayInterface, sin necesidad de este
 * agregado.
 */
final class MenuAdministrator
{
    public function __construct(
        private readonly MenuGatewayInterface $menu,
    ) {
    }

    /**
     * Una fila puntual, o \LogicException si no existe - mismo criterio
     * que PermissionAdministrator::findRole().
     *
     * @return array<string, mixed>
     */
    public function findItem(string $id): array
    {
        return $this->menu->findById($id)
            ?? throw new \LogicException(sprintf('No existe el item de menú "%s".', $id));
    }

    public function createGroup(string $labelDefault, string $icon, bool $requiresAdmin): void
    {
        $labelDefault = trim($labelDefault);
        $icon = trim($icon);

        if ($labelDefault === '') {
            throw new \InvalidArgumentException('La etiqueta no puede estar vacía.');
        }

        if ($icon === '') {
            throw new \InvalidArgumentException('El ícono no puede estar vacío.');
        }

        $this->menu->createGroup($labelDefault, $icon, $requiresAdmin);
    }

    /**
     * Un link personalizado nuevo: 'kind' = 'link', al final del
     * nivel superior, visible - mismo lugar de aterrizaje que
     * createGroup()/appendEntityItem(), se mueve a un grupo después desde
     * el mismo selector "mover a grupo" que ya usan 'entity'/'route'.
     */
    public function createLink(string $labelDefault, string $icon, bool $requiresAdmin, string $url): void
    {
        $labelDefault = trim($labelDefault);
        $icon = trim($icon);
        $url = $this->normalizeUrl($url);

        if ($labelDefault === '') {
            throw new \InvalidArgumentException('La etiqueta no puede estar vacía.');
        }

        if ($icon === '') {
            throw new \InvalidArgumentException('El ícono no puede estar vacío.');
        }

        $this->menu->createLink($labelDefault, $icon, $requiresAdmin, $url);
    }

    /**
     * Los campos de presentación que un item ya creado puede seguir
     * cambiando sin afectar su identidad (mismo criterio que regla 11
     * aplica a un campo de entidad): nunca kind, parentId (ver
     * moveToGroup()), entityType/routeName ni labelKey - la URL es la
     * única excepción (ver el docblock de la clase): solo se
     * valida y se pasa al gateway cuando el item es un 'link'; para
     * cualquier otro kind, $url se ignora aunque venga cargado (el
     * formulario de edición no lo muestra fuera de 'link').
     */
    public function updateItem(string $id, string $labelDefault, string $icon, bool $requiresAdmin, ?string $url = null): void
    {
        $item = $this->findItem($id);

        $labelDefault = trim($labelDefault);
        $icon = trim($icon);

        if ($labelDefault === '') {
            throw new \InvalidArgumentException('La etiqueta no puede estar vacía.');
        }

        if ($icon === '') {
            throw new \InvalidArgumentException('El ícono no puede estar vacío.');
        }

        $url = $item['kind'] === 'link' ? $this->normalizeUrl($url ?? '') : null;

        $this->menu->updateItem($id, $labelDefault, $icon, $requiresAdmin, $url);
    }

    /**
     * Un grupo con hijos NO se borra ni en cascada ni sin más (a
     * diferencia de otros casos del sistema, que sí dejan huérfano un
     * campo o una relación que apunta a algo borrado): acá "huérfano" es peor - un item cuyo
     * parentId apunta a un grupo ya borrado desaparece de CUALQUIER
     * lado, sidebar y esta misma pantalla de administración incluidos,
     * porque PdoMenuGateway::nest() solo desciende a los hijos de un
     * grupo que SIGUE estando en la lista de filas no borradas. Un item
     * en ese estado no se podría ni mover ni volver a borrar desde la
     * UI - quedaría en la base para siempre sin que nadie lo vea. Por
     * eso acá se bloquea en vez de imitar ese criterio.
     */
    public function delete(string $id): void
    {
        $item = $this->findItem($id);

        if ($item['kind'] === 'group' && $this->hasChildren($id)) {
            throw new \InvalidArgumentException(
                'No se puede borrar un grupo que todavía tiene items adentro - moveelos o borralos primero.',
            );
        }

        $this->menu->delete($id);
    }

    /**
     * $groupId null vuelve el item al nivel superior. Un 'group' nunca
     * puede moverse (dos niveles nada más - un grupo siempre
     * vive en el nivel superior, no hay grupos dentro de grupos).
     */
    public function moveToGroup(string $id, ?string $groupId): void
    {
        $item = $this->findItem($id);

        if ($item['kind'] === 'group') {
            throw new \InvalidArgumentException('Un grupo no puede moverse (dos niveles nada más).');
        }

        if ($groupId !== null) {
            $target = $this->menu->findById($groupId);
            if ($target === null) {
                throw new \InvalidArgumentException(sprintf('No existe el grupo "%s".', $groupId));
            }

            if ($target['kind'] !== 'group') {
                throw new \InvalidArgumentException(sprintf('"%s" no es un grupo.', $groupId));
            }
        }

        $this->menu->moveToGroup($id, $groupId);
    }

    private function hasChildren(string $groupId): bool
    {
        foreach ($this->menu->findTree(includeHidden: true) as $row) {
            if ($row['id'] === $groupId) {
                return $row['children'] !== [];
            }
        }

        return false;
    }

    /**
     * Una URL interna (empieza con "/", resuelta contra este mismo
     * dominio) o externa ("http://"/"https://") - nada más se acepta,
     * para no terminar con un href roto o un "javascript:" colado en un
     * campo de texto libre.
     */
    private function normalizeUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '') {
            throw new \InvalidArgumentException('La URL no puede estar vacía.');
        }

        if (!str_starts_with($url, '/') && !preg_match('#^https?://#i', $url)) {
            throw new \InvalidArgumentException('La URL debe empezar con "/" (interna) o "http(s)://" (externa).');
        }

        return $url;
    }
}
