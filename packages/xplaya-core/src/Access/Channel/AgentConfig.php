<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Channel;

/** How the automatic agent answers the messages. */
final class AgentConfig
{
    public const DEFAULT_MODEL = 'claude-haiku-5-5';
    public const DEFAULT_EFFORT = 'low';
    public const EFFORTS = ['low', 'medium', 'high', 'xhigh', 'max', 'off'];
    public const DEFAULT_DAILY_LIMIT = 200;
    public const DEFAULT_DISCLOSURE = 'Te responde un asistente automático.';

    /** What the instructions box starts with, by locale. */
    private const TEMPLATE_ES = <<<'MD'
## El negocio
- Nombre: [completa: nombre del negocio]
- Qué ofrece: [completa: productos o servicios, uno por línea]
- Dónde atiende: [completa: dirección o zona de cobertura]
- Horario de atención: [completa: días y horas]

## Cómo responder
- Tono: cercano y breve, tratando de tú.
- Saluda y averigua primero qué necesita la persona.

## Qué averiguar
- Nombre
- Teléfono o correo para contactarla
- [completa: otro dato que necesites]

## Precios
- [completa: precios que puede informar, o escribe «No informar precios»]

## Preguntas frecuentes
- [completa: pregunta] → [completa: respuesta]

## Cuándo derivar a una persona
- Pide hablar con alguien, reclama o quiere agendar.
- [completa: otros casos]
MD;

    private const TEMPLATE_EN = <<<'MD'
## The business
- Name: [fill in: business name]
- What it offers: [fill in: products or services, one per line]
- Where it serves: [fill in: address or area]
- Opening hours: [fill in: days and times]

## How to answer
- Tone: friendly and brief.
- Greet and first find out what the person needs.

## What to find out
- Name
- Phone or email to contact them
- [fill in: any other data you need]

## Prices
- [fill in: prices it may give, or write "Do not give prices"]

## Frequent questions
- [fill in: question] → [fill in: answer]

## When to hand off to a person
- They ask for someone, complain or want to book.
- [fill in: other cases]
MD;

    public static function template(string $locale): string
    {
        return str_starts_with($locale, 'en') ? self::TEMPLATE_EN : self::TEMPLATE_ES;
    }

    /** The template saved without any change is the same as no instructions. */
    public static function isUntouchedTemplate(string $instructions): bool
    {
        $text = trim(str_replace("\r\n", "\n", $instructions));

        return $text === trim(str_replace("\r\n", "\n", self::TEMPLATE_ES))
            || $text === trim(str_replace("\r\n", "\n", self::TEMPLATE_EN));
    }

    public static function hasBlanks(string $instructions): bool
    {
        return str_contains($instructions, '[completa:') || str_contains($instructions, '[fill in:');
    }

    public function __construct(
        public readonly string $instructions = '',
        public readonly string $model = self::DEFAULT_MODEL,
        public readonly string $effort = self::DEFAULT_EFFORT,
        public readonly int $dailyLimit = self::DEFAULT_DAILY_LIMIT,
        public readonly string $notifyUserId = '',
        public readonly string $disclosure = self::DEFAULT_DISCLOSURE,
    ) {
    }

    /** @param array<mixed> $data */
    public static function fromArray(array $data): self
    {
        $text = static fn (string $key, string $default): string => is_string($data[$key] ?? null) ? $data[$key] : $default;

        return new self(
            $text('instructions', ''),
            $text('model', self::DEFAULT_MODEL),
            $text('effort', self::DEFAULT_EFFORT),
            is_int($data['dailyLimit'] ?? null) ? $data['dailyLimit'] : self::DEFAULT_DAILY_LIMIT,
            $text('notifyUserId', ''),
            $text('disclosure', self::DEFAULT_DISCLOSURE),
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public function isReady(): bool
    {
        return trim($this->instructions) !== '';
    }
}
