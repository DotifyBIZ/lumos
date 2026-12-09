<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\View;

/**
 * A page body is a list of blocks, each an array with a "type":
 *
 *   heading    level (2-4), text
 *   paragraph  html: inline formatting only, see Html::clean()
 *   list       ordered, items: inline formatting each
 *   quote      html, cite
 *   button     label, url
 *   html       html, written only by people with content.html
 *
 * clean() keeps what the editor sent only in these shapes, so what is stored
 * is safe to show. render() draws each block with the template
 * blocks/<type>.php; a theme overrides one by shipping its own.
 */
final class Blocks
{
    public const TYPES = ['heading', 'paragraph', 'list', 'quote', 'button', 'html'];

    /**
     * @param list<string>|null $keptHtml null when the author may write raw HTML; otherwise
     *                                    the html blocks already on the page, which they may keep or move but not change
     * @return list<array<string, mixed>>
     */
    public static function clean(mixed $input, ?array $keptHtml): array
    {
        if (!is_array($input) || !array_is_list($input)) {
            throw new ValidationException(['blocks' => 'The content could not be read. Reload the page and try again.']);
        }
        $blocks = [];
        foreach ($input as $block) {
            $type = is_array($block) ? ($block['type'] ?? null) : null;
            if (!is_array($block) || !in_array($type, self::TYPES, true)) {
                throw new ValidationException(['blocks' => 'The content could not be read. Reload the page and try again.']);
            }
            $clean = self::block($type, $block, $keptHtml);
            if ($clean !== null) {
                $blocks[] = ['type' => $type] + $clean;
            }
        }

        return $blocks;
    }

    /**
     * Blocks were cleaned when saved, so templates print their HTML fields as they are.
     *
     * @param list<array<string, mixed>> $blocks
     */
    public static function render(array $blocks, View $view): string
    {
        $html = '';
        foreach ($blocks as $block) {
            if (in_array($block['type'] ?? null, self::TYPES, true)) {
                $html .= $view->insert('blocks/' . $block['type'], ['block' => $block]);
            }
        }

        return $html;
    }

    /**
     * The block's fields without its type, or null when it is empty and is left out.
     *
     * @param array<mixed>      $block
     * @param list<string>|null $keptHtml
     * @return array<string, mixed>|null
     */
    private static function block(string $type, array $block, ?array $keptHtml): ?array
    {
        switch ($type) {
            case 'heading':
                $level = $block['level'] ?? 2;

                return self::filled([
                    'level' => is_int($level) && $level >= 2 && $level <= 4 ? $level : 2,
                    'text' => self::text($block['text'] ?? ''),
                ], 'text');
            case 'paragraph':
                return self::filled(['html' => Html::clean(self::raw($block['html'] ?? ''))], 'html');
            case 'list':
                $items = is_array($block['items'] ?? null) ? $block['items'] : [];
                $items = array_values(array_filter(
                    array_map(static fn (mixed $item): string => Html::clean(self::raw($item)), $items),
                    static fn (string $item): bool => $item !== '',
                ));

                return $items === [] ? null : ['ordered' => ($block['ordered'] ?? false) === true, 'items' => $items];
            case 'quote':
                $html = Html::clean(self::raw($block['html'] ?? ''));

                return self::filled(['html' => $html, 'cite' => self::text($block['cite'] ?? '')], 'html');
            case 'button':
                $label = self::text($block['label'] ?? '');
                $url = self::text($block['url'] ?? '');
                if ($label === '' && $url === '') {
                    return null;
                }
                $safe = Html::url($url);
                if ($label === '' || $safe === null) {
                    throw new ValidationException([
                        'blocks' => 'A button needs a label and a link: a web address, an email link or a path on this site.',
                    ]);
                }

                return ['label' => $label, 'url' => $safe];
            default:
                $html = trim(self::raw($block['html'] ?? ''));
                if (!mb_check_encoding($html, 'UTF-8')) {
                    throw new ValidationException(['blocks' => 'The content could not be read. Reload the page and try again.']);
                }
                if ($html !== '' && $keptHtml !== null && !in_array($html, $keptHtml, true)) {
                    throw new ValidationException(['blocks' => 'Only people allowed to add raw HTML can add or change HTML blocks.']);
                }

                return self::filled(['html' => $html], 'html');
        }
    }

    /**
     * The raw HTML of each html block, for clean()'s $keptHtml.
     *
     * @param list<array<string, mixed>> $blocks
     * @return list<string>
     */
    public static function htmlOf(array $blocks): array
    {
        $html = [];
        foreach ($blocks as $block) {
            if (($block['type'] ?? null) === 'html' && is_string($block['html'] ?? null)) {
                $html[] = $block['html'];
            }
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>|null
     */
    private static function filled(array $fields, string $required): ?array
    {
        return $fields[$required] === '' ? null : $fields;
    }

    /** One line of plain text: runs of white space, line breaks included, become one space. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? trim((string) preg_replace('/\s+/u', ' ', $value)) : '';
    }

    private static function raw(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
