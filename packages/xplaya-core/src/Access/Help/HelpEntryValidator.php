<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Help;

use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Contract\HelpGatewayInterface;

/**
 * The one set of rules for help content, shared by the editing screen and the
 * seed importer so a file and a screen can never disagree about what is valid.
 * It reports every problem it finds, each with the entry it belongs to, rather
 * than stopping at the first.
 *
 * It looks at the shape of an entry as read from YAML; whether the key is
 * free, or the entry may be replaced, is the caller's business.
 */
final class HelpEntryValidator
{
    public const KEY_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public const MAX_KEY_LENGTH = 60;

    public const MAX_TITLE_LENGTH = 150;

    public const MAX_SUMMARY_LENGTH = 300;

    public const MAX_STEPS = 30;

    public const MAX_STEP_TEXT_LENGTH = 500;

    public const MAX_ROLES = 30;

    public const MAX_ENTRY_CONTEXTS = 40;

    public const MAX_ORDER = 1000000;

    private const KNOWN_FIELDS = ['key', 'version', 'title', 'summary', 'roles', 'contexts', 'sort_order', 'next', 'steps'];

    /** @var list<string> */
    private readonly array $specialContexts;

    /** @param list<string> $specialContexts Contexts that belong to no entity ("Dashboard.home"); the administration screens are always added. */
    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly HelpGatewayInterface $help,
        array $specialContexts = HelpContextKey::DEFAULT_SPECIAL,
    ) {
        $this->specialContexts = array_values(array_unique([...$specialContexts, ...AdminHelpContexts::all()]));
    }

    /**
     * @param list<string> $nextKeys     The keys "next" may point to.
     * @param bool         $requireVersion A seed file must say which version an entry is.
     */
    public function validate(mixed $raw, array $nextKeys, bool $requireVersion): ValidatedHelp
    {
        if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
            return new ValidatedHelp(null, null, ['Cada entrada debe ser un conjunto de campos (clave: valor).']);
        }

        $issues = [];
        $key = $raw['key'] ?? null;
        $label = is_string($key) && $key !== '' ? sprintf('Ayuda "%s": ', $key) : 'Ayuda sin clave: ';

        foreach (array_diff(array_keys($raw), self::KNOWN_FIELDS) as $unknown) {
            $issues[] = $label . sprintf('el campo "%s" no existe (los válidos: %s).', $unknown, implode(', ', self::KNOWN_FIELDS));
        }

        $keyValue = $this->key($key, $label, $issues);
        $title = $this->line($raw['title'] ?? null, 'title', self::MAX_TITLE_LENGTH, true, $label, $issues);
        $summary = $this->line($raw['summary'] ?? '', 'summary', self::MAX_SUMMARY_LENGTH, false, $label, $issues);
        $roles = $this->roles($raw['roles'] ?? [], $label, $issues);
        $entryContexts = $this->contexts($raw['contexts'] ?? [], 'contexts', $label, $issues);
        $sortOrder = $this->sortOrder($raw['sort_order'] ?? 0, $label, $issues);
        $next = $this->next($raw['next'] ?? null, $keyValue, $nextKeys, $label, $issues);
        $steps = $this->steps($raw['steps'] ?? null, $label, $issues);
        $version = $this->version($raw['version'] ?? null, $requireVersion, $label, $issues);

        if ($issues !== []) {
            return new ValidatedHelp(null, $version, $issues);
        }

        return new ValidatedHelp(
            new HelpEntry('', (string) $keyValue, (string) $title, (string) $summary, $roles, $entryContexts, $steps, $sortOrder, $next, HelpEntry::ORIGIN_CUSTOM, null, 0, true),
            $version,
            [],
        );
    }

    /** @param list<string> $issues */
    private function key(mixed $key, string $label, array &$issues): ?string
    {
        if (!is_string($key) || $key === '') {
            $issues[] = $label . 'falta la clave ("key").';

            return null;
        }
        if (strlen($key) > self::MAX_KEY_LENGTH || preg_match(self::KEY_PATTERN, $key) !== 1) {
            $issues[] = $label . sprintf('la clave debe tener solo letras minúsculas, números y guiones, sin guiones sobrantes, hasta %d caracteres.', self::MAX_KEY_LENGTH);

            return null;
        }

        return $key;
    }

    /** @param list<string> $issues */
    private function line(mixed $value, string $field, int $max, bool $required, string $label, array &$issues): ?string
    {
        if ($value === null || $value === '') {
            if ($required) {
                $issues[] = $label . sprintf('falta "%s".', $field);
            }

            return $required ? null : '';
        }
        if (!is_string($value)) {
            $issues[] = $label . sprintf('"%s" debe ser texto.', $field);

            return null;
        }
        $value = trim($value);
        if ($value === '' && $required) {
            $issues[] = $label . sprintf('falta "%s".', $field);

            return null;
        }
        if (str_contains($value, "\n") || str_contains($value, "\r")) {
            $issues[] = $label . sprintf('"%s" debe ser una sola línea.', $field);

            return null;
        }
        if (mb_strlen($value) > $max) {
            $issues[] = $label . sprintf('"%s" admite hasta %d caracteres.', $field, $max);

            return null;
        }

        return $value;
    }

    /**
     * @param list<string> $issues
     * @return list<string>
     */
    private function roles(mixed $value, string $label, array &$issues): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            $issues[] = $label . '"roles" debe ser una lista de ids de rol, por ejemplo [role-admin, role-cashier].';

            return [];
        }
        if (count($value) > self::MAX_ROLES) {
            $issues[] = $label . sprintf('"roles" admite hasta %d roles.', self::MAX_ROLES);

            return [];
        }
        $ids = [];
        foreach ($value as $id) {
            if (!is_string($id) || $id === '') {
                $issues[] = $label . 'cada rol de "roles" debe ser el id de un rol.';

                return [];
            }
            $ids[] = $id;
        }
        $ids = array_values(array_unique($ids));
        foreach (array_diff($ids, $this->help->existingRoleIds($ids)) as $missing) {
            $issues[] = $label . sprintf('el rol "%s" no existe (se usa el id del rol, por ejemplo role-admin).', $missing);
        }

        return $ids;
    }

    /**
     * @param list<string> $issues
     * @return list<string>
     */
    private function contexts(mixed $value, string $field, string $label, array &$issues): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value) || !array_is_list($value)) {
            $issues[] = $label . sprintf('"%s" debe ser una lista, por ejemplo [Dashboard.home].', $field);

            return [];
        }
        if (count($value) > self::MAX_ENTRY_CONTEXTS) {
            $issues[] = $label . sprintf('"%s" admite hasta %d contextos.', $field, self::MAX_ENTRY_CONTEXTS);

            return [];
        }
        $contexts = [];
        foreach ($value as $context) {
            if (!is_string($context) || !$this->checkContext($context, $label, $issues)) {
                if (!is_string($context)) {
                    $issues[] = $label . sprintf('cada contexto de "%s" debe ser texto.', $field);
                }
                continue;
            }
            $contexts[] = $context;
        }

        return array_values(array_unique($contexts));
    }

    /** @param list<string> $issues */
    private function checkContext(string $context, string $label, array &$issues): bool
    {
        if (in_array($context, $this->specialContexts, true)) {
            return true;
        }
        $parsed = HelpContextKey::parse($context);
        if ($parsed === null) {
            $issues[] = $label . sprintf('el contexto "%s" no tiene la forma Entidad.vista (vistas: list, edit, detail o *) ni es un contexto especial (%s).', $context, implode(', ', array_filter($this->specialContexts, static fn (string $c): bool => !str_starts_with($c, 'Admin.'))));

            return false;
        }
        if (!$this->entities->has($parsed[0])) {
            $issues[] = $label . sprintf('el contexto "%s" nombra una entidad que no existe: "%s".', $context, $parsed[0]);

            return false;
        }

        return true;
    }

    /** @param list<string> $issues */
    private function sortOrder(mixed $value, string $label, array &$issues): int
    {
        if (!is_int($value) || abs($value) > self::MAX_ORDER) {
            $issues[] = $label . sprintf('"sort_order" debe ser un número entero entre -%d y %d.', self::MAX_ORDER, self::MAX_ORDER);

            return 0;
        }

        return $value;
    }

    /**
     * @param list<string> $nextKeys
     * @param list<string> $issues
     */
    private function next(mixed $value, ?string $key, array $nextKeys, string $label, array &$issues): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value)) {
            $issues[] = $label . '"next" debe ser la clave de otra ayuda.';

            return null;
        }
        if ($value === $key) {
            $issues[] = $label . '"next" no puede apuntar a la misma ayuda.';

            return null;
        }
        if (!in_array($value, $nextKeys, true)) {
            $issues[] = $label . sprintf('"next" apunta a "%s", que no existe.', $value);

            return null;
        }

        return $value;
    }

    /**
     * @param list<string> $issues
     * @return list<HelpStep>
     */
    private function steps(mixed $value, string $label, array &$issues): array
    {
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            $issues[] = $label . 'faltan los pasos ("steps"): una lista con al menos uno.';

            return [];
        }
        if (count($value) > self::MAX_STEPS) {
            $issues[] = $label . sprintf('"steps" admite hasta %d pasos.', self::MAX_STEPS);

            return [];
        }
        $steps = [];
        foreach ($value as $i => $step) {
            $n = $i + 1;
            if (!is_array($step) || array_is_list($step)) {
                $issues[] = $label . sprintf('el paso %d debe tener "text" y, si quieres, "context".', $n);
                continue;
            }
            foreach (array_diff(array_keys($step), ['text', 'context']) as $unknown) {
                $issues[] = $label . sprintf('el paso %d tiene un campo que no existe: "%s".', $n, $unknown);
            }
            $text = $step['text'] ?? null;
            if (!is_string($text) || trim($text) === '') {
                $issues[] = $label . sprintf('al paso %d le falta "text".', $n);
                continue;
            }
            if (mb_strlen($text) > self::MAX_STEP_TEXT_LENGTH) {
                $issues[] = $label . sprintf('el texto del paso %d admite hasta %d caracteres.', $n, self::MAX_STEP_TEXT_LENGTH);
                continue;
            }
            $context = $step['context'] ?? null;
            if ($context !== null) {
                if (!is_string($context)) {
                    $issues[] = $label . sprintf('el contexto del paso %d debe ser texto.', $n);
                    continue;
                }
                if (!$this->checkContext($context, $label . sprintf('(paso %d) ', $n), $issues)) {
                    continue;
                }
            }
            $steps[] = new HelpStep(trim($text), $context);
        }

        return $steps;
    }

    /** @param list<string> $issues */
    private function version(mixed $value, bool $required, string $label, array &$issues): ?int
    {
        if ($value === null) {
            if ($required) {
                $issues[] = $label . 'falta "version" (un número entero desde 1).';
            }

            return null;
        }
        if (!is_int($value) || $value < 1) {
            $issues[] = $label . '"version" debe ser un número entero desde 1.';

            return null;
        }

        return $value;
    }
}
