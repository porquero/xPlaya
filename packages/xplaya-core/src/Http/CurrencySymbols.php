<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\UserContext;
use Xplaya\Core\Admin\SystemSettingsAdministrator;

/**
 * El símbolo y el código de la moneda con que se muestra cada monto en modo
 * vista. Un monto con selector usa la moneda elegida en su registro; si no
 * hay ninguna, la moneda base del sistema. El "…Convertido" está siempre en
 * la moneda base.
 */
final class CurrencySymbols
{
    private const FALLBACK_SYMBOL = '$';

    /** @var array<string, array{symbol: string, code: string}|null> */
    private array $cache = [];

    public function __construct(
        private readonly DataAccessInterface $dataAccess,
        private readonly SystemSettingsAdministrator $settings,
    ) {
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, array{symbol: string, code: string}>> posición de la fila => campo de monto => moneda
     */
    public function forRows(EntityMeta $meta, array $rows, UserContext $actor): array
    {
        $selectors = NumberFields::currencyFieldOf($meta);
        $money = array_keys(array_filter(NumberFields::of($meta), static fn (string $kind): bool => $kind === NumberFields::MONEY));
        if ($money === []) {
            return [];
        }

        $base = $this->baseCurrency($actor);

        $result = [];
        foreach ($rows as $position => $row) {
            foreach ($money as $name) {
                $selector = $selectors[$name] ?? null;
                $currencyId = $selector !== null ? ($row[$selector] ?? null) : null;
                $currency = is_string($currencyId) && $currencyId !== '' ? $this->currency($currencyId, $actor) : null;

                $result[$position][$name] = $currency ?? $base;
            }
        }

        return $result;
    }

    /** @return array<string, array{symbol: string, code: string}> */
    public function forRow(EntityMeta $meta, array $row, UserContext $actor): array
    {
        return $this->forRows($meta, [$row], $actor)[0] ?? [];
    }

    /** @return array{symbol: string, code: string} */
    private function baseCurrency(UserContext $actor): array
    {
        $id = $this->settings->getBaseCurrencyId();

        return ($id !== null ? $this->currency($id, $actor) : null) ?? ['symbol' => self::FALLBACK_SYMBOL, 'code' => ''];
    }

    /** @return array{symbol: string, code: string}|null */
    private function currency(string $id, UserContext $actor): ?array
    {
        if (!array_key_exists($id, $this->cache)) {
            try {
                $row = $this->dataAccess->find('Moneda', $id, $actor);
                if ($row === null) {
                    return $this->cache[$id] = null;
                }
                $code = trim((string) ($row['codigo'] ?? ''));
                $symbol = trim((string) ($row['simbolo'] ?? ''));
                $this->cache[$id] = ['symbol' => $symbol !== '' ? $symbol : ($code !== '' ? $code . ' ' : self::FALLBACK_SYMBOL), 'code' => $code];
            } catch (\Throwable) {
                $this->cache[$id] = null;
            }
        }

        return $this->cache[$id];
    }
}
