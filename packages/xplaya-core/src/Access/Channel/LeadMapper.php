<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

use Xplaya\Core\Access\Meta\EntityMeta;
use Xplaya\Core\Access\Meta\FieldFormat;

/** Turns the answers of a form into the fields of the destination entity. */
final class LeadMapper
{
    /** Meta's own question names, used unless the administrator mapped them otherwise. */
    private const STANDARD = ['full_name' => 'name', 'phone_number' => 'phone', 'email' => 'email'];

    /** A question as typed or as Meta names it: "¿Tu patente?" and "tu_patente" are the same one. */
    public static function questionKey(string $question): string
    {
        $key = str_replace(['¿', '?', '¡', '!', ':'], '', mb_strtolower(trim($question)));

        return trim((string) preg_replace('/[\s_]+/u', '_', $key), '_');
    }

    /**
     * @param array<string, string> $answers question => answer
     * @param array<string, string> $context formId, platform, campaign, ad
     * @return array<string, string> logical field name => value; only what has a value
     */
    public function map(LeadConfig $config, EntityMeta $meta, array $answers, array $context = []): array
    {
        $questions = [];
        foreach ($config->questions as $question => $field) {
            $questions[self::questionKey($question)] = $field;
        }
        $fields = LeadFields::of($meta);

        $data = [];
        $own = [];
        $names = [];
        $lines = [];
        foreach ($answers as $question => $answer) {
            $key = self::questionKey((string) $question);
            $answer = trim($answer);
            if ($answer === '') {
                continue;
            }
            $lines[] = $question . ': ' . $answer;
            $target = $questions[$key] ?? null;
            // A question pointing to the field of the name, phone or email stands for that data.
            $piece = $target === null
                ? self::STANDARD[$key] ?? null
                : (array_search($target, array_intersect_key($config->fields, array_flip(self::STANDARD)), true) ?: null);
            if ($piece !== null) {
                $data[$piece] ??= $answer;
            } elseif ($target !== null) {
                $own[$target] ??= $answer;
            } elseif ($key === 'first_name' || $key === 'last_name') {
                $names[$key] = $answer;
            }
        }
        if (!isset($data['name']) && $names !== []) {
            $data['name'] = trim(($names['first_name'] ?? '') . ' ' . ($names['last_name'] ?? ''));
        }
        if (isset($data['phone'])) {
            $data['phone'] = PhoneNumber::normalize($data['phone'], $config->countryCode);
        }

        foreach (['formId' => 'Formulario', 'campaign' => 'Campaña', 'ad' => 'Anuncio', 'platform' => 'Plataforma'] as $key => $label) {
            if (($context[$key] ?? '') !== '') {
                $lines[] = $label . ': ' . $context[$key];
            }
        }
        $data['detail'] = implode("\n", $lines);
        $data['campaign'] = ($context['campaign'] ?? '') !== '' ? $context['campaign'] : ($context['ad'] ?? '');
        $data['origin'] = $config->values['originForm'] ?? '';
        $data['status'] = $config->values['statusNew'] ?? '';

        foreach ($config->fields as $piece => $name) {
            if (isset($data[$piece])) {
                $own[$name] = $data[$piece];
            }
        }
        $values = [];
        foreach ($own as $name => $answer) {
            $field = $fields[$name] ?? null;
            if ($field === null) {
                continue;
            }
            if ($field->format === FieldFormat::Phone) {
                $answer = PhoneNumber::normalize($answer, $config->countryCode);
            }
            $value = LeadFields::fit($field, $answer);
            if ($value !== null) {
                $values[$name] = $value;
            }
        }

        return $values;
    }
}
