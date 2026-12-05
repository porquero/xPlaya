<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Help;

/**
 * The text of a step as HTML. Everything is escaped first, and only then are
 * the three marks of the minimal Markdown turned into tags - so the output
 * can only ever contain <strong>, <em> and <code> from what was written,
 * never markup the author typed.
 */
final class HelpText
{
    public static function toHtml(string $text): string
    {
        $html = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        // Code first, so what is inside backticks is left alone by the other two.
        $parts = preg_split('/(`[^`\n]+`)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 1) {
                $parts[$i] = '<code>' . substr($part, 1, -1) . '</code>';
                continue;
            }
            $part = preg_replace('/\*\*([^*\n]+)\*\*/u', '<strong>$1</strong>', $part) ?? $part;
            $parts[$i] = preg_replace('/(?<![*\w])\*([^*\n]+)\*(?![*\w])/u', '<em>$1</em>', $part) ?? $part;
        }

        return implode('', $parts);
    }
}
