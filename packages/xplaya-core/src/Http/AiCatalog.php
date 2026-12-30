<?php

declare(strict_types=1);

namespace Xplaya\Core\Http;

use Symfony\Component\HttpFoundation\Request;

/** What the AI picker offers, shared by the first steps and the settings screen. */
final class AiCatalog
{
    public const OTHER = '__otro';

    /** Provider => where its key is created and the models offered. */
    public const PROVIDERS = [
        'claude' => [
            'name' => 'Claude',
            'company' => 'Anthropic',
            'keyUrl' => 'https://platform.claude.com/settings/keys',
            'prefix' => 'sk-ant-',
            'models' => ['claude-sonnet-5-6' => 'Claude Sonnet 5.6 (recomendado)', 'claude-opus-5-6' => 'Claude Opus 5.6 (más capaz, mayor costo)'],
        ],
        'openrouter' => [
            'name' => 'OpenRouter',
            'company' => 'Modelos de varios proveedores',
            'keyUrl' => 'https://openrouter.ai/settings/keys',
            'prefix' => 'sk-or-',
            'models' => ['anthropic/claude-sonnet-5.6' => 'Claude Sonnet 5.6 (recomendado)', 'anthropic/claude-opus-5.6' => 'Claude Opus 5.6 (más capaz, mayor costo)', 'anthropic/claude-haiku-5.5' => 'Claude Haiku 5.5 (más económico)'],
        ],
    ];

    /** The model the picker sent for that provider, or null when the form has no picker. */
    public static function model(Request $request, string $provider): ?string
    {
        if (!$request->request->has('model_' . $provider)) {
            return null;
        }
        $model = (string) $request->request->get('model_' . $provider);

        return $model === self::OTHER ? trim((string) $request->request->get('model_other_' . $provider, '')) : $model;
    }
}
