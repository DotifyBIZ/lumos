<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\Content\Blocks;
use Dotify\Lumos\Content\Html;
use Dotify\Lumos\Content\Icons;
use Dotify\Lumos\Content\Menus;
use Dotify\Lumos\Content\Palette;
use Dotify\Lumos\Content\SiteStyle;
use Dotify\Lumos\Content\Styles;
use Dotify\Lumos\Content\Types;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * Turns an Elementor layout (_elementor_data, as the exporter sends it) into a
 * Lumos layout (ADR 0003). Sections, columns, inner sections and the widgets
 * Lumos has come across with their styles per device: spacing, backgrounds,
 * borders, shadows, colours and type, the kit's global colours and fonts
 * resolved. Flexbox and grid containers become containers, nested as deep as
 * they were. A widget Lumos lacks becomes a "missing" block that
 * keeps its place and name, and is counted, so the report says what to build.
 *
 * Every style value is checked against Styles before it is kept, so a value
 * Lumos cannot draw is left out rather than making the page unreadable.
 *
 * @phpstan-type Node array<string, mixed>
 * @phpstan-type Image array{id: int, src: string, width: int|null, height: int|null, alt: string}
 */
final class Elementor
{
    /** Elementor's column gaps, drawn as padding inside each column. */
    private const GAPS = ['no' => '0px', 'narrow' => '5px', 'default' => '10px', 'extended' => '15px', 'wide' => '20px', 'wider' => '30px'];

    /** A setting's name per device: the base name, then its tablet and phone variants. */
    private const DEVICES = ['desktop' => '', 'tablet' => '_tablet', 'mobile' => '_mobile'];

    private const UNITS = ['px', '%', 'em', 'rem', 'vh', 'vw'];

    /** Elementor's vertical positions, as flex alignment. */
    private const POSITIONS = [
        'top' => 'flex-start', 'middle' => 'center', 'center' => 'center', 'bottom' => 'flex-end',
        'stretch' => 'stretch', 'flex-start' => 'flex-start', 'flex-end' => 'flex-end',
    ];

    /** Button sizes, as Elementor pads them when the button sets no padding of its own. */
    /** Network => the Font Awesome icon Elementor draws it with, and the address it links to; a social link matches the icon first. */
    private const NETWORKS = [
        'facebook' => ['/fa-facebook/', '#^https?://([^/]+\.)?(facebook\.com|fb\.com|fb\.me)(/|$)#i'],
        'instagram' => ['/fa-instagram/', '#^https?://([^/]+\.)?instagram\.com(/|$)#i'],
        'x' => ['/fa-(square-)?(x-)?twitter|fa-x\b/', '#^https?://([^/]+\.)?(twitter\.com|x\.com)(/|$)#i'],
        'linkedin' => ['/fa-linkedin/', '#^https?://([^/]+\.)?linkedin\.com(/|$)#i'],
        'youtube' => ['/fa-youtube/', '#^https?://([^/]+\.)?(youtube\.com|youtu\.be)(/|$)#i'],
        'tiktok' => ['/fa-tiktok/', '#^https?://([^/]+\.)?tiktok\.com(/|$)#i'],
        'email' => ['/fa-envelope/', '/^mailto:/i'],
        'phone' => ['/fa-phone|fa-mobile/', '/^tel:/i'],
    ];

    /** Where an icon box puts its icon, as Elementor wrote it before logical directions and after. */
    private const POSITIONS_BESIDE = ['top' => 'top', 'block-start' => 'top', 'left' => 'left', 'inline-start' => 'left',
        'right' => 'right', 'inline-end' => 'right'];

    private const BUTTON_SIZES = ['xs' => '10px 20px', 'sm' => '12px 24px', 'md' => '15px 30px', 'lg' => '20px 40px', 'xl' => '25px 50px'];

    /** The font size of each button size, which Elementor applies when the button's typography sets none. */
    private const BUTTON_FONTS = ['xs' => '13px', 'sm' => '15px', 'md' => '16px', 'lg' => '18px', 'xl' => '20px'];

    /** The kit's button style => the button widget's own setting, which a button that sets none of its own takes. */
    private const KIT_BUTTON = [
        'button_text_color' => 'button_text_color', 'button_background_color' => 'button_background_color',
        'button_hover_text_color' => 'hover_color', 'button_hover_background_color' => 'button_background_hover_color',
        'button_border_border' => 'border_border', 'button_border_width' => 'border_width', 'button_border_color' => 'border_color',
        'button_border_radius' => 'border_radius', 'button_padding' => 'text_padding',
    ];

    /** The type the kit's own style is checked as: SiteStyle's parts. */
    private const KIT = 'kit';

    /** @var array<string, int> widgets without a Lumos block yet, by Elementor's name, with how many there were */
    public array $missing = [];

    /** A YouTube video's address: watch, youtu.be, embed, shorts or live; the id is its first group. */
    private const YOUTUBE = '~^https?://(?:www\.|m\.)?(?:youtube(?:-nocookie)?\.com/(?:watch\?(?:[^#]*&)?v=|embed/|shorts/|live/)'
        . '|youtu\.be/)([A-Za-z0-9_-]{11})~';

    /** @var array<string, true> */
    private array $ids = [];

    /** @var array<int, true> the global widgets' templates being followed, so a loop ends */
    private array $resolving = [];

    /**
     * @param \Closure(int): (Image|null) $media an image of the old site, by its id there, as it came in here
     * @param array<string, string>               $colors the kit's global colours, by id
     * @param array<string, array<string, mixed>> $fonts  the kit's global typography, by id, as Elementor keeps it
     * @param string                              $address the old site's address, for links to its entries by id
     * @param array<string, mixed>                $theme   the kit's settings: a button that sets no style takes its buttons'
     * @param \Closure(int): (array<mixed>|null)|null $template the elements of an old template, by its id there
     * @param string                              $dates   WordPress's date format on the old site, which lists of posts use
     */
    public function __construct(
        private readonly \Closure $media,
        private readonly array $colors = [],
        private readonly array $fonts = [],
        private readonly string $address = '',
        private readonly ?\Closure $poster = null,
        private readonly ?\Closure $category = null,
        private readonly array $theme = [],
        private readonly ?\Closure $template = null,
        private readonly string $dates = '',
    ) {
    }

    /**
     * The kit's global colours and fonts, from the kit's page settings.
     *
     * @param array<mixed> $settings
     * @return array{colors: array<string, string>, fonts: array<string, array<string, mixed>>}
     */
    public static function kit(array $settings): array
    {
        $colors = [];
        $fonts = [];
        foreach (['system_colors', 'custom_colors'] as $list) {
            foreach (is_array($settings[$list] ?? null) ? $settings[$list] : [] as $color) {
                if (is_array($color) && is_string($color['_id'] ?? null) && is_string($color['color'] ?? null)) {
                    $colors[$color['_id']] = $color['color'];
                }
            }
        }
        foreach (['system_typography', 'custom_typography'] as $list) {
            foreach (is_array($settings[$list] ?? null) ? $settings[$list] : [] as $font) {
                if (is_array($font) && is_string($font['_id'] ?? null)) {
                    $fonts[$font['_id']] = $font;
                }
            }
        }

        return ['colors' => $colors, 'fonts' => $fonts];
    }

    /**
     * The kit's global colours as brand colours (Palette): keyed by their ids, as global() points at them.
     *
     * @param array<mixed> $settings
     * @return list<array{key: string, name: string, value: string}>
     */
    public static function palette(array $settings): array
    {
        $palette = [];
        foreach (['system_colors', 'custom_colors'] as $list) {
            foreach (is_array($settings[$list] ?? null) ? $settings[$list] : [] as $color) {
                $key = is_array($color) && is_string($color['_id'] ?? null) ? Palette::key($color['_id']) : null;
                if ($key !== null && is_string($color['color'] ?? null) && Palette::valid($color['color'])) {
                    $title = is_string($color['title'] ?? null) && trim($color['title']) !== '' ? trim($color['title']) : $key;
                    $palette[] = ['key' => $key, 'name' => mb_substr($title, 0, 60), 'value' => $color['color']];
                }
            }
        }

        return $palette;
    }

    /**
     * The kit's Theme Style and layout as the site's own style (SiteStyle): body text and background, links, headings,
     * buttons, form fields and labels, the content's width and the space between widgets, its global colours and
     * fonts resolved. What Lumos cannot draw is left out, and so is the kit's custom CSS: Lumos keeps no CSS as written.
     *
     * @param array<string, mixed> $settings
     * @return array<string, array<string, string>>
     */
    public static function theme(array $settings): array
    {
        $kit = self::kit($settings);

        return (new self(static fn (int $id): ?array => null, $kit['colors'], $kit['fonts']))->siteStyle($settings);
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, array<string, string>>
     */
    private function siteStyle(array $settings): array
    {
        $style = [];
        $type = self::KIT;
        $this->put($style, 'desktop', 'body.color', $this->color($settings, 'body_color'), $type);
        $this->typography($settings, 'body_typography', 'body.', $style, $type);
        $this->each($settings, 'paragraph_spacing', $style, 'paragraph.margin', $type, static fn (mixed $value): ?string
            => ($space = self::slider($value)) === null ? null : '0 0 ' . $space);
        $background = $settings['body_background_background'] ?? '';
        if ($background === 'classic' || $background === 'gradient') {
            $this->put($style, 'desktop', 'body.background-color', $this->color($settings, 'body_background_color'), $type);
        }
        if ($background === 'gradient') {
            $this->put($style, 'desktop', 'body.background-image', $this->gradient($settings, 'body_background_'), $type);
        }
        $this->put($style, 'desktop', 'link.color', $this->color($settings, 'link_normal_color'), $type);
        $this->typography($settings, 'link_normal_typography', 'link.', $style, $type);
        $this->put($style, 'desktop', 'link:hover.color', $this->color($settings, 'link_hover_color'), $type);
        $this->typography($settings, 'link_hover_typography', 'link:hover.', $style, $type);
        foreach (['h1', 'h2', 'h3', 'h4', 'h5', 'h6'] as $heading) {
            $this->put($style, 'desktop', $heading . '.color', $this->color($settings, $heading . '_color'), $type);
            $this->typography($settings, $heading . '_typography', $heading . '.', $style, $type);
        }
        $colors = [
            'button.color' => 'button_text_color', 'button.background-color' => 'button_background_color',
            'button:hover.color' => 'button_hover_text_color', 'button:hover.background-color' => 'button_hover_background_color',
            'button.border-color' => 'button_border_color', 'button:hover.border-color' => 'button_hover_border_color',
            'field.color' => 'form_field_text_color', 'field.background-color' => 'form_field_background_color',
            'field.border-color' => 'form_field_border_color', 'label.color' => 'form_label_color',
        ];
        foreach ($colors as $key => $name) {
            $this->put($style, 'desktop', $key, $this->color($settings, $name), $type);
        }
        foreach (['button' => 'button', 'field' => 'form_field'] as $part => $name) {
            $this->put($style, 'desktop', $part . '.border-style', self::border($settings[$name . '_border_border'] ?? null), $type);
            $this->put($style, 'desktop', $part . '.border-width', self::dimensions($settings[$name . '_border_width'] ?? null), $type);
            $this->each($settings, $name . '_border_radius', $style, $part . '.border-radius', $type, self::dimensions(...));
            $this->each($settings, $name . '_padding', $style, $part . '.padding', $type, self::dimensions(...));
            $this->put($style, 'desktop', $part . '.box-shadow', self::shadow($settings, $name), $type);
            $this->typography($settings, $name . '_typography', $part . '.', $style, $type);
        }
        $this->typography($settings, 'form_label_typography', 'label.', $style, $type);
        $this->each($settings, 'container_width', $style, 'layout.max-width', $type, self::slider(...));
        // {size, unit}, or since Elementor 3.24 {row, column, unit}: the row is the space between widgets one above another.
        $this->each($settings, 'space_between_widgets', $style, 'layout.gap', $type, static fn (mixed $value): ?string => self::slider(
            is_array($value) && isset($value['row']) ? ['size' => $value['row'], 'unit' => $value['unit'] ?? 'px'] : $value,
        ));
        foreach (array_keys($style) as $device) {
            ksort($style[$device]);
        }

        return $style;
    }

    /**
     * @param array<mixed> $elements
     * @return array{v: int, sections: list<Node>}
     */
    public function layout(array $elements): array
    {
        $this->ids = [];
        $this->missing = [];
        $sections = [];
        foreach ($elements as $element) {
            if (!is_array($element) || !self::forGuests($element)) {
                continue;
            }
            $section = match ($element['elType'] ?? null) {
                'section' => $this->section($element),
                'container' => $this->container($element),
                // A widget at the top, as some imports leave them: a section of its own.
                'widget' => $this->wrap($this->widgets([$element], false)),
                default => null,
            };
            if ($section !== null) {
                $sections[] = $section;
            }
        }

        return ['v' => 1, 'sections' => $sections];
    }

    // ---- Sections, columns and containers -----------------------------------------------------------

    /**
     * @param array<mixed> $element
     * @return Node|null
     */
    private function section(array $element, bool $inner = false): ?array
    {
        $settings = self::settings($element);
        // The section's vertical alignment of what its columns hold, unless a column sets its own.
        $content = self::POSITIONS[$settings['content_position'] ?? 'middle'] ?? null;
        $columns = [];
        foreach (self::children($element) as $child) {
            if (($child['elType'] ?? null) === 'column') {
                $columns[] = $this->column($child, $inner, $content);
            }
        }
        if ($columns === []) {
            return null;
        }
        $style = $this->box($settings, 'section');
        $video = $this->video($settings, $style);
        if (($settings['layout'] ?? 'boxed') === 'full_width') {
            $this->put($style, 'desktop', 'max-width', 'none', 'section');
        } else {
            $this->each($settings, 'content_width', $style, 'max-width', 'section', fn (mixed $value): ?string => self::slider($value));
        }
        // Elementor's default gap is Lumos's own, so only another one is kept.
        $gap = $settings['gap'] ?? 'default';
        $gap = match ($gap) {
            'custom' => self::slider($settings['gap_columns_custom'] ?? null),
            'default' => null,
            default => self::GAPS[$gap] ?? null,
        };
        $this->put($style, 'desktop', 'gap', $gap, 'section');
        $height = $settings['height'] ?? 'default';
        if ($height === 'full') {
            $this->put($style, 'desktop', 'min-height', '100vh', 'section');
        } elseif ($height === 'min-height') {
            $this->each($settings, 'custom_height', $style, 'min-height', 'section', fn (mixed $value): ?string => self::slider($value));
            // Elementor's own default when the height is left at it, as it is not stored then.
            $this->put($style, 'desktop', 'min-height', $style['desktop']['min-height'] ?? '400px', 'section');
        }
        $this->put($style, 'desktop', 'align-items', self::POSITIONS[$settings['column_position'] ?? ''] ?? null, 'section');

        return $this->node($element, 'section', $style, ['children' => $columns] + $video);
    }

    /**
     * @param array<mixed> $element
     * @return Node
     */
    private function column(array $element, bool $inner, ?string $content = null): array
    {
        $settings = self::settings($element);
        $children = [];
        $widgets = [];
        foreach (self::children($element) as $child) {
            if (($child['elType'] ?? null) === 'section' && !$inner) {
                // An inner section among the widgets: what came before it is a run of blocks of its own.
                array_push($children, ...$this->widgets($widgets, $inner));
                $widgets = [];
                $section = $this->section($child, true);
                if ($section !== null) {
                    $children[] = $section;
                }
            } else {
                $widgets[] = $child;
            }
        }
        array_push($children, ...$this->widgets($widgets, $inner));

        $style = $this->box($settings, 'column');
        $size = is_numeric($settings['_inline_size'] ?? null) ? (float) $settings['_inline_size'] : null;
        $size ??= is_numeric($settings['_column_size'] ?? null) ? (float) $settings['_column_size'] : null;
        $this->put($style, 'desktop', 'width', $size === null ? null : self::number($size) . '%', 'column');
        foreach (['tablet', 'mobile'] as $device) {
            $value = $settings['_inline_size_' . $device] ?? null;
            $this->put($style, $device, 'width', is_numeric($value) ? self::number((float) $value) . '%' : null, 'column');
        }
        $this->put($style, 'desktop', 'align-content', self::POSITIONS[$settings['content_position'] ?? ''] ?? $content, 'column');
        $this->each($settings, 'align', $style, 'justify-content', 'column', self::keyword(...));

        return $this->node($element, 'column', $style, ['children' => $children]);
    }

    /**
     * A flexbox or grid container, as a container: how it lays out what it holds on each device, its width and the
     * width of its content, and what it holds, widgets and containers nested as deep as they are.
     *
     * @param array<mixed> $element
     * @return Node
     */
    private function container(array $element, bool $nested = false): array
    {
        $settings = self::settings($element);
        $children = [];
        foreach (self::children($element) as $child) {
            if (($child['elType'] ?? null) === 'container') {
                $children[] = $this->container($child, true);
            } else {
                array_push($children, ...$this->widgets([$child]));
            }
        }
        $style = $this->box($settings, 'container');
        $video = $this->video($settings, $style);
        // Elementor boxes the content of a container at the top and lets one inside fill its parent (layout.css).
        if (($settings['content_width'] ?? ($nested ? 'full' : 'boxed')) === 'full') {
            $this->put($style, 'desktop', 'max-width', $nested ? null : 'none', 'container');
        } else {
            $this->each($settings, 'boxed_width', $style, 'max-width', 'container', fn (mixed $value): ?string => self::slider($value));
        }
        $this->each($settings, 'width', $style, 'width', 'container', fn (mixed $value): ?string => self::slider($value));
        $this->each($settings, 'min_height', $style, 'min-height', 'container', fn (mixed $value): ?string => self::slider($value));
        $text = self::flex(...);
        if (($settings['container_type'] ?? 'flex') === 'grid') {
            $columns = static function (mixed $value): ?string {
                $count = is_array($value) && is_numeric($value['size'] ?? null) ? (int) $value['size'] : 0;

                return $count >= 1 && $count <= 12 ? 'repeat(' . $count . ',minmax(0,1fr))' : null;
            };
            // Elementor's grid has three columns until it is told otherwise.
            $this->put($style, 'desktop', 'grid-template-columns', 'repeat(3,minmax(0,1fr))', 'container');
            $this->each($settings, 'grid_columns_grid', $style, 'grid-template-columns', 'container', $columns);
            $this->each($settings, 'grid_gaps', $style, 'gap', 'container', self::gap(...));
            $this->each($settings, 'grid_align_items', $style, 'align-items', 'container', $text);
        } else {
            $this->each($settings, 'flex_direction', $style, 'flex-direction', 'container', $text);
            $this->each($settings, 'flex_wrap', $style, 'flex-wrap', 'container', $text);
            $this->each($settings, 'flex_justify_content', $style, 'justify-content', 'container', $text);
            $this->each($settings, 'flex_align_items', $style, 'align-items', 'container', $text);
            $this->each($settings, 'flex_align_content', $style, 'align-content', 'container', $text);
            $this->each($settings, 'flex_gap', $style, 'gap', 'container', self::gap(...));
        }
        // How it sizes in a row: grows into the space left, or keeps its width.
        $size = $settings['_flex_size'] ?? '';
        $this->put($style, 'desktop', 'flex-grow', $size === 'grow' ? '1' : null, 'container');
        $this->put($style, 'desktop', 'flex-shrink', $size === 'none' ? '0' : null, 'container');

        return $this->node($element, 'container', $style, ['children' => $children] + $video);
    }

    /** An alignment as flexbox reads it: Elementor's grid says start and end. */
    private static function flex(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? (['start' => 'flex-start', 'end' => 'flex-end'][$value] ?? $value) : null;
    }

    /** Elementor's gap between items, {"row": "10", "column": "20", "unit": "px"}, as "10px 20px", or one value for both. */
    private static function gap(mixed $value): ?string
    {
        if (!is_array($value)) {
            return null;
        }
        $unit = in_array($value['unit'] ?? 'px', self::UNITS, true) ? (string) ($value['unit'] ?? 'px') : 'px';
        $column = $value['column'] ?? $value['size'] ?? null;
        $row = $value['row'] ?? $column;
        if (!is_numeric($column) || !is_numeric($row)) {
            return null;
        }
        [$row, $column] = [self::number((float) $row) . $unit, self::number((float) $column) . $unit];

        return $row === $column ? $row : $row . ' ' . $column;
    }

    /**
     * @param list<Node> $blocks
     * @return Node|null
     */
    private function wrap(array $blocks): ?array
    {
        if ($blocks === []) {
            return null;
        }

        return $this->node([], 'section', [], ['children' => [$this->node([], 'column', [], ['children' => $blocks])]]);
    }

    // ---- Widgets ------------------------------------------------------------------------------------

    /**
     * @param list<array<mixed>> $elements
     * @param bool $inner whether a section may not stand here: in an inner section or a container
     * @return list<Node>
     */
    private function widgets(array $elements, bool $inner = true): array
    {
        $blocks = [];
        foreach ($elements as $element) {
            if (($element['elType'] ?? null) !== 'widget') {
                continue;
            }
            $tree = ($element['widgetType'] ?? null) === 'global' ? $this->globalTree($element, $inner) : null;
            if ($tree === null) {
                $blocks[] = $this->widget($element);
            } else {
                array_push($blocks, ...$tree);
            }
        }

        return $blocks;
    }

    /**
     * @param array<mixed> $element
     * @return Node
     */
    private function widget(array $element): array
    {
        $settings = self::settings($element);
        $widget = is_string($element['widgetType'] ?? null) ? $element['widgetType'] : '';
        if ($widget === 'global') {
            $element = $this->globalWidget($element);
            $settings = self::settings($element);
            $widget = is_string($element['widgetType'] ?? null) ? $element['widgetType'] : '';
        }
        $style = $this->box($settings, 'widget', '_');
        // Its width in a container or a column: the whole width, as wide as it is, or its own; and where it sits across.
        $width = is_string($settings['_element_width'] ?? null) ? $settings['_element_width'] : '';
        if ($width === 'initial') {
            $this->each($settings, '_element_custom_width', $style, 'width', 'widget', fn (mixed $value): ?string => self::slider($value));
        } else {
            $this->put($style, 'desktop', 'width', ['inherit' => '100%', 'auto' => 'auto'][$width] ?? null, 'widget');
        }
        $this->each($settings, '_flex_align_self', $style, 'align-self', 'widget', self::flex(...));
        [$type, $content] = match ($widget) {
            'heading' => $this->heading($settings, $style),
            'animated-headline' => $this->headline($settings, $style),
            'text-editor' => $this->text($settings, $style),
            'image' => $this->image($settings, $style),
            'button' => $this->button($settings, $style),
            'spacer' => $this->spacer($settings, $style),
            'divider' => $this->divider($settings, $style),
            'counter' => $this->counter($settings, $style),
            'html' => ['html', ['html' => self::string($settings['html'] ?? '')]],
            'shortcode' => $this->shortcode($settings),
            'posts' => $this->posts($settings, $style),
            'eael-post-grid' => $this->postGrid($settings, $style),
            'nav-menu' => $this->menu($settings, $style),
            'theme-site-logo' => $this->siteLogo($settings, $style),
            // Polylang's and WPML's language switchers: the site's languages, as Lumos lists them.
            'polylang-language-switcher', 'wpml-language-switcher', 'wp-widget-polylang' => ['languages', []],
            // Elementor Pro's login form: the way in to a visitor's account.
            'login' => ['account', []],
            'menu-anchor' => ['anchor', ['anchor' => self::string($settings['anchor'] ?? '')]],
            'social-icons' => $this->social($settings, $style),
            'icon' => $this->icon($settings, $style),
            'icon-box' => $this->iconBox($settings, $style),
            'image-box' => $this->imageBox($settings, $style),
            'icon-list' => $this->iconList($settings, $style),
            'call-to-action' => $this->callToAction($settings, $style),
            'gallery', 'image-gallery' => $this->gallery($settings, $style, $widget === 'gallery'),
            'image-carousel' => $this->carousel($settings, $style),
            'media-carousel' => $this->carousel($this->mediaCarousel($settings), $style),
            'accordion', 'toggle' => $this->accordion($settings, $style, $widget === 'toggle'),
            'tabs' => $this->tabs($settings, $style),
            'video' => $this->player($settings, $style),
            'share-buttons' => $this->share($settings, $style),
            'google_maps' => $this->map($settings, $style),
            'eael-pricing-table' => $this->pricing($settings, $style),
            'table-of-contents' => $this->contents($settings),
            'sitemap' => self::sitemap($settings),
            'eael-event-calendar' => $this->calendar($settings),
            'form' => $this->form($settings, $style),
            'search-form', 'eael-advanced-search' => $this->search($settings, $style, $widget === 'eael-advanced-search'),
            'post-info' => $this->postInfo($settings, $style),
            'post-navigation' => $this->postNavigation($settings, $style),
            'theme-post-title' => ['post-title', ['tag' => self::tag($settings['header_size'] ?? 'h1')]],
            // Elementor Pro's comments and author box: Lumos's own, where the template puts them.
            'post-comments' => ['post-comments', []],
            'author-box' => ['post-author', []],
            'theme-post-content' => ['post-content', []],
            'theme-post-featured-image' => ['post-image', []],
            'theme-post-excerpt' => $this->postExcerpt($settings, $style),
            default => ['missing', ['widget' => $widget]],
        };
        if ($type === 'missing') {
            $this->missing[$widget] = ($this->missing[$widget] ?? 0) + 1;
            $style = [];
        }

        return $this->node($element, $type, $style, ['content' => $content]);
    }

    /**
     * The first element of a global widget's template, with the template's id; null when there is none or the
     * template is already being converted, which would loop.
     *
     * @param array<mixed> $element
     * @return array{int, array<mixed>|null}
     */
    private function templateRoot(array $element): array
    {
        $id = self::settings($element)['templateID'] ?? null;
        $id = is_numeric($id) ? (int) $id : 0;
        $elements = $id > 0 && $this->template !== null && !isset($this->resolving[$id]) ? ($this->template)($id) : null;
        $first = is_array($elements) ? ($elements[0] ?? null) : null;

        return [$id, is_array($first) ? $first : null];
    }

    /**
     * A global widget whose template is a section or a container, as that tree where the widget stood. A container
     * fits anywhere a block does. A section fits only in a column that is not in an inner section already; where it
     * does not (inside a container or an inner section) its widgets stand in order instead, which keeps the content
     * and loses only the columns. Its ids take the widget's id in front, so two uses of one template do not meet.
     * Null for any other global widget.
     *
     * @param array<mixed> $element
     * @return list<Node>|null
     */
    private function globalTree(array $element, bool $inner): ?array
    {
        [$id, $root] = $this->templateRoot($element);
        $type = $root['elType'] ?? null;
        if ($root === null || ($type !== 'section' && $type !== 'container')) {
            return null;
        }
        $root = self::prefixed($root, is_string($element['id'] ?? null) ? strtolower($element['id']) : '');
        $root['id'] = $element['id'] ?? $root['id'] ?? null;
        $this->resolving[$id] = true;
        try {
            if ($type === 'container') {
                return [$this->container($root, true)];
            }
            if (!$inner) {
                $section = $this->section($root, true);

                return $section === null ? [] : [$section];
            }

            return $this->widgets(self::leaves($root));
        } finally {
            unset($this->resolving[$id]);
        }
    }

    /**
     * An element tree with each id led by the outer id, as many characters as an id may have.
     *
     * @param array<mixed> $element
     * @return array<mixed>
     */
    private static function prefixed(array $element, string $outer): array
    {
        if (is_string($element['id'] ?? null)) {
            $element['id'] = substr($outer . $element['id'], 0, 16);
        }
        $element['elements'] = array_map(static fn (array $child): array => self::prefixed($child, $outer), self::children($element));

        return $element;
    }

    /**
     * The widgets under an element, in order.
     *
     * @param array<mixed> $element
     * @return list<array<mixed>>
     */
    private static function leaves(array $element): array
    {
        $leaves = [];
        foreach (self::children($element) as $child) {
            array_push($leaves, ...(($child['elType'] ?? null) === 'widget' ? [$child] : self::leaves($child)));
        }

        return $leaves;
    }

    /**
     * A global widget as the widget of the template it points at, under its own id. One whose template is not
     * there, is not a widget, or leads back to itself stays a global widget, which is then reported as missing.
     *
     * @param array<mixed> $element
     * @return array<mixed>
     */
    private function globalWidget(array $element): array
    {
        [$id, $first] = $this->templateRoot($element);
        if ($first === null || ($first['elType'] ?? null) !== 'widget') {
            return $element;
        }
        $this->resolving[$id] = true;
        try {
            $first['id'] = $element['id'] ?? $first['id'] ?? null;

            return ($first['widgetType'] ?? null) === 'global' ? $this->globalWidget($first) : $first;
        } finally {
            unset($this->resolving[$id]);
        }
    }

    /**
     * Elementor's accordion, its first item open and one open at a time, or its toggle, all closed and any number
     * open. Titles take the kit's primary colour and style, the text its text colour and style, as Elementor draws
     * them; a toggle's look is the accordion's, with its spacing.
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function accordion(array $settings, array &$style, bool $toggle): array
    {
        $type = 'accordion';
        $items = [];
        foreach (array_slice(array_filter(is_array($settings['tabs'] ?? null) ? $settings['tabs'] : [], 'is_array'), 0, 50) as $tab) {
            $items[] = ['title' => self::string($tab['tab_title'] ?? ''), 'text' => self::string($tab['tab_content'] ?? '')];
        }
        [$closed, $opened] = $toggle ? ['fas fa-caret-right', 'fas fa-caret-up'] : ['fas fa-plus', 'fas fa-minus'];
        $this->put($style, 'desktop', 'title.color', $this->color($settings, 'title_color', 'primary'), $type);
        $this->put($style, 'desktop', 'title.background-color', $this->color($settings, 'title_background'), $type);
        $this->typography($settings, 'title_typography', 'title.', $style, $type, 'primary');
        $this->put($style, 'desktop', 'icon.color', $this->color($settings, 'icon_color', 'primary'), $type);
        $this->each($settings, 'icon_space', $style, 'title.gap', $type, fn (mixed $value): ?string => self::slider($value));
        $this->put($style, 'desktop', 'text.color', $this->color($settings, 'content_color', 'text'), $type);
        $this->put($style, 'desktop', 'text.background-color', $this->color($settings, 'content_background_color'), $type);
        $this->typography($settings, 'content_typography', 'text.', $style, $type, 'text');
        $this->each($settings, 'title_padding', $style, 'title.padding', $type, fn (mixed $value): ?string => self::dimensions($value));
        $this->each($settings, 'content_padding', $style, 'text.padding', $type, fn (mixed $value): ?string => self::dimensions($value));
        $this->each($settings, 'space_between', $style, 'list.gap', $type, fn (mixed $value): ?string => self::slider($value));
        // The box's border and the line between a title and its text are one setting in Elementor.
        foreach (['item.border', 'text.border-top'] as $border) {
            $this->put($style, 'desktop', $border . '-width', self::slider($settings['border_width'] ?? null), $type);
            $this->put($style, 'desktop', $border . '-color', $this->color($settings, 'border_color'), $type);
        }
        $tag = $settings['title_html_tag'] ?? 'div';

        return [$type, [
            'items' => $items,
            'single' => !$toggle,
            'open' => !$toggle,
            'icon' => $this->iconOf(['selected_icon' => $settings['selected_icon'] ?? ['value' => $closed]], $type),
            'active' => $this->iconOf(['selected_icon' => $settings['selected_active_icon'] ?? ['value' => $opened]], $type),
            'position' => ($settings['icon_align'] ?? 'left') === 'right' ? 'end' : 'start',
            'tag' => in_array($tag, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true) ? $tag : 'span',
        ]];
    }

    /**
     * Elementor's tabs: titles in the kit's primary colour and style, the chosen one in its accent colour, and the text
     * in its text colour and style, as Elementor draws them.
     * ponytail: the titles keep to the start; centred, end and stretched titles need a second line beside them.
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function tabs(array $settings, array &$style): array
    {
        $type = 'tabs';
        $items = [];
        foreach (array_slice(array_filter(is_array($settings['tabs'] ?? null) ? $settings['tabs'] : [], 'is_array'), 0, 50) as $tab) {
            $items[] = ['title' => self::string($tab['tab_title'] ?? ''), 'text' => self::string($tab['tab_content'] ?? '')];
        }
        $vertical = ($settings['type'] ?? 'horizontal') === 'vertical';
        $this->put($style, 'desktop', 'title.color', $this->color($settings, 'tab_color', 'primary'), $type);
        $this->put($style, 'desktop', 'current.color', $this->color($settings, 'tab_active_color', 'accent'), $type);
        $this->typography($settings, 'tab_typography', 'bar.', $style, $type, 'primary');
        $this->put($style, 'desktop', 'panel.color', $this->color($settings, 'content_color', 'text'), $type);
        $this->typography($settings, 'content_typography', 'panel.', $style, $type, 'text');
        $this->put($style, 'desktop', 'box.border-color', $this->color($settings, 'border_color'), $type);
        // Elementor fills the chosen title and the text with one background.
        $background = $this->color($settings, 'background_color');
        $this->put($style, 'desktop', 'current.background-color', $background, $type);
        $this->put($style, 'desktop', 'panel.background-color', $background, $type);
        if ($vertical) {
            $this->each($settings, 'navigation_width', $style, 'bar.width', $type, fn (mixed $value): ?string => self::slider($value));
        }

        return [$type, ['items' => $items, 'layout' => $vertical ? 'vertical' : 'horizontal']];
    }

    /**
     * Elementor's image carousel: its images, as many to a row on each device as it showed (three, two on tablets and
     * one on phones unless it said otherwise), its arrows and dots, its autoplay and whether it starts again.
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function carousel(array $settings, array &$style): array
    {
        $type = 'carousel';
        $images = [];
        foreach (array_filter(is_array($settings['carousel'] ?? null) ? $settings['carousel'] : [], 'is_array') as $item) {
            $found = is_numeric($item['id'] ?? null) ? ($this->media)((int) $item['id']) : null;
            if ($found !== null && count($images) < 300) {
                $url = is_string($item['url'] ?? null) ? $item['url'] : '';
                $images[] = ['media' => $found['id'], 'alt' => mb_substr($found['alt'], 0, 300)] + ($url === '' ? [] : ['url' => $url]);
            }
        }
        if (is_numeric($settings['slides_to_show'] ?? null)) {
            $settings += ['slides_to_show_tablet' => min(2, (int) $settings['slides_to_show']), 'slides_to_show_mobile' => 1];
        }
        $this->each($settings, 'slides_to_show', $style, 'slide.width', $type, static fn (mixed $value): ?string
            => is_numeric($value) && (int) $value >= 1 && (int) $value <= 10 ? round(100 / (int) $value, 4) . '%' : null);
        // Elementor's space between images, as half of it on each side of each.
        $gap = ($settings['image_spacing'] ?? '') === 'custom' ? ($settings['image_spacing_custom']['size'] ?? null) : null;
        if (is_numeric($gap) && ($settings['image_spacing_custom']['unit'] ?? 'px') === 'px') {
            $this->put($style, 'desktop', 'slide.padding', '0 ' . ($gap / 2) . 'px', $type);
            $this->put($style, 'desktop', 'track.margin', '0 -' . ($gap / 2) . 'px', $type);
        }
        $this->put($style, 'desktop', 'arrow.color', $this->color($settings, 'arrows_color'), $type);
        $this->put($style, 'desktop', 'arrow.font-size', self::slider($settings['arrows_size'] ?? null), $type);
        $this->put($style, 'desktop', 'dots.color', $this->color($settings, 'dots_color'), $type);
        $this->put($style, 'desktop', 'img.border-radius', self::dimensions($settings['image_border_radius'] ?? null), $type);
        $navigation = $settings['navigation'] ?? 'both';

        return [$type, [
            'images' => $images,
            'arrows' => in_array($navigation, ['both', 'arrows'], true),
            'dots' => in_array($navigation, ['both', 'dots'], true),
            'autoplay' => ($settings['autoplay'] ?? 'yes') === 'yes',
            'delay' => is_numeric($settings['autoplay_speed'] ?? null) ? max(1000, min(20000, (int) $settings['autoplay_speed'])) : 5000,
            'loop' => ($settings['infinite'] ?? 'yes') === 'yes',
        ]];
    }

    /**
     * Elementor Pro's media carousel in the image carousel's terms: the images of its slides (a video slide has none to
     * carry), the address each links to, its arrows, bullets, spacing, autoplay and loop. Its captions (they come from the old
     * library's item, which the import does not read) and overlays, and its slideshow and
     * coverflow skins, have no place in Lumos's carousel: the images come across as a plain carousel.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function mediaCarousel(array $settings): array
    {
        $slides = [];
        foreach (array_filter(is_array($settings['slides'] ?? null) ? $settings['slides'] : [], 'is_array') as $slide) {
            if (($slide['type'] ?? 'image') === 'image' && is_array($slide['image'] ?? null)) {
                $slides[] = ['id' => $slide['image']['id'] ?? null]
                    + (($slide['image_link_to_type'] ?? '') === 'custom' ? ['url' => $this->link($slide, 'image_link_to')] : []);
            }
        }
        $arrows = ($settings['show_arrows'] ?? 'yes') === 'yes';
        $dots = ($settings['pagination'] ?? 'bullets') === 'bullets';
        $space = $settings['space_between']['size'] ?? 10;
        $unit = $settings['space_between']['unit'] ?? 'px';

        return [
            'carousel' => $slides,
            'slides_to_show' => $settings['slides_per_view'] ?? 3,
            'navigation' => $arrows ? ($dots ? 'both' : 'arrows') : ($dots ? 'dots' : 'none'),
            'autoplay' => $settings['autoplay'] ?? 'yes',
            'autoplay_speed' => $settings['autoplay_speed'] ?? 5000,
            'infinite' => $settings['loop'] ?? 'yes',
            'image_spacing' => 'custom',
            'image_spacing_custom' => ['unit' => $unit, 'size' => $space],
        ] + $settings;
    }

    /**
     * Elementor Pro's gallery, or Elementor's basic one: the images in a grid, cropped alike, opening in the lightbox
     * unless they link nowhere. Pro's crops to 3:2 and the basic one to squares, as WordPress's thumbnails, unless
     * they say otherwise; Pro's justified and masonry layouts become the grid, uncropped, and its galleries one.
     * Columns the tablet and phone do not set are Elementor's: two and one.
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function gallery(array $settings, array &$style, bool $pro): array
    {
        $type = 'gallery';
        $lists = [$settings[$pro ? 'gallery' : 'wp_gallery'] ?? []];
        if ($pro && ($settings['gallery_type'] ?? 'single') === 'multiple') {
            $galleries = is_array($settings['galleries'] ?? null) ? $settings['galleries'] : [];
            $lists = array_column(array_filter($galleries, 'is_array'), 'multiple_gallery');
        }
        $images = [];
        foreach ($lists as $list) {
            foreach (array_filter(is_array($list) ? $list : [], 'is_array') as $item) {
                $found = is_numeric($item['id'] ?? null) ? ($this->media)((int) $item['id']) : null;
                if ($found !== null && count($images) < 300) {
                    $images[] = ['media' => $found['id'], 'alt' => mb_substr($found['alt'], 0, 300)];
                }
            }
        }
        $columns = $pro ? 'columns' : 'gallery_columns';
        if (isset($settings[$columns])) {
            $settings += [$columns . '_tablet' => min(2, (int) $settings[$columns]), $columns . '_mobile' => 1];
        }
        $this->each($settings, $columns, $style, 'grid.grid-template-columns', $type, static fn (mixed $value): ?string
            => is_numeric($value) && (int) $value >= 1 && (int) $value <= 12 ? 'repeat(' . (int) $value . ',minmax(0,1fr))' : null);
        $gap = $pro ? 'gap' : 'image_spacing_custom';
        if ($pro || ($settings['image_spacing'] ?? '') === 'custom') {
            $this->each($settings, $gap, $style, 'grid.gap', $type, fn (mixed $value): ?string => self::slider($value));
        }
        $ratio = $pro ? (($settings['gallery_layout'] ?? 'grid') === 'grid' ? ($settings['aspect_ratio'] ?? '3:2') : 'auto')
            : (($settings['thumbnail_size'] ?? 'thumbnail') === 'thumbnail' ? '1:1' : 'auto');
        if ($ratio !== '3:2') {
            $this->put($style, 'desktop', 'img.aspect-ratio', is_string($ratio) ? str_replace(':', ' / ', $ratio) : null, $type);
        }
        $this->put($style, 'desktop', 'img.border-radius', self::dimensions($settings['image_border_radius'] ?? null), $type);
        $link = $settings[$pro ? 'link_to' : 'gallery_link'] ?? 'file';

        return [$type, ['images' => $images, 'lightbox' => $link === 'file' && ($settings['open_lightbox'] ?? 'default') !== 'no']];
    }

    /**
     * Elementor Pro's post excerpt, styled as its text widget: the kit's text colour and style unless it chose others.
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function postExcerpt(array $settings, array &$style): array
    {
        $this->put($style, 'desktop', 'color', $this->color($settings, 'text_color', 'text'), 'post-excerpt');
        $this->typography($settings, 'typography', '', $style, 'post-excerpt', 'text');
        $this->align($settings, 'align', $style, 'post-excerpt');

        return ['post-excerpt', []];
    }

    /**
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function heading(array $settings, array &$style): array
    {
        $html = self::string($settings['title'] ?? '');
        $url = $this->link($settings, 'link');
        if ($url !== '') {
            $html = '<a href="' . htmlspecialchars($url, ENT_QUOTES) . '">' . $html . '</a>';
        }
        $this->put($style, 'desktop', 'title.color', $this->color($settings, 'title_color', 'primary'), 'heading');
        $this->typography($settings, 'typography', 'title.', $style, 'heading', 'primary');
        $this->align($settings, 'align', $style, 'heading');

        $content = ['html' => $html, 'tag' => self::tag($settings['header_size'] ?? 'h2')];

        return ['heading', $content + $this->source($settings, 'title', 'heading')];
    }

    /** A custom field's name as the import keys it (ImportEntries::fields()), so a binding finds the field. */
    private static function fieldKey(string $name): string
    {
        $key = substr((string) preg_replace('/[^a-z0-9_]+/', '_', strtolower($name)), 0, 40);

        return $key === '' ? '' : (preg_match('/^[a-z]/', $key) === 1 ? $key : 'field_' . substr($key, 0, 34));
    }

    /**
     * Where a text comes from when Elementor fills it from the entry (title, excerpt, an ACF text field or a custom field) or the site
     * (its title or tagline): the block's source; any other tag is reported as missing, and the static text stays.
     *
     * @param array<string, mixed> $settings
     * @return array{source?: string}
     */
    private function source(array $settings, string $key, string $widget): array
    {
        $tag = $settings['__dynamic__'][$key] ?? null;
        if (!is_string($tag) || preg_match('/name="([a-z0-9-]+)" settings="([^"]*)"/', $tag, $match) !== 1) {
            return [];
        }
        $options = json_decode(rawurldecode($match[2]), true);
        $key = is_array($options) && is_string($options['key'] ?? null) ? $options['key'] : '';
        $field = self::fieldKey(substr((string) strrchr(':' . $key, ':'), 1));
        // A custom field comes in as a field of the same name, unless WordPress or a plugin keeps it for itself.
        $meta = $key !== '' ? $key : (is_array($options) && is_string($options['custom_key'] ?? null) ? $options['custom_key'] : '');
        $meta = preg_match('/^(_|ppma_|rank_math_|yoast|footnotes$|eael_|elementor_)/i', $meta) === 1 ? '' : self::fieldKey($meta);
        $source = match ($match[1]) {
            'post-title' => 'title',
            'post-excerpt' => 'excerpt',
            'site-title' => 'site:name',
            'site-tagline' => 'site:tagline',
            'acf-text', 'acf-textarea', 'acf-number' => $field === '' ? '' : 'field:' . $field,
            'post-custom-field' => $meta === '' ? '' : 'field:' . $meta,
            default => '',
        };
        if ($source === '') {
            $this->missing[$widget . ': ' . $match[1]] = ($this->missing[$widget . ': ' . $match[1]] ?? 0) + 1;

            return [];
        }

        return ['source' => $source];
    }

    /**
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function text(array $settings, array &$style): array
    {
        $this->put($style, 'desktop', 'color', $this->color($settings, 'text_color', 'text'), 'text');
        $this->typography($settings, 'typography', '', $style, 'text', 'text');
        $this->align($settings, 'align', $style, 'text');
        $html = self::string($settings['editor'] ?? '');
        // The editor's alignment, written on each paragraph: the block's when they all share it.
        if (!isset($style['desktop']['text-align']) && preg_match_all('/<(?:p|h[1-6]|li|div)\b[^>]*>/i', $html, $tags) > 0) {
            $aligns = array_unique(array_map(
                static fn (string $tag): string => preg_match('/text-align:\s*(center|right|justify)/i', $tag, $found) === 1
                    ? strtolower($found[1]) : 'left',
                $tags[0],
            ));
            $this->put($style, 'desktop', 'text-align', count($aligns) === 1 && $aligns[0] !== 'left' ? $aligns[0] : null, 'text');
        }

        return ['text', ['html' => $html] + $this->source($settings, 'editor', 'text-editor')];
    }

    /**
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function image(array $settings, array &$style): array
    {
        $source = is_array($settings['image'] ?? null) ? $settings['image'] : [];
        $image = is_numeric($source['id'] ?? null) ? ($this->media)((int) $source['id']) : null;
        $link = match ($settings['link_to'] ?? 'none') {
            'custom' => $this->link($settings, 'link'),
            'file' => $image['src'] ?? '',
            default => '',
        };
        $this->align($settings, 'align', $style, 'image');
        foreach (['width' => 'img.width', 'space' => 'img.max-width', 'height' => 'img.height'] as $setting => $key) {
            $this->each($settings, $setting, $style, $key, 'image', fn (mixed $value): ?string => self::slider($value));
        }
        $this->put($style, 'desktop', 'img.border-radius', self::dimensions($settings['image_border_radius'] ?? null), 'image');
        $this->put($style, 'desktop', 'img.object-fit', self::keyword($settings['object-fit'] ?? null), 'image');
        $this->put($style, 'desktop', 'img.border-style', self::border($settings['image_border_border'] ?? null), 'image');
        $this->put($style, 'desktop', 'img.border-width', self::dimensions($settings['image_border_width'] ?? null), 'image');
        $this->put($style, 'desktop', 'img.border-color', $this->color($settings, 'image_border_color'), 'image');
        $this->put($style, 'desktop', 'img.box-shadow', self::shadow($settings, 'image_box_shadow'), 'image');
        $opacity = is_array($settings['opacity'] ?? null) ? ($settings['opacity']['size'] ?? '') : '';
        $this->put($style, 'desktop', 'img.opacity', is_numeric($opacity) ? self::number((float) $opacity) : null, 'image');

        $found = $image === null ? [] : ['src' => $image['src'], 'width' => $image['width'], 'height' => $image['height']];

        return ['image', ['media' => $image['id'] ?? null] + $found + [
            'alt' => mb_substr(is_string($source['alt'] ?? null) && $source['alt'] !== '' ? $source['alt'] : ($image['alt'] ?? ''), 0, 300),
            'url' => $link,
        ]];
    }

    /**
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function button(array $settings, array &$style): array
    {
        $settings = $this->kitButton($settings);
        $this->align($settings, 'align', $style, 'button');
        // Justified, a button is as wide as its column on that device, and as wide as its label on the next that says otherwise.
        $stretched = false;
        foreach (self::DEVICES as $device => $suffix) {
            if (isset($settings['align' . $suffix])) {
                $now = $settings['align' . $suffix] === 'justify';
                $this->put($style, $device, 'link.width', $now ? '100%' : ($stretched ? 'auto' : null), 'button');
                $stretched = $now;
            }
        }
        $this->put($style, 'desktop', 'link.color', $this->color($settings, 'button_text_color') ?? '#ffffff', 'button');
        $background = $this->color($settings, 'background_color') ?? $this->color($settings, 'button_background_color');
        $background ??= $this->global('accent');
        $this->put($style, 'desktop', 'link.background-color', $background, 'button');
        if (($settings['background_background'] ?? '') === 'gradient') {
            $this->put($style, 'desktop', 'link.background-image', $this->gradient($settings, 'background_'), 'button');
        }
        $this->put($style, 'desktop', 'link:hover.color', $this->color($settings, 'hover_color'), 'button');
        $this->put($style, 'desktop', 'link:hover.background-color', $this->color($settings, 'button_background_hover_color'), 'button');
        $this->put($style, 'desktop', 'link.border-radius', self::dimensions($settings['border_radius'] ?? null), 'button');
        $this->put($style, 'desktop', 'link.border-style', self::border($settings['border_border'] ?? null), 'button');
        $this->put($style, 'desktop', 'link.border-width', self::dimensions($settings['border_width'] ?? null), 'button');
        $this->put($style, 'desktop', 'link.border-color', $this->color($settings, 'border_color'), 'button');
        $this->each($settings, 'text_padding', $style, 'link.padding', 'button', self::dimensions(...));
        if (!isset($style['desktop']['link.padding'])) {
            $size = self::BUTTON_SIZES[$settings['size'] ?? 'sm'] ?? self::BUTTON_SIZES['sm'];
            $this->put($style, 'desktop', 'link.padding', $size, 'button');
        }
        $this->typography($settings, 'typography', 'link.', $style, 'button', 'accent');
        if (array_column($style, 'link.font-size') === []) {
            $font = self::BUTTON_FONTS[$settings['size'] ?? 'sm'] ?? self::BUTTON_FONTS['sm'];
            $this->put($style, 'desktop', 'link.font-size', $font, 'button');
        }

        $icon = isset($settings['selected_icon']) ? $this->iconOf($settings, 'button') : '';
        if ($icon !== '') {
            $this->each($settings, 'icon_indent', $style, 'link.gap', 'button', fn (mixed $value): ?string => self::slider($value));
        }

        $label = mb_substr(self::string($settings['text'] ?? ''), 0, 200);

        $position = ($settings['icon_align'] ?? 'left') === 'right' ? 'right' : 'left';

        return ['button', ['label' => $label, 'url' => $this->link($settings, 'link'), 'icon' => $icon, 'position' => $position]];
    }

    /**
     * A button's settings with the kit's button style under what it leaves unset, as Elementor's Theme Style draws
     * it: a colour, border or padding the button sets on no device, and the typography values its own leave out.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function kitButton(array $settings): array
    {
        $globals = is_array($settings['__globals__'] ?? null) ? $settings['__globals__'] : [];
        $kitGlobals = is_array($this->theme['__globals__'] ?? null) ? $this->theme['__globals__'] : [];
        foreach (self::KIT_BUTTON as $from => $to) {
            foreach (self::DEVICES as $suffix) {
                if (isset($settings[$to . $suffix]) || isset($globals[$to . $suffix])) {
                    continue 2;
                }
            }
            foreach (self::DEVICES as $suffix) {
                if (isset($this->theme[$from . $suffix])) {
                    $settings[$to . $suffix] = $this->theme[$from . $suffix];
                }
                if (isset($kitGlobals[$from . $suffix])) {
                    $globals[$to . $suffix] = $kitGlobals[$from . $suffix];
                }
            }
        }
        $own = ($settings['typography_typography'] ?? '') === 'custom' || isset($globals['typography_typography']);
        if (!$own && isset($kitGlobals['button_typography_typography'])) {
            $globals['typography_typography'] = $kitGlobals['button_typography_typography'];
        }
        if (($this->theme['button_typography_typography'] ?? '') === 'custom') {
            $settings += self::rename($this->theme, 'button_typography', 'typography');
        }
        $settings['__globals__'] = $globals;

        return $settings;
    }

    /**
     * Elementor's site logo: an image widget showing the site's logo, whose sizes and border it keeps.
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function siteLogo(array $settings, array &$style): array
    {
        $this->image(['image' => []] + $settings, $style);

        return ['site-logo', []];
    }

    /**
     * Elementor's social icons. A colour an icon sets for itself is kept when every icon sets the same one;
     * Lumos styles the icons of a block together.
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function social(array $settings, array &$style): array
    {
        $items = [];
        $own = [];
        $list = is_array($settings['social_icon_list'] ?? null) ? $settings['social_icon_list'] : [];
        foreach (array_slice(array_filter($list, 'is_array'), 0, 20) as $item) {
            $url = $this->link($item, 'link');
            $icon = is_string($item['social_icon']['value'] ?? null) ? $item['social_icon']['value'] : '';
            $items[] = ['network' => self::network($icon, $url), 'url' => Html::url($url) ?? ''];
            $own[] = ($item['item_icon_color'] ?? '') === 'custom' ? $this->color($item, 'item_icon_primary_color') : null;
        }
        $justify = ['left' => 'flex-start', 'center' => 'center', 'right' => 'flex-end', 'justify' => 'space-between'];
        $this->each($settings, 'align', $style, 'list.justify-content', 'social', static fn (mixed $value): ?string
            => is_string($value) ? ($justify[$value] ?? null) : null);
        // Elementor centres the icons unless told otherwise.
        $this->put($style, 'desktop', 'list.justify-content', $style['desktop']['list.justify-content'] ?? 'center', 'social');
        $custom = ($settings['icon_color'] ?? '') === 'custom';
        $background = count(array_unique($own)) === 1 && $own[0] !== null ? $own[0] : null;
        $background ??= $custom ? $this->color($settings, 'icon_primary_color') : null;
        $this->put($style, 'desktop', 'icon.background-color', $background, 'social');
        $this->put($style, 'desktop', 'icon.color', $custom ? $this->color($settings, 'icon_secondary_color') : null, 'social');
        $this->put($style, 'desktop', 'icon:hover.background-color', $this->color($settings, 'hover_primary_color'), 'social');
        $this->put($style, 'desktop', 'icon:hover.color', $this->color($settings, 'hover_secondary_color'), 'social');
        foreach (['icon_size' => 'icon.font-size', 'icon_padding' => 'icon.padding', 'icon_spacing' => 'list.gap'] as $setting => $key) {
            $this->each($settings, $setting, $style, $key, 'social', fn (mixed $value): ?string => self::slider($value));
        }
        $this->put($style, 'desktop', 'icon.border-radius', match ($settings['shape'] ?? 'rounded') {
            'circle' => '50%',
            'square' => '0',
            default => null,
        }, 'social');
        $this->put($style, 'desktop', 'icon.border-radius', self::dimensions($settings['border_radius'] ?? null), 'social');

        return ['social', ['items' => $items, 'site' => false]];
    }

    /**
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function icon(array $settings, array &$style): array
    {
        $this->iconLook($settings, $style, 'icon');
        $this->align($settings, 'align', $style, 'icon');

        return ['icon', ['icon' => $this->iconOf($settings, 'icon'), 'url' => $this->link($settings, 'link')]];
    }

    /**
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function iconBox(array $settings, array &$style): array
    {
        $this->iconLook($settings, $style, 'icon-box');
        $this->boxLook($settings, $style, 'icon-box', 'icon_space');

        $content = ['icon' => $this->iconOf($settings, 'icon-box'), 'url' => $this->link($settings, 'link')];

        return ['icon-box', $content + $this->boxContent($settings)];
    }

    /**
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function imageBox(array $settings, array &$style): array
    {
        $source = is_array($settings['image'] ?? null) ? $settings['image'] : [];
        $image = is_numeric($source['id'] ?? null) ? ($this->media)((int) $source['id']) : null;
        $this->each($settings, 'image_size', $style, 'media.width', 'image-box', fn (mixed $value): ?string => self::slider($value));
        $this->put($style, 'desktop', 'img.border-radius', self::dimensions($settings['image_border_radius'] ?? null), 'image-box');
        $this->boxLook($settings, $style, 'image-box', 'image_space');
        $found = $image === null ? [] : ['src' => $image['src'], 'width' => $image['width'], 'height' => $image['height']];
        $alt = is_string($source['alt'] ?? null) && $source['alt'] !== '' ? $source['alt'] : ($image['alt'] ?? '');

        return ['image-box', ['media' => $image['id'] ?? null] + $found + [
            'alt' => mb_substr($alt, 0, 300),
            'url' => $this->link($settings, 'link'),
        ] + $this->boxContent($settings)];
    }

    /**
     * Elementor's icon list: its icons in the kit's primary colour and its text in the secondary one, as Elementor
     * draws them unless told otherwise; an item's hover colours follow the pointer over the whole item.
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function iconList(array $settings, array &$style): array
    {
        $items = [];
        $list = is_array($settings['icon_list'] ?? null) ? $settings['icon_list'] : [];
        foreach (array_slice(array_filter($list, 'is_array'), 0, 50) as $item) {
            $items[] = [
                'icon' => $this->iconOf($item, 'icon-list'),
                'text' => mb_substr(self::string($item['text'] ?? ''), 0, 500),
                'url' => $this->link($item, 'link'),
            ];
        }
        $this->listStyle($settings, $style, 'icon-list');

        return ['icon-list', ['items' => $items, 'layout' => ($settings['view'] ?? '') === 'inline' ? 'horizontal' : 'vertical']];
    }

    /**
     * The style Elementor's icon list and post info share: the list's alignment and spacing, the icons in the kit's
     * primary colour and the text in its secondary colour and text style.
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     */
    private function listStyle(array $settings, array &$style, string $type): void
    {
        $justify = ['left' => 'flex-start', 'start' => 'flex-start', 'center' => 'center', 'right' => 'flex-end', 'end' => 'flex-end',
            'justify' => 'space-between'];
        $this->each($settings, 'icon_align', $style, 'list.justify-content', $type, static fn (mixed $value): ?string
            => is_string($value) ? ($justify[$value] ?? null) : null);
        $this->each($settings, 'space_between', $style, 'list.gap', $type, fn (mixed $value): ?string => self::slider($value));
        $this->each($settings, 'text_indent', $style, 'item.gap', $type, fn (mixed $value): ?string => self::slider($value));
        $this->each($settings, 'icon_size', $style, 'icon.font-size', $type, fn (mixed $value): ?string => self::slider($value));
        $this->put($style, 'desktop', 'icon.color', $this->color($settings, 'icon_color', 'primary'), $type);
        $this->put($style, 'desktop', 'icon:hover.color', $this->color($settings, 'icon_color_hover'), $type);
        $this->put($style, 'desktop', 'text.color', $this->color($settings, 'text_color', 'secondary'), $type);
        $this->put($style, 'desktop', 'text:hover.color', $this->color($settings, 'text_color_hover'), $type);
        $this->typography($settings, 'icon_typography', 'text.', $style, $type, 'text');
    }

    /**
     * Elementor Pro's post info: the post's author, date, time, terms or a text, side by side unless the view is
     * traditional, each with its kind's icon unless it chose one or none. Comments have no place in Lumos and are left
     * out. A custom field holding the author's name, as PublishPress Authors writes it, is the author.
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function postInfo(array $settings, array &$style): array
    {
        $icons = ['author' => 'far fa-user-circle', 'date' => 'fas fa-calendar', 'time' => 'far fa-clock', 'terms' => 'fas fa-tags'];
        $items = [];
        $list = is_array($settings['icon_list'] ?? null) ? $settings['icon_list'] : [];
        foreach (array_slice(array_filter($list, 'is_array'), 0, 20) as $item) {
            $type = is_string($item['type'] ?? null) ? $item['type'] : 'date';
            $field = $item['__dynamic__']['custom_text'] ?? null;
            if ($type === 'custom' && is_string($field) && str_contains(urldecode($field), 'ppma_authors_name')) {
                $type = 'author';
            }
            if (!in_array($type, Blocks::FACTS, true)) {
                $this->missing['post-info: ' . $type] = ($this->missing['post-info: ' . $type] ?? 0) + 1;
                continue;
            }
            $show = $item['show_icon'] ?? 'default';
            $items[] = [
                'type' => $type,
                'icon' => match ($show) {
                    'none' => '',
                    'custom' => $this->iconOf($item, 'post-info'),
                    default => isset($icons[$type]) ? (string) Icons::fromFontAwesome($icons[$type]) : '',
                },
                'before' => self::string($item['text_prefix'] ?? ''),
                'taxonomy' => ($item['taxonomy'] ?? null) === 'post_tag' ? 'tag' : 'category',
                'text' => self::string($item['custom_text'] ?? ''),
            ];
        }
        $this->listStyle($settings, $style, 'post-info');

        return ['post-info', ['items' => $items, 'layout' => ($settings['view'] ?? '') === 'traditional' ? 'vertical' : 'horizontal']];
    }

    /**
     * Elementor Pro's post navigation: links to the previous and the next post, the label in the kit's primary colour,
     * the title in its secondary colour and both in its secondary style. Kept within a category when Elementor keeps
     * posts within their category; a tag or another taxonomy has no counterpart.
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function postNavigation(array $settings, array &$style): array
    {
        $type = 'post-navigation';
        $same = is_array($settings['in_same_term'] ?? null) && in_array('post', $settings['in_same_term'], true);
        $this->each($settings, 'arrow_size', $style, 'arrow.font-size', $type, fn (mixed $value): ?string => self::slider($value));
        $colors = ['arrow.color' => 'arrow_color', 'arrow:hover.color' => 'arrow_hover_color', 'label.color' => 'label_color',
            'label:hover.color' => 'label_hover_color', 'title.color' => 'title_color', 'title:hover.color' => 'title_hover_color',
            'separator.background-color' => 'borders_color'];
        $defaults = ['label.color' => 'primary', 'title.color' => 'secondary'];
        foreach ($colors as $property => $key) {
            $this->put($style, 'desktop', $property, $this->color($settings, $key, $defaults[$property] ?? null), $type);
        }
        $this->typography($settings, 'label_typography', 'label.', $style, $type, 'secondary');
        $this->typography($settings, 'title_typography', 'title.', $style, $type, 'secondary');
        $this->each($settings, 'borders_width', $style, 'separator.width', $type, fn (mixed $value): ?string => self::slider($value));
        if (($settings['show_borders'] ?? 'yes') !== 'yes') {
            $this->put($style, 'desktop', 'separator.display', 'none', $type);
        }

        return [$type, [
            'previous' => ($settings['show_label'] ?? 'yes') === 'yes' ? self::string($settings['prev_label'] ?? 'Previous') : '',
            'next' => ($settings['show_label'] ?? 'yes') === 'yes' ? self::string($settings['next_label'] ?? 'Next') : '',
            'titles' => ($settings['show_title'] ?? 'yes') === 'yes',
            'arrows' => ($settings['show_arrow'] ?? 'yes') === 'yes',
            'category' => $same && ($settings['post_taxonomy'] ?? 'category') === 'category',
        ]];
    }

    /**
     * Elementor Pro's call to action, in its classic skin, the image above or beside the text, or its cover skin, the
     * text on the image. Its title takes the kit's primary style, its text the text style and its ribbon the accent,
     * as Elementor draws them; the ribbon's text, which Elementor leaves in the page's colour, the kit's text colour.
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function callToAction(array $settings, array &$style): array
    {
        $type = 'call-to-action';
        $source = is_array($settings['bg_image'] ?? null) ? $settings['bg_image'] : [];
        $image = is_numeric($source['id'] ?? null) ? ($this->media)((int) $source['id']) : null;
        $found = $image === null ? [] : ['src' => $image['src'], 'width' => $image['width'], 'height' => $image['height']];
        $alt = is_string($source['alt'] ?? null) && $source['alt'] !== '' ? $source['alt'] : ($image['alt'] ?? '');
        $cover = ($settings['skin'] ?? '') === 'cover';
        $slider = fn (mixed $value): ?string => self::slider($value);
        $below = static fn (mixed $value): ?string => ($space = self::slider($value)) === null ? null : '0 0 ' . $space;
        $vertical = ['top' => 'flex-start', 'middle' => 'center', 'bottom' => 'flex-end'];

        $this->each($settings, 'image_min_height', $style, 'media.min-height', $type, $slider);
        $this->each($settings, 'image_min_width', $style, 'media.width', $type, $slider);
        $this->each($settings, 'min-height', $style, 'content.min-height', $type, $slider);
        $this->each($settings, 'alignment', $style, 'content.text-align', $type, self::keyword(...));
        $this->each($settings, 'vertical_position', $style, 'content.justify-content', $type, static fn (mixed $value): ?string
            => is_string($value) ? ($vertical[$value] ?? null) : null);
        $this->each($settings, 'padding', $style, 'content.padding', $type, fn (mixed $value): ?string => self::dimensions($value));
        $this->put($style, 'desktop', 'content.background-color', $this->color($settings, 'content_bg_color'), $type);
        if ($cover) {
            // Elementor shades a cover only under the pointer, by 30%, and may dim its image with a filter: a black shade
            // of 1 - brightness darkens it the same. ponytail: a set shade colour wins over the filter, not mixed with it.
            $normal = self::brightness($settings, 'bg_filters') ?? 1.0;
            $hover = self::brightness($settings, 'bg_filters_hover') ?? $normal;
            $shade = static fn (float $light): string => 'rgba(0,0,0,' . round(1 - $light, 2) . ')';
            $this->put($style, 'desktop', 'overlay.background-color', $this->color($settings, 'overlay_color') ?? $shade($normal), $type);
            $this->put($style, 'desktop', 'overlay:hover.background-color', $this->color($settings, 'overlay_color_hover')
                ?? $shade($hover * 0.7), $type);
        }
        $this->put($style, 'desktop', 'title.color', $this->color($settings, 'title_color'), $type);
        $this->typography($settings, 'title_typography', 'title.', $style, $type, 'primary');
        $this->each($settings, 'title_spacing', $style, 'title.margin', $type, $below);
        $this->put($style, 'desktop', 'text.color', $this->color($settings, 'description_color'), $type);
        $this->typography($settings, 'description_typography', 'text.', $style, $type, 'text');
        $this->each($settings, 'description_spacing', $style, 'text.margin', $type, $below);
        $colors = ['text_color' => 'color', 'background_color' => 'background-color', 'border_color' => 'border-color'];
        foreach (['' => '', 'hover_' => ':hover'] as $state => $hover) {
            foreach ($colors as $key => $property) {
                $this->put($style, 'desktop', "button$hover.$property", $this->color($settings, "button_$state$key"), $type);
            }
        }
        $this->each($settings, 'button_border_width', $style, 'button.border-width', $type, $slider);
        $this->put($style, 'desktop', 'button.border-radius', self::dimensions($settings['button_border_radius'] ?? null), $type);
        $this->typography($settings, 'button_typography', 'button.', $style, $type, 'accent');
        if (self::string($settings['ribbon_title'] ?? '') !== '') {
            $this->put($style, 'desktop', 'ribbon.background-color', $this->color($settings, 'ribbon_bg_color', 'accent'), $type);
            $this->put($style, 'desktop', 'ribbon.color', $this->color($settings, 'ribbon_text_color', 'text'), $type);
            $this->typography($settings, 'ribbon_typography', 'ribbon.', $style, $type, 'accent');
            $distance = self::slider($settings['ribbon_distance'] ?? null);
            $this->put($style, 'desktop', 'ribbon.margin', $distance === null ? null : "$distance 0 0 $distance", $type);
        }
        $positions = ['above' => 'top', 'left' => 'left', 'right' => 'right'];

        return [$type, ['media' => $image['id'] ?? null] + $found + [
            'alt' => mb_substr($alt, 0, 300),
            'url' => $this->link($settings, 'link'),
            'title' => mb_substr(self::string($settings['title'] ?? ''), 0, 500),
            'text' => str_replace(["\r\n", "\n"], '<br>', mb_substr(self::string($settings['description'] ?? ''), 0, 5000)),
            'tag' => self::tag($settings['title_tag'] ?? 'h2'),
            'position' => $cover ? 'top' : ($positions[$settings['layout'] ?? ''] ?? 'top'),
            'button' => mb_substr(self::string($settings['button'] ?? ''), 0, 200),
            'link' => ($settings['link_click'] ?? '') === 'box' ? 'box' : 'button',
            'skin' => $cover ? 'cover' : 'classic',
            'ribbon' => mb_substr(self::string($settings['ribbon_title'] ?? ''), 0, 100),
            'zoom' => ($settings['transformation'] ?? 'zoom-in') === 'zoom-in',
        ]];
    }

    /**
     * The brightness an Elementor CSS filter group sets, as a fraction, or null when it sets none.
     *
     * @param array<string, mixed> $settings
     */
    private static function brightness(array $settings, string $group): ?float
    {
        $size = $settings[$group . '_brightness']['size'] ?? null;

        return ($settings[$group . '_css_filter'] ?? '') === 'custom' && is_numeric($size) ? max(0, min(1, $size / 100)) : null;
    }
    /**
     * The icon a widget shows: an SVG it uploaded, or the icon of the set its Font Awesome one is most like. One the
     * set has nothing like is reported with the widgets, and shows the fallback.
     *
     * @param array<string, mixed> $settings
     */
    private function iconOf(array $settings, string $widget): string
    {
        $chosen = $settings['selected_icon'] ?? ['value' => 'fas fa-star', 'library' => 'fa-solid'];
        $value = is_array($chosen) ? ($chosen['value'] ?? '') : '';
        if (is_array($value)) {
            $found = is_numeric($value['id'] ?? null) ? ($this->media)((int) $value['id']) : null;
            if ($found !== null && str_ends_with(strtolower($found['src']), '.svg')) {
                return 'media:' . $found['id'];
            }
            $value = '';
        }
        $value = is_string($value) && $value !== '' ? $value : (is_string($settings['icon'] ?? null) ? $settings['icon'] : '');
        if ($value === '') {
            return '';
        }
        $icon = Icons::fromFontAwesome($value);
        if ($icon === null) {
            $this->missing[$widget . ': ' . $value] = ($this->missing[$widget . ': ' . $value] ?? 0) + 1;
        }

        return $icon ?? Icons::FALLBACK;
    }

    /**
     * Elementor's icon views: the icon in the primary colour; stacked on a primary background; or framed by a
     * primary border. Stacked and framed icons are padded and round unless the shape says square.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     */
    private function iconLook(array $settings, array &$style, string $type): void
    {
        $view = $settings['view'] ?? 'default';
        $primary = $this->color($settings, 'primary_color', 'primary');
        $secondary = $this->color($settings, 'secondary_color');
        if ($view === 'stacked') {
            $this->put($style, 'desktop', 'icon.background-color', $primary, $type);
            $this->put($style, 'desktop', 'icon.color', $secondary ?? '#ffffff', $type);
            $this->put($style, 'desktop', 'icon:hover.background-color', $this->color($settings, 'hover_primary_color'), $type);
            $this->put($style, 'desktop', 'icon:hover.color', $this->color($settings, 'hover_secondary_color'), $type);
        } else {
            $this->put($style, 'desktop', 'icon.color', $primary, $type);
            $this->put($style, 'desktop', 'icon:hover.color', $this->color($settings, 'hover_primary_color'), $type);
        }
        if ($view === 'framed') {
            $this->put($style, 'desktop', 'icon.border-style', 'solid', $type);
            $this->put($style, 'desktop', 'icon.border-width', self::dimensions($settings['border_width'] ?? null) ?? '3px', $type);
            $this->put($style, 'desktop', 'icon.border-color', $primary, $type);
            $this->put($style, 'desktop', 'icon.background-color', $secondary, $type);
        }
        if ($view === 'stacked' || $view === 'framed') {
            $this->put($style, 'desktop', 'icon.padding', '0.5em', $type);
            $this->each($settings, 'icon_padding', $style, 'icon.padding', $type, fn (mixed $value): ?string => self::slider($value));
            $round = ($settings['shape'] ?? 'circle') === 'circle' ? '50%' : null;
            $this->put($style, 'desktop', 'icon.border-radius', self::dimensions($settings['border_radius'] ?? null) ?? $round, $type);
        }
        $this->each($settings, 'size', $style, 'icon.font-size', $type, fn (mixed $value): ?string => self::slider($value));
    }

    /**
     * What an icon box and an image box share: the space beside the icon or image, the alignment, and the title's
     * and text's look, in the kit's primary and text styles unless they set their own.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     */
    private function boxLook(array $settings, array &$style, string $type, string $space): void
    {
        $this->each($settings, $space, $style, 'box.gap', $type, fn (mixed $value): ?string => self::slider($value));
        $this->each($settings, 'text_align', $style, 'box.text-align', $type, self::keyword(...));
        $vertical = ['top' => 'flex-start', 'middle' => 'center', 'bottom' => 'flex-end'];
        $position = self::POSITIONS_BESIDE[$settings['position'] ?? ''] ?? 'top';
        $align = $vertical[$settings['content_vertical_alignment'] ?? ''] ?? null;
        $this->put($style, 'desktop', 'box.align-items', $position === 'top' ? null : $align, $type);
        $bottom = self::slider($settings['title_bottom_space'] ?? null);
        $this->put($style, 'desktop', 'title.margin', $bottom === null ? null : '0 0 ' . $bottom, $type);
        $this->put($style, 'desktop', 'title.color', $this->color($settings, 'title_color', 'primary'), $type);
        $this->typography($settings, 'title_typography', 'title.', $style, $type, 'primary');
        $this->put($style, 'desktop', 'text.color', $this->color($settings, 'description_color', 'text'), $type);
        $this->typography($settings, 'description_typography', 'text.', $style, $type, 'text');
    }

    /**
     * An icon box's or an image box's title, text, title tag and where the icon or image is.
     *
     * @param array<string, mixed> $settings
     * @return array{title: string, text: string, tag: string, position: string}
     */
    private function boxContent(array $settings): array
    {
        return [
            'title' => mb_substr(self::string($settings['title_text'] ?? ''), 0, 500),
            'text' => str_replace(["\r\n", "\n"], '<br>', mb_substr(self::string($settings['description_text'] ?? ''), 0, 5000)),
            'tag' => self::tag($settings['title_size'] ?? 'h3'),
            'position' => self::POSITIONS_BESIDE[$settings['position'] ?? ''] ?? 'top',
        ];
    }

    /** The network a social icon links to, by its icon or else by its address; link when neither tells. */
    private static function network(string $icon, string $url): string
    {
        foreach ([0 => $icon, 1 => $url] as $index => $subject) {
            foreach (self::NETWORKS as $network => $patterns) {
                if ($subject !== '' && preg_match($patterns[$index], $subject) === 1) {
                    return $network;
                }
            }
        }

        return 'link';
    }

    /**
     * Elementor's nav menu: the menu it names, by the key the import gives the old site's menu (Menus::key()).
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function menu(array $settings, array &$style): array
    {
        $justify = ['left' => 'flex-start', 'center' => 'center', 'right' => 'flex-end', 'justify' => 'space-between'];
        $this->each($settings, 'align_items', $style, 'list.justify-content', 'menu', static fn (mixed $value): ?string
            => is_string($value) ? ($justify[$value] ?? null) : null);
        $this->put($style, 'desktop', 'link.color', $this->color($settings, 'color_menu_item', 'text'), 'menu');
        $this->put($style, 'desktop', 'link:hover.color', $this->color($settings, 'color_menu_item_hover', 'accent'), 'menu');
        $horizontal = self::slider($settings['padding_horizontal_menu_item'] ?? null);
        $vertical = self::slider($settings['padding_vertical_menu_item'] ?? null);
        if ($horizontal !== null || $vertical !== null) {
            $this->put($style, 'desktop', 'link.padding', ($vertical ?? '13px') . ' ' . ($horizontal ?? '20px'), 'menu');
        }
        $this->typography($settings, 'menu_typography', 'link.', $style, 'menu', 'primary');
        $this->put($style, 'desktop', 'dropdown.background-color', $this->color($settings, 'background_color_dropdown_item'), 'menu');
        $this->put($style, 'desktop', 'toggle.color', $this->color($settings, 'toggle_color'), 'menu');
        $menu = is_string($settings['menu'] ?? null) && $settings['menu'] !== '' ? Menus::key($settings['menu']) : '';
        $toggle = $settings['dropdown'] ?? 'tablet';

        return ['menu', [
            'menu' => $menu,
            'layout' => ($settings['layout'] ?? '') === 'vertical' ? 'vertical' : 'horizontal',
            'toggle' => in_array($toggle, ['tablet', 'mobile', 'none'], true) ? $toggle : 'tablet',
        ]];
    }

    /**
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function spacer(array $settings, array &$style): array
    {
        $this->each($settings, 'space', $style, 'height', 'spacer', fn (mixed $value): ?string => self::slider($value));
        if (!isset($style['desktop']['height'])) {
            $this->put($style, 'desktop', 'height', '50px', 'spacer');
        }

        return ['spacer', []];
    }

    /**
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function divider(array $settings, array &$style): array
    {
        $this->put($style, 'desktop', 'line.border-top-style', self::border($settings['style'] ?? 'solid'), 'divider');
        $this->put($style, 'desktop', 'line.border-top-width', self::slider($settings['weight'] ?? null) ?? '1px', 'divider');
        $this->put($style, 'desktop', 'line.border-top-color', $this->color($settings, 'color', 'secondary') ?? '#000000', 'divider');
        $this->each($settings, 'width', $style, 'line.width', 'divider', fn (mixed $value): ?string => self::slider($value));
        $this->each($settings, 'gap', $style, 'padding', 'divider', static function (mixed $value): ?string {
            $gap = self::slider($value);

            return $gap === null ? null : $gap . ' 0px ' . $gap . ' 0px';
        });

        return ['divider', []];
    }

    /**
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     * @return array{string, array<string, mixed>}
     */
    private function counter(array $settings, array &$style): array
    {
        $number = static fn (mixed $value, int $default): int|float => is_numeric($value) ? $value + 0 : $default;
        $separator = ($settings['thousand_separator'] ?? '') === 'yes' ? ($settings['thousand_separator_char'] ?? ',') : '';
        $this->put($style, 'desktop', 'number.color', $this->color($settings, 'number_color', 'primary'), 'counter');
        $this->put($style, 'desktop', 'title.color', $this->color($settings, 'title_color', 'secondary'), 'counter');
        $this->typography($settings, 'typography_number', 'number.', $style, 'counter', 'primary');
        $this->typography($settings, 'typography_title', 'title.', $style, 'counter', 'secondary');

        return ['counter', [
            'start' => $number($settings['starting_number'] ?? 0, 0),
            'end' => $number($settings['ending_number'] ?? 100, 100),
            'prefix' => mb_substr(self::string($settings['prefix'] ?? ''), 0, 50),
            'suffix' => mb_substr(self::string($settings['suffix'] ?? ''), 0, 50),
            'duration' => max(0, min(60000, (int) ($settings['duration'] ?? 2000))),
            'separator' => in_array($separator, [',', '.', ' ', "'"], true) ? $separator : '',
            'title' => mb_substr(self::string($settings['title'] ?? ''), 0, 200),
        ]];
    }

    // ---- Styles -------------------------------------------------------------------------------------

    /**
     * What every element has: spacing, background, border, shadow and visibility per device. Widgets keep theirs
     * under names that start with an underscore.
     *
     * @param array<string, mixed> $settings
     * @return array<string, array<string, string>>
     */
    private function box(array $settings, string $type, string $prefix = ''): array
    {
        $style = [];
        foreach (['padding', 'margin'] as $property) {
            $this->each($settings, $prefix . $property, $style, $property, $type, self::dimensions(...));
        }
        $background = $settings[$prefix . 'background_background'] ?? '';
        if ($background === 'gradient' && ($gradient = $this->gradient($settings, $prefix . 'background_')) !== null) {
            $this->put($style, 'desktop', 'background-color', 'transparent', $type);
            $this->put($style, 'desktop', 'background-image', $gradient, $type);
        }
        if ($background === 'classic') {
            $this->put($style, 'desktop', 'background-color', $this->color($settings, $prefix . 'background_color'), $type);
            $image = is_array($settings[$prefix . 'background_image'] ?? null) ? $settings[$prefix . 'background_image'] : [];
            $found = is_numeric($image['id'] ?? null) ? ($this->media)((int) $image['id']) : null;
            // Elementor's featured image of the shown post: drawn from the post, and nothing without one.
            $tag = $settings['__dynamic__'][$prefix . 'background_image'] ?? null;
            $dynamic = is_string($tag) && str_contains($tag, 'name="post-featured-image"');
            if ($dynamic) {
                $this->put($style, 'desktop', 'background-image', 'post-image', $type);
            } elseif ($found !== null) {
                $this->put($style, 'desktop', 'background-image', 'url(' . $found['src'] . ')', $type);
            }
            if ($dynamic || $found !== null) {
                foreach (['position', 'repeat', 'size', 'attachment'] as $property) {
                    $value = $settings[$prefix . 'background_' . $property] ?? null;
                    $this->put($style, 'desktop', 'background-' . $property, is_string($value) && $value !== '' ? $value : null, $type);
                }
            }
        }
        if ($background === 'slideshow') {
            // Lumos shows one background image: the first slide stays, the rest are reported.
            $slides = $settings[$prefix . 'background_slideshow_gallery'] ?? null;
            $gallery = array_values(array_filter(is_array($slides) ? $slides : [], 'is_array'));
            $found = is_numeric($gallery[0]['id'] ?? null) ? ($this->media)((int) $gallery[0]['id']) : null;
            if ($found !== null) {
                $this->put($style, 'desktop', 'background-image', 'url(' . $found['src'] . ')', $type);
                $this->put($style, 'desktop', 'background-position', 'center center', $type);
                $this->put($style, 'desktop', 'background-size', 'cover', $type);
            }
            if (count($gallery) > 1) {
                $this->missing['background slideshow'] = ($this->missing['background slideshow'] ?? 0) + 1;
            }
        }
        if (in_array($type, ['section', 'column', 'container'], true)) {
            $this->overlay($settings, $style, $type);
        }
        $this->put($style, 'desktop', 'border-style', self::border($settings[$prefix . 'border_border'] ?? null), $type);
        // Width and corners may differ on tablets and phones, as a divider between columns that goes once they stack.
        $this->each($settings, $prefix . 'border_width', $style, 'border-width', $type, self::dimensions(...));
        $this->put($style, 'desktop', 'border-color', $this->color($settings, $prefix . 'border_color'), $type);
        $this->each($settings, $prefix . 'border_radius', $style, 'border-radius', $type, self::dimensions(...));
        $this->put($style, 'desktop', 'box-shadow', self::shadow($settings, $prefix . 'box_shadow'), $type);
        $z = $settings[$prefix . 'z_index'] ?? null;
        $this->put($style, 'desktop', 'z-index', is_numeric($z) ? (string) (int) $z : null, $type);
        $this->sticky($settings, $style, $type, !is_numeric($z));
        $this->animation($settings, $style, $type, $prefix);
        foreach (self::DEVICES as $device => $suffix) {
            if (($settings['hide_' . $device] ?? '') !== '') {
                $this->put($style, $device, 'display', 'none', $type);
            }
        }
        if (isset($style['desktop']['display'])) {
            // Shown again on the devices that do not hide it, as the desktop value reaches them too.
            foreach (['tablet', 'mobile'] as $device) {
                if (!isset($style[$device]['display'])) {
                    $this->put($style, $device, 'display', $type === 'section' || $type === 'column' ? 'flex' : 'block', $type);
                }
            }
        }

        return $style;
    }

    /**
     * Elementor Pro's share buttons: the networks Lumos shares to, their shape and colours. A network Lumos has
     * no button for is reported.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     * @return array{string, array<string, mixed>}
     */
    private function share(array $settings, array &$style): array
    {
        $networks = [];
        $list = is_array($settings['share_buttons'] ?? null) ? $settings['share_buttons'] : [];
        foreach (array_filter($list, 'is_array') as $item) {
            // An item without a network is Elementor's first, Facebook.
            $network = ['twitter' => 'x'][$item['button'] ?? 'facebook'] ?? $item['button'] ?? 'facebook';
            if (in_array($network, Blocks::SHARES, true)) {
                $networks[] = $network;
            } else {
                $name = 'share-buttons: ' . (is_string($network) ? $network : '?');
                $this->missing[$name] = ($this->missing[$name] ?? 0) + 1;
            }
        }
        $justify = ['left' => 'flex-start', 'center' => 'center', 'right' => 'flex-end', 'justify' => 'space-between'];
        $this->each($settings, 'alignment', $style, 'list.justify-content', 'share', static fn (mixed $value): ?string
            => is_string($value) ? ($justify[$value] ?? null) : null);
        $this->put($style, 'desktop', 'item.border-radius', match ($settings['shape'] ?? 'square') {
            'circle' => '50%',
            'rounded' => '.5em',
            default => '0',
        }, 'share');
        if (($settings['color_source'] ?? 'official') === 'custom') {
            $this->put($style, 'desktop', 'item.background-color', $this->color($settings, 'primary_color'), 'share');
            $this->put($style, 'desktop', 'item.color', $this->color($settings, 'secondary_color'), 'share');
            $this->put($style, 'desktop', 'item:hover.background-color', $this->color($settings, 'primary_color_hover'), 'share');
            $this->put($style, 'desktop', 'item:hover.color', $this->color($settings, 'secondary_color_hover'), 'share');
        }

        return ['share', ['networks' => array_values(array_unique($networks)), 'labels' => ($settings['view'] ?? 'icon-text') !== 'icon']];
    }

    /**
     * Elementor Pro's animated headline. Rotating words keep their order and pause; Elementor's typing and clip
     * effects type, the others fade. A highlighted headline keeps its words still, without the marker drawn on them.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     * @return array{string, array<string, mixed>}
     */
    private function headline(array $settings, array &$style): array
    {
        $rotate = ($settings['headline_style'] ?? 'highlight') === 'rotate';
        $words = $rotate
            ? explode("\n", self::string($settings['rotating_text'] ?? "Better\nBigger\nFaster"))
            : [self::string($settings['highlighted_text'] ?? 'Amazing')];
        $delay = $settings['rotate_iteration_delay'] ?? 2500;
        $this->put($style, 'desktop', 'title.color', $this->color($settings, 'title_color', 'secondary'), 'headline');
        $this->put($style, 'desktop', 'words.color', $this->color($settings, 'words_color', 'secondary'), 'headline');
        $this->typography($settings, 'title_typography', 'title.', $style, 'headline', 'primary');
        $this->typography($settings, 'words_typography', 'words.', $style, 'headline', 'primary');
        // Elementor Pro centres an animated headline that sets no alignment of its own.
        $this->align($settings + ['alignment' => 'center'], 'alignment', $style, 'headline');

        return ['headline', [
            'before' => self::string($settings['before_text'] ?? 'This page is'),
            'words' => $words,
            'after' => self::string($settings['after_text'] ?? ''),
            'tag' => self::tag($settings['tag'] ?? 'h3'),
            'effect' => in_array($settings['animation_type'] ?? 'typing', ['typing', 'clip'], true) ? 'typing' : 'fade',
            'delay' => is_numeric($delay) ? (int) $delay : 2500,
        ]];
    }

    /**
     * Elementor Pro's form: its fields, button, message once sent, where its messages go and, when it redirects,
     * where to. An option written as "label|value" keeps its label; a list that takes many becomes checkboxes.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     * @return array{string, array<string, mixed>}
     */
    private function form(array $settings, array &$style): array
    {
        $type = 'form';
        // ponytail: uploads, passwords, HTML, hidden values and captchas stay behind; Forms has its own anti-spam.
        $types = [
            'text' => 'text', 'email' => 'email', 'tel' => 'tel', 'url' => 'url', 'number' => 'number', 'date' => 'date', 'time' => 'text',
            'textarea' => 'textarea', 'select' => 'select', 'radio' => 'radio', 'checkbox' => 'checkbox', 'acceptance' => 'acceptance',
        ];
        $fields = [];
        foreach (array_filter(is_array($settings['form_fields'] ?? null) ? $settings['form_fields'] : [], 'is_array') as $field) {
            $kind = $types[self::string($field['field_type'] ?? 'text')] ?? null;
            if ($kind === null) {
                continue;
            }
            if ($kind === 'select' && ($field['allow_multiple'] ?? '') === 'true') {
                $kind = 'checkbox';
            }
            // Each option a line, as "label|value"; the label is what people see and what the message says.
            $options = array_map(
                static fn (string $line): string => trim(explode('|', $line, 2)[0]),
                preg_split('/\R/u', self::string($field['field_options'] ?? '')) ?: [],
            );
            $width = (int) self::string($field['width'] ?? '100');
            $fields[] = [
                'id' => self::string($field['custom_id'] ?? ''),
                'type' => $kind,
                'label' => self::string(($kind === 'acceptance' ? $field['acceptance_text'] ?? null : null) ?? $field['field_label'] ?? ''),
                'placeholder' => self::string($field['placeholder'] ?? ''),
                'required' => in_array($field['required'] ?? '', ['true', 'yes', true], true),
                'options' => array_values(array_filter($options, static fn (string $option): bool => $option !== '')),
                'width' => $width === 0 || $width >= 75 ? 100 : ($width >= 45 ? 50 : 33),
            ] + ($kind === 'textarea' ? ['rows' => (int) self::string($field['rows'] ?? '4') ?: 4] : []);
        }
        $actions = is_array($settings['submit_actions'] ?? null) ? $settings['submit_actions'] : ['email'];
        $emails = array_filter(
            array_map('trim', explode(',', self::string($settings['email_to'] ?? ''))),
            static fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false,
        );
        $redirect = in_array('redirect', $actions, true) ? (Html::url(self::string($settings['redirect_to'] ?? '')) ?? '') : '';
        // What Elementor draws when the form sets nothing: the kit's text and accent, small fields and a full-width button.
        $parts = [
            'label.color' => ['label_color', 'text'], 'input.color' => ['field_text_color', 'text'],
            'input.background-color' => ['field_background_color', null], 'input.border-color' => ['field_border_color', null],
            'button.background-color' => ['button_background_color', 'accent'], 'button.color' => ['button_text_color', null],
        ];
        $drawn = [
            'input.background-color' => '#ffffff', 'input.border-color' => '#69727d', 'input.border-width' => '1px',
            'input.border-radius' => '3px', 'input.font-size' => '15px', 'input.min-height' => '40px', 'input.padding' => '5px 14px',
            'button.color' => '#ffffff', 'button.border-width' => '0px', 'button.border-radius' => '3px', 'button.font-size' => '15px',
            'button.min-height' => '40px', 'button.padding' => '0px 24px',
        ];
        foreach ($parts as $property => [$name, $global]) {
            $this->put($style, 'desktop', $property, $this->color($settings, $name, $global) ?? $drawn[$property] ?? null, $type);
        }
        foreach (array_diff_key($drawn, $parts) as $property => $value) {
            $this->put($style, 'desktop', $property, $value, $type);
        }
        $width = self::string($settings['button_width'] ?? '100');
        $this->put($style, 'desktop', 'button.width', is_numeric($width) ? min(100, (int) $width) . '%' : null, $type);
        $sides = fn (mixed $value): ?string => self::dimensions($value);
        $this->each($settings, 'field_border_width', $style, 'input.border-width', $type, $sides);
        $this->each($settings, 'field_border_radius', $style, 'input.border-radius', $type, $sides);
        $this->each($settings, 'button_border_radius', $style, 'button.border-radius', $type, $sides);
        $this->typography($settings, 'label_typography', 'label.', $style, $type);
        $this->typography($settings, 'field_typography', 'input.', $style, $type);
        $this->typography($settings, 'button_typography', 'button.', $style, $type, 'accent');

        return [$type, [
            'name' => self::string($settings['form_name'] ?? 'New Form'),
            'fields' => array_slice($fields, 0, 30),
            'button' => self::string($settings['button_text'] ?? 'Send'),
            'success' => self::string($settings['success_message'] ?? ''),
            'email' => implode(', ', array_slice($emails, 0, 5)),
            'subject' => self::string($settings['email_subject'] ?? ''),
            'labels' => ($settings['show_labels'] ?? 'yes') === 'yes',
            'mark' => ($settings['mark_required'] ?? '') === 'yes',
            'redirect' => $redirect,
        ]];
    }

    /**
     * Essential Addons' pricing table, drawn as its first style: title, price, features and button. A featured
     * table's tag becomes its ribbon; the plain bar, icons and tooltips are not carried over.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     * @return array{string, array<string, mixed>}
     */
    private function pricing(array $settings, array &$style): array
    {
        $type = 'pricing';
        $key = static fn (string $name): string => 'eael_pricing_table_' . $name;
        $features = [];
        $items = is_array($settings[$key('items')] ?? null) ? $settings[$key('items')] : [];
        foreach (array_filter($items, 'is_array') as $item) {
            $features[] = [
                'text' => self::string($item[$key('item')] ?? 'Pricing table list item'),
                'off' => ($item[$key('icon_mood')] ?? 'yes') !== 'yes',
            ];
        }
        $featured = ($settings[$key('featured')] ?? 'no') === 'yes' && ($settings[$key('featured_styles')] ?? 'ribbon-1') !== 'ribbon-1';
        $slider = fn (mixed $value): ?string => self::slider($value);
        $sides = fn (mixed $value): ?string => self::dimensions($value);
        $parts = [
            'bg_color' => 'box.background-color', 'title_color' => 'title.color',
            'pricing_curr_color' => 'currency.color', 'pricing_period_color' => 'period.color', 'list_item_color' => 'item.color',
            'btn_normal_text_color' => 'button.color', 'btn_normal_bg_color' => 'button.background-color',
            'btn_hover_text_color' => 'button:hover.color', 'btn_hover_bg_color' => 'button:hover.background-color',
            'featured_tag_text_color' => 'ribbon.color', 'featured_tag_bg_color' => 'ribbon.background-color',
        ];
        foreach ($parts as $name => $property) {
            $this->put($style, 'desktop', $property, $this->color($settings, $key($name)), $type);
        }
        // A price with no colour of its own takes the kit's primary one; without a kit, the block's own green.
        $this->put($style, 'desktop', 'price.color', $this->color($settings, $key('pricing_color'), 'primary'), $type);
        $fonts = [
            'title_typography' => 'title.', 'price_tag_typography' => 'price.', 'price_cur_typography' => 'currency.',
            'price_preiod_typography' => 'period.', 'list_item_typography' => 'item.', 'btn_typography' => 'button.',
        ];
        foreach ($fonts as $name => $part) {
            $this->typography($settings, $key($name), $part, $style, $type);
        }
        $this->each($settings, $key('container_padding'), $style, 'box.padding', $type, $sides);
        $this->each($settings, $key('btn_padding'), $style, 'button.padding', $type, $sides);
        $this->each($settings, $key('border_radius'), $style, 'box.border-radius', $type, $slider);
        $this->each($settings, $key('btn_border_radius'), $style, 'button.border-radius', $type, $slider);
        $this->align($settings, $key('content_alignment'), $style, $type);
        $button = ($settings[$key('button_show')] ?? 'yes') === 'yes' ? self::string($settings[$key('btn')] ?? 'Choose Plan') : '';

        return [$type, [
            'title' => self::string($settings[$key('title')] ?? 'Startup'),
            'tag' => self::tag($settings[$key('title_tag')] ?? 'h2'),
            'price' => self::string($settings[$key('price')] ?? '99'),
            'sale' => ($settings[$key('onsale')] ?? 'no') === 'yes' ? self::string($settings[$key('onsale_price')] ?? '89') : '',
            'currency' => self::string($settings[$key('price_cur')] ?? '$'),
            'after' => ($settings[$key('price_cur_placement')] ?? 'left') === 'right',
            'period' => self::string($settings[$key('period_separator')] ?? '/') . self::string($settings[$key('price_period')] ?? 'month'),
            'features' => $features,
            'button' => $button,
            'url' => $this->link($settings, $key('btn_link')),
            'ribbon' => $featured ? self::string($settings[$key('featured_tag_text')] ?? 'Featured') : '',
        ]];
    }

    /**
     * Essential Addons' event calendar, its manual events. A Google or The Events Calendar source has no events to
     * carry, so the block comes empty. An event with no title or no readable start is left out.
     *
     * @param array<string, mixed> $settings
     * @return array{string, array<string, mixed>}
     */
    private function calendar(array $settings): array
    {
        $events = [];
        $items = is_array($settings['eael_event_items'] ?? null) ? $settings['eael_event_items'] : [];
        foreach (array_filter($items, 'is_array') as $item) {
            $all = ($item['eael_event_all_day'] ?? '') === 'yes';
            $start = Blocks::moment($item['eael_event_start_date'] ?? '', $all);
            $title = trim(self::string($item['eael_event_title'] ?? ''));
            if ($start === '' || $title === '') {
                continue;
            }
            $events[] = [
                'title' => $title,
                'start' => $start,
                'end' => Blocks::moment($item['eael_event_end_date'] ?? '', $all),
                'all' => $all,
                'url' => $this->link($item, 'eael_event_link'),
                'text' => trim(strip_tags(self::string($item['eael_event_description'] ?? ''))),
            ];
        }

        return ['calendar', ['events' => $events]];
    }

    /**
     * A shortcode: Stylemix's cost calculator as the calculator it becomes, its item the old id until the import's
     * links step puts the new one in (ImportLinks::linkMap). Any other shortcode is missing.
     *
     * @param array<string, mixed> $settings
     * @return array{string, array<string, mixed>}
     */
    private function shortcode(array $settings): array
    {
        $code = self::string($settings['shortcode'] ?? '');
        if (preg_match('/^\s*\[stm-calc\s+id=["\']?(\d{1,10})["\']?\s*\]\s*$/', $code, $found) === 1) {
            return ['module', ['module' => 'calculator', 'item' => 'stm-calc-' . $found[1]]];
        }

        return ['missing', ['widget' => 'shortcode']];
    }

    /**
     * Elementor Pro's posts widget: how many, of which category, and what each card shows; its cards skin becomes
     * the card look, with its columns, gaps, colours and type, its category badge and its author. Avatars are not
     * carried over. WordPress writes dates long, as its sites mostly do.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     * @return array{string, array<string, mixed>}
     */
    private function posts(array $settings, array &$style): array
    {
        $type = 'posts';
        // Another post type's entries come in as a content type's (Importer), under the key Types::keyOf() gives it.
        $kind = $settings['posts_post_type'] ?? 'post';
        $kind = is_string($kind) && $kind !== '' && $kind !== 'post' ? Types::keyOf($kind) : 'post';
        $skin = is_string($settings['_skin'] ?? null) && $settings['_skin'] !== '' ? $settings['_skin'] : 'classic';
        $key = static fn (string $name): string => $skin . '_' . $name;
        // Elementor's columns: three, two on a tablet, one on a phone.
        $settings += [$key('columns') => '3', $key('columns') . '_tablet' => '2', $key('columns') . '_mobile' => '1'];
        $this->each($settings, $key('columns'), $style, 'grid.grid-template-columns', $type, static fn (mixed $value): ?string
            => is_numeric($value) && (int) $value >= 1 && (int) $value <= 6 ? 'repeat(' . (int) $value . ',minmax(0,1fr))' : null);
        $row = self::slider($settings[$key('row_gap')] ?? null);
        $column = self::slider($settings[$key('column_gap')] ?? null);
        if ($row !== null || $column !== null) {
            $this->put($style, 'desktop', 'grid.gap', ($row ?? '35px') . ' ' . ($column ?? '30px'), $type);
        }
        $this->put($style, 'desktop', 'card.background-color', $this->color($settings, $key('card_bg_color')), $type);
        $this->each($settings, $key('card_border_radius'), $style, 'card.border-radius', $type, fn (mixed $value): ?string
            => self::slider($value));
        $this->align($settings, $key('alignment'), $style, $type);
        // Elementor gives an image's height as a share of its width; Lumos has a few shapes, and takes the nearest.
        $this->each($settings, $key('item_ratio'), $style, 'image.aspect-ratio', $type, self::shape(...));
        $this->put($style, 'desktop', 'title.color', $this->color($settings, $key('title_color'), 'secondary'), $type);
        $this->typography($settings, $key('title_typography'), 'title.', $style, $type, 'primary');
        $this->put($style, 'desktop', 'excerpt.color', $this->color($settings, $key('excerpt_color')), $type);
        $this->typography($settings, $key('excerpt_typography'), 'excerpt.', $style, $type);
        $this->put($style, 'desktop', 'more.color', $this->color($settings, $key('read_more_color'), 'accent'), $type);
        $this->typography($settings, $key('read_more_typography'), 'more.', $style, $type, 'accent');
        $this->put($style, 'desktop', 'date.color', $this->color($settings, $key('meta_color')), $type);
        $this->typography($settings, $key('meta_typography'), 'date.', $style, $type);
        // Elementor's badge takes the kit's accent colour and type unless the widget sets its own.
        $this->put($style, 'desktop', 'badge.background-color', $this->color($settings, 'cards_badge_bg_color', 'accent'), $type);
        $this->put($style, 'desktop', 'badge.color', $this->color($settings, 'cards_badge_color'), $type);
        $this->put($style, 'desktop', 'badge.border-radius', self::slider($settings['cards_badge_radius'] ?? null), $type);
        $this->typography($settings, 'cards_badge_typography', 'badge.', $style, $type, 'accent');
        $terms = ($settings['posts_include'] ?? []) === ['terms'] && is_array($settings['posts_include_term_ids'] ?? null)
            ? $settings['posts_include_term_ids'] : [];
        // ponytail: one category, the first, with the ones below it; Lumos's list takes one. The ones it leaves out come across.
        $term = $terms !== [] && is_numeric(reset($terms)) && $this->category !== null ? ($this->category)((int) reset($terms)) : null;
        $left = in_array('terms', is_array($settings['posts_exclude'] ?? null) ? $settings['posts_exclude'] : [], true)
            && is_array($settings['posts_exclude_term_ids'] ?? null) ? $settings['posts_exclude_term_ids'] : [];
        $leave = $this->category === null ? [] : array_values(array_filter(array_map(
            fn (mixed $id): ?int => is_numeric($id) ? ($this->category)((int) $id) : null,
            $left,
        ), 'is_int'));
        $meta = $settings[$key('meta_data')] ?? ['date', 'comments'];

        return [$type, [
            'count' => self::count($settings),
            // Categories are posts' own: another type's terms do not come in.
            'category' => is_int($term) && $kind === 'post' ? $term : null,
            'look' => $skin === 'cards' ? 'card' : 'plain',
            'image' => ($settings[$key('thumbnail')] ?? 'top') !== 'none',
            'date' => is_array($meta) && in_array('date', $meta, true),
            'excerpt' => ($settings[$key('show_excerpt')] ?? 'yes') === 'yes',
            'badge' => $skin === 'cards' && ($settings['cards_show_badge'] ?? 'yes') === 'yes' && $kind === 'post',
            'author' => is_array($meta) && in_array('author', $meta, true),
            'format' => self::dates($this->dates),
            'more' => ($settings[$key('show_read_more')] ?? 'yes') === 'yes'
                ? mb_substr(self::string($settings[$key('read_more_text')] ?? 'Read More »'), 0, 100) : '',
            'tag' => self::tag($settings[$key('title_tag')] ?? 'h3'),
            'type' => $kind,
            'order' => self::order($settings['posts_orderby'] ?? null, $settings['posts_order'] ?? null),
            'leave' => $kind === 'post' ? $leave : [],
        ]];
    }

    /** Lumos's shape nearest to an Elementor item ratio, a height over a width: 2 / 3 for 1.45. */
    private static function shape(mixed $value): ?string
    {
        if (!is_array($value) || !is_numeric($value['size'] ?? null) || (float) $value['size'] <= 0) {
            return null;
        }
        $ratio = 1 / (float) $value['size'];
        $shapes = ['1 / 1' => 1.0, '3 / 2' => 1.5, '4 / 3' => 4 / 3, '2 / 3' => 2 / 3, '3 / 4' => 0.75, '9 / 16' => 0.5625,
            '16 / 9' => 16 / 9, '21 / 9' => 21 / 9];
        uasort($shapes, static fn (float $a, float $b): int => abs(log($a / $ratio)) <=> abs(log($b / $ratio)));

        return (string) array_key_first($shapes);
    }

    /**
     * The posts block's date format nearest to WordPress's: long when it names the month, iso when the year comes
     * first, short when the day does. Long when the old site did not say, as its sites mostly write them.
     */
    private static function dates(string $format): string
    {
        return match (true) {
            $format === '' || preg_match('/(?<!\\\\)[FM]/', $format) === 1 => 'long',
            $format[0] === 'Y' => 'iso',
            default => 'short',
        };
    }

    /** The order of a list of posts as WordPress names it, as the posts block has it: newest, oldest, title or random. */
    private static function order(mixed $by, mixed $direction): string
    {
        return match (strtolower(self::string($by))) {
            'rand' => 'random',
            'title', 'post_title' => 'title',
            'date', 'post_date' => strtolower(self::string($direction)) === 'asc' ? 'oldest' : 'newest',
            default => 'newest',
        };
    }

    /**
     * Essential Addons' post grid: how many posts of which type, in how many columns (three, two on a tablet, one on a
     * phone unless it said otherwise), in which order, and which parts show. Its meta is the author and the date together. Its
     * filters and its hover effects have no setting in the posts block and are left out.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     * @return array{string, array<string, mixed>}
     */
    private function postGrid(array $settings, array &$style): array
    {
        $type = 'posts';
        $kind = $settings['post_type'] ?? 'post';
        $kind = is_string($kind) && $kind !== '' && $kind !== 'post' ? Types::keyOf($kind) : 'post';
        $columns = static fn (string $suffix): ?int
            => preg_match('/(\d+)$/', self::string($settings['eael_post_grid_columns' . $suffix] ?? ''), $found) === 1
                ? (int) $found[1] : null;
        foreach (['' => 3, '_tablet' => 2, '_mobile' => 1] as $suffix => $default) {
            $count = $columns($suffix) ?? $default;
            if ($count >= 1 && $count <= 6) {
                $device = $suffix === '' ? 'desktop' : substr($suffix, 1);
                $this->put($style, $device, 'grid.grid-template-columns', 'repeat(' . $count . ',minmax(0,1fr))', $type);
            }
        }
        $shown = static fn (string $key): bool => ($settings[$key] ?? 'yes') === 'yes';
        $meta = $shown('eael_show_meta');

        return [$type, [
            'count' => max(1, min(12, is_numeric($settings['posts_per_page'] ?? null) ? (int) $settings['posts_per_page'] : 4)),
            'category' => null,
            'look' => 'card',
            'image' => $shown('eael_show_image'),
            'date' => $meta,
            'excerpt' => $shown('eael_show_excerpt'),
            'badge' => false,
            'author' => $meta,
            'format' => self::dates($this->dates),
            'more' => $shown('eael_show_read_more_button')
                ? mb_substr(self::string($settings['read_more_button_text'] ?? 'Read More'), 0, 100) : '',
            'tag' => self::tag($settings['title_tag'] ?? 'h2'),
            'type' => $kind,
            'order' => self::order($settings['orderby'] ?? null, $settings['order'] ?? null),
        ]];
    }

    /**
     * Elementor Pro's table of contents: its title, the heading levels it lists (h2 to h6 unless it said which) and
     * whether they are numbered or bulleted. A container selector limits it to the post content. Its looks, its excluded headings and its
     * collapsing have no setting in the block and are left out.
     *
     * @param array<string, mixed> $settings
     * @return array{string, array<string, mixed>}
     */
    private function contents(array $settings): array
    {
        $tags = is_array($settings['headings_by_tags'] ?? null) ? $settings['headings_by_tags'] : ['h2', 'h3', 'h4', 'h5', 'h6'];
        $levels = [];
        foreach ($tags as $tag) {
            if (is_string($tag) && preg_match('/^h([1-6])$/', $tag, $found) === 1) {
                $levels[] = (int) $found[1];
            }
        }
        $levels = array_values(array_unique($levels));
        sort($levels);

        return ['toc', [
            'title' => mb_substr(trim(strip_tags(self::string($settings['title'] ?? 'Table of Contents'))), 0, 200),
            'levels' => $levels,
            'numbers' => ($settings['marker_view'] ?? 'numbers') === 'numbers',
            // Any container selector: on a post template the article body is the nearest fit.
            'scope' => trim(self::string($settings['container'] ?? '')) !== '' ? 'content' : '',
        ]];
    }

    /**
     * Elementor Pro's sitemap: its lists of pages, posts, categories or tags, with Elementor's defaults where a list sets
     * nothing. A list of another type is left out; a hierarchy comes in flat.
     *
     * @param array<string, mixed> $settings
     * @return array{string, array<string, mixed>}
     */
    private static function sitemap(array $settings): array
    {
        $sections = [];
        // Elementor keeps a new sitemap's two lists only once they are edited.
        $items = $settings['sitemap_items']
            ?? [['sitemap_title' => 'Pages'], ['sitemap_type' => 'taxonomy', 'sitemap_title' => 'Categories']];
        foreach (is_array($items) ? $items : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $terms = ($item['sitemap_type'] ?? 'post_type') === 'taxonomy';
            $source = self::string($terms ? $item['sitemap_source_taxonomy'] ?? 'category' : $item['sitemap_source_post_type'] ?? 'page');
            $source = ['post_tag' => 'tag'][$source] ?? $source;
            if (!in_array($source, $terms ? ['category', 'tag'] : ['page', 'post'], true)) {
                continue;
            }
            $by = self::string($terms ? $item['sitemap_orderby_taxonomy'] ?? 'name' : $item['sitemap_orderby_post_type'] ?? 'post_date');
            $down = ($item['sitemap_order'] ?? 'desc') !== 'asc';
            $sections[] = [
                'source' => $source,
                'title' => self::string($item['sitemap_title'] ?? ''),
                'order' => match (true) {
                    $terms || $by === 'post_title' => $down ? 'za' : 'az',
                    default => $down ? 'newest' : 'oldest',
                },
                'empty' => ($item['sitemap_hide_empty'] ?? 'yes') !== 'yes',
            ];
        }

        return ['sitemap', [
            'sections' => $sections,
            'columns' => (int) self::string($settings['sitemap_columns'] ?? '4'),
            'tag' => self::string($settings['sitemap_title_tag'] ?? 'h2'),
        ]];
    }

    /**
     * Elementor's Google Maps widget: its address, zoom and height.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     * @return array{string, array<string, mixed>}
     */
    private function map(array $settings, array &$style): array
    {
        $this->each($settings, 'height', $style, 'frame.height', 'map', fn (mixed $value): ?string => self::slider($value));
        $zoom = $settings['zoom']['size'] ?? 10;

        return ['map', [
            'address' => self::string($settings['address'] ?? 'London Eye, London, United Kingdom'),
            'zoom' => is_numeric($zoom) ? (int) $zoom : 10,
        ]];
    }

    /**
     * Elementor Pro's search form, or Essential Addons' advanced search, whose results show as the visitor types:
     * a search block with their texts and colours. What the advanced search adds (categories, popular words) is
     * left out.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     * @return array{string, array<string, mixed>}
     */
    private function search(array $settings, array &$style, bool $live): array
    {
        $parts = $live
            ? ['search_button_text_color' => 'button.color', 'search_button_bg_color' => 'button.background-color']
            : ['input_text_color' => 'input.color', 'input_background_color' => 'input.background-color',
                'button_text_color' => 'button.color', 'button_background_color' => 'button.background-color'];
        foreach ($parts as $name => $property) {
            $this->put($style, 'desktop', $property, $this->color($settings, $name), 'search');
        }
        $sides = fn (mixed $value): ?string => self::dimensions($value);
        $this->each($settings, $live ? 'search_field_padding_radius' : 'border_radius', $style, 'input.border-radius', 'search', $sides);
        $this->each($settings, $live ? 'search_button_padding_radius' : 'border_radius', $style, 'button.border-radius', 'search', $sides);

        return ['search', [
            'placeholder' => self::string($settings[$live ? 'search_field_placeholder_text' : 'placeholder'] ?? ''),
            'button' => self::string($settings[$live ? 'search_field_button_text' : 'button_text'] ?? ''),
            'live' => $live,
        ]];
    }

    /**
     * Elementor's video widget, when it shows a YouTube video: its start, its shape and its poster, the image set
     * over it or else YouTube's own picture of it, copied in at import. Other videos are reported.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     * @return array{string, array<string, mixed>}
     */
    private function player(array $settings, array &$style): array
    {
        $kind = $settings['video_type'] ?? 'youtube';
        if ($kind !== 'youtube' || preg_match(self::YOUTUBE, self::string($settings['youtube_url'] ?? ''), $match) !== 1) {
            return ['missing', ['widget' => 'video']];
        }
        $ratios = ['169' => '16 / 9', '219' => '21 / 9', '43' => '4 / 3', '32' => '3 / 2', '11' => '1 / 1', '916' => '9 / 16'];
        $this->put($style, 'desktop', 'frame.aspect-ratio', $ratios[$settings['aspect_ratio'] ?? ''] ?? null, 'video');
        $overlay = $settings['image_overlay'] ?? null;
        $poster = ($settings['show_image_overlay'] ?? '') === 'yes' && is_array($overlay) && is_numeric($overlay['id'] ?? null)
            ? ($this->media)((int) $overlay['id'])
            : ($this->poster === null ? null : ($this->poster)($match[1]));
        $start = $settings['start'] ?? 0;

        return ['video', [
            'youtube' => $match[1],
            'start' => is_numeric($start) ? max(0, min(86400, (int) $start)) : 0,
            'media' => $poster['id'] ?? null,
            'alt' => $poster['alt'] ?? '',
        ]];
    }

    /**
     * A section's YouTube background video, its fallback image the poster the section shows until it plays, or
     * always where the site does not allow YouTube. A video from elsewhere is reported.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     * @return array{video?: array{youtube: string, start: int}}
     */
    private function video(array $settings, array &$style): array
    {
        if (($settings['background_background'] ?? '') !== 'video') {
            return [];
        }
        $youtube = preg_match(self::YOUTUBE, self::string($settings['background_video_link'] ?? ''), $match) === 1 ? $match[1] : null;
        $fallback = $settings['background_video_fallback'] ?? null;
        $poster = is_array($fallback) && is_numeric($fallback['id'] ?? null) ? ($this->media)((int) $fallback['id']) : null;
        // With no image of its own, YouTube's picture of the video, so a site that does not allow YouTube still shows it.
        if ($poster === null && $youtube !== null && $this->poster !== null) {
            $poster = ($this->poster)($youtube);
        }
        if ($poster !== null) {
            $this->put($style, 'desktop', 'background-image', 'url(' . $poster['src'] . ')', 'section');
            $this->put($style, 'desktop', 'background-position', 'center center', 'section');
            $this->put($style, 'desktop', 'background-size', 'cover', 'section');
        }
        if ($youtube === null) {
            $this->missing['background video'] = ($this->missing['background video'] ?? 0) + 1;

            return [];
        }
        $start = $settings['background_video_start'] ?? 0;

        return ['video' => ['youtube' => $youtube, 'start' => is_numeric($start) ? max(0, min(86400, (int) $start)) : 0]];
    }

    /**
     * A section's, column's or container's overlay over its background: a colour or a gradient, at Elementor's opacity
     * (half by default).
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     */
    private function overlay(array $settings, array &$style, string $type): void
    {
        [$key, $value] = match ($settings['background_overlay_background'] ?? '') {
            'classic' => ['overlay.background-color', $this->color($settings, 'background_overlay_color')],
            'gradient' => ['overlay.background-image', $this->gradient($settings, 'background_overlay_')],
            default => ['', null],
        };
        if ($value === null) {
            return;
        }
        $this->put($style, 'desktop', $key, $value, $type);
        $opacity = $settings['background_overlay_opacity']['size'] ?? 0.5;
        $this->put($style, 'desktop', 'overlay.opacity', is_numeric($opacity) ? self::number((float) $opacity) : null, $type);
    }

    /**
     * Elementor's two-colour gradient under $prefix, with its defaults: linear from the top, the second colour
     * Elementor's pink, unless it is present and empty. Null without a first colour, which Elementor would not draw either.
     *
     * @param array<string, mixed> $settings
     */
    private function gradient(array $settings, string $prefix): ?string
    {
        $from = $this->color($settings, $prefix . 'color');
        if ($from === null) {
            return null;
        }
        // Elementor draws no gradient when the second colour is cleared: the first one stays, alone.
        $to = $this->color($settings, $prefix . 'color_b') ?? (array_key_exists($prefix . 'color_b', $settings) ? $from : '#f2295b');
        $stop = static fn (mixed $value, int $default): string => self::number(
            max(0.0, min(100.0, is_numeric($value['size'] ?? null) ? (float) $value['size'] : $default)),
        ) . '%';
        $angle = $settings[$prefix . 'gradient_angle']['size'] ?? 180;
        $position = $settings[$prefix . 'gradient_position'] ?? 'center center';
        $start = ($settings[$prefix . 'gradient_type'] ?? 'linear') === 'radial'
            ? 'radial-gradient(at ' . (is_string($position) ? $position : 'center center')
            : 'linear-gradient(' . (is_numeric($angle) ? (int) $angle % 360 : 180) . 'deg';

        return $start . ', ' . $from . ' ' . $stop($settings[$prefix . 'color_stop'] ?? null, 0) . ', '
            . $to . ' ' . $stop($settings[$prefix . 'color_b_stop'] ?? null, 100) . ')';
    }

    /**
     * Elementor Pro's sticky: kept at the top or the bottom of the window, at its offset, on the devices it names, and
     * above what scrolls under it, as Elementor puts it. Within its parent: a section stays for the whole page, a widget
     * only beside its column.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     */
    private function sticky(array $settings, array &$style, string $type, bool $above): void
    {
        $edge = $settings['sticky'] ?? '';
        if ($edge !== 'top' && $edge !== 'bottom') {
            return;
        }
        $on = is_array($settings['sticky_on'] ?? null) ? $settings['sticky_on'] : array_keys(self::DEVICES);
        $previous = 'static';
        foreach (self::DEVICES as $device => $suffix) {
            // Each device inherits the larger one's value: written only where it changes.
            $position = in_array($device, $on, true) ? 'sticky' : 'static';
            if ($position !== $previous) {
                $this->put($style, $device, 'position', $position, $type);
            }
            $previous = $position;
            $offset = $settings['sticky_offset' . $suffix] ?? ($device === 'desktop' ? 0 : null);
            $this->put($style, $device, $edge, is_numeric($offset) ? ((int) $offset === 0 ? '0' : (int) $offset . 'px') : null, $type);
        }
        $this->put($style, 'desktop', 'z-index', $above ? '99' : null, $type);
    }

    /**
     * Elementor typography under $group (typography, typography_title, …), custom or from the kit, on the part $part.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     */
    private function typography(array $settings, string $group, string $part, array &$style, string $type, ?string $default = null): void
    {
        $global = $settings['__globals__'][$group . '_typography'] ?? null;
        $id = is_string($global) && preg_match('/[?&]id=([A-Za-z0-9_-]+)/', $global, $match) === 1 ? $match[1] : null;
        // A widget that sets no typography takes its kind's default from the kit, as Elementor does.
        $id ??= ($settings[$group . '_typography'] ?? '') === 'custom' ? null : $default;
        if ($id !== null && isset($this->fonts[$id])) {
            $settings = self::rename($this->fonts[$id], 'typography', $group) + $settings;
        } elseif (($settings[$group . '_typography'] ?? '') !== 'custom') {
            return;
        }
        $family = $settings[$group . '_font_family'] ?? '';
        $this->put($style, 'desktop', $part . 'font-family', is_string($family) && $family !== '' ? '"' . $family . '"' : null, $type);
        $keywords = [
            'font_weight' => 'font-weight', 'font_style' => 'font-style',
            'text_transform' => 'text-transform', 'text_decoration' => 'text-decoration',
        ];
        foreach ($keywords as $key => $property) {
            $value = $settings[$group . '_' . $key] ?? '';
            $this->put($style, 'desktop', $part . $property, is_scalar($value) && $value !== '' ? (string) $value : null, $type);
        }
        foreach (['font_size' => 'font-size', 'letter_spacing' => 'letter-spacing', 'line_height' => 'line-height'] as $key => $property) {
            // A line height without a unit is a multiple of the font size.
            $this->each($settings, $group . '_' . $key, $style, $part . $property, $type, static fn (mixed $value): ?string
                => is_array($value) && ($value['unit'] ?? '') === '' ? self::plain($value) : self::slider($value));
        }
    }

    /**
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     */
    private function align(array $settings, string $key, array &$style, string $type): void
    {
        $this->each($settings, $key, $style, 'text-align', $type, self::keyword(...));
    }

    /**
     * A colour, or the kit's global colour the element points at instead.
     *
     * @param array<string, mixed> $settings
     */
    private function color(array $settings, string $key, ?string $default = null): ?string
    {
        $global = $settings['__globals__'][$key] ?? null;
        if (is_string($global) && preg_match('/[?&]id=([A-Za-z0-9_-]+)/', $global, $match) === 1 && isset($this->colors[$match[1]])) {
            return $this->global($match[1]);
        }
        $value = $settings[$key] ?? null;
        if (is_string($value) && $value !== '') {
            return $value;
        }

        // A widget that sets no colour takes its kind's default from the kit, as Elementor does.
        return $default === null ? null : $this->global($default);
    }

    /** One of the kit's global colours, as the brand colour the import makes of it (Palette), so it changes in one place. */
    private function global(string $id): ?string
    {
        if (!isset($this->colors[$id])) {
            return null;
        }
        $key = Palette::key($id);

        return $key === null ? $this->colors[$id] : 'var(--l-c-' . $key . ')';
    }

    /**
     * Keeps a setting as $property on each device that has a value of its own, converted by $convert.
     *
     * @param array<string, mixed>                 $settings
     * @param array<string, array<string, string>> $style
     * @param \Closure(mixed): ?string             $convert
     */
    private function each(array $settings, string $key, array &$style, string $property, string $type, \Closure $convert): void
    {
        foreach (self::DEVICES as $device => $suffix) {
            if (isset($settings[$key . $suffix])) {
                $this->put($style, $device, $property, $convert($settings[$key . $suffix]), $type);
            }
        }
    }

    /**
     * Keeps a style value if Lumos can draw it; leaves it out if not.
     *
     * @param array<string, array<string, string>> $style
     */
    private function put(array &$style, string $device, string $key, ?string $value, string $type): void
    {
        if ($value === null || $value === '') {
            return;
        }
        try {
            Styles::clean([$device => [$key => $value]], $type === self::KIT ? SiteStyle::PARTS : Blocks::parts($type));
        } catch (ValidationException) {
            return;
        }
        $style[$device][$key] = $value;
    }

    // ---- Values -------------------------------------------------------------------------------------

    /**
     * Elementor's four sides, as a box: "10px 0px 10px 0px".
     */
    private static function dimensions(mixed $value): ?string
    {
        if (!is_array($value)) {
            return null;
        }
        $unit = in_array($value['unit'] ?? 'px', self::UNITS, true) ? (string) ($value['unit'] ?? 'px') : 'px';
        $sides = [];
        $any = false;
        foreach (['top', 'right', 'bottom', 'left'] as $side) {
            $number = $value[$side] ?? '';
            $any = $any || is_numeric($number);
            $sides[] = is_numeric($number) ? self::number((float) $number) . $unit : '0px';
        }

        return $any ? implode(' ', $sides) : null;
    }

    /** Elementor's size with a unit, {"unit": "px", "size": 20}, as "20px". */
    private static function slider(mixed $value): ?string
    {
        if (!is_array($value) || !is_numeric($value['size'] ?? null)) {
            return null;
        }
        $unit = $value['unit'] ?? 'px';

        return in_array($unit, self::UNITS, true) ? self::number((float) $value['size']) . $unit : null;
    }

    /** A size without its unit, for a line height given as a multiple. */
    private static function plain(mixed $value): ?string
    {
        return is_array($value) && is_numeric($value['size'] ?? null) ? self::number((float) $value['size']) : null;
    }

    private static function number(float $number): string
    {
        return rtrim(rtrim(number_format($number, 4, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * How many posts a posts widget lists, as Lumos lists them: 1 to 12.
     *
     * @param array<string, mixed> $settings
     */
    private static function count(array $settings): int
    {
        // Kept per skin, as classic_posts_per_page or cards_posts_per_page; Elementor shows 6 when it is not set.
        $skin = is_string($settings['_skin'] ?? null) && $settings['_skin'] !== '' ? $settings['_skin'] : 'classic';

        return max(1, min(12, (int) ($settings[$skin . '_posts_per_page'] ?? $settings['posts_per_page'] ?? 6)));
    }

    /** A setting that names a CSS keyword as it is, such as an alignment. */
    /**
     * Elementor's entrance animation per device, as the nearest of Lumos's, with its speed and delay. Animations that
     * only draw attention (pulse, shake and the like) are left out.
     *
     * @param array<string, mixed>                  $settings
     * @param array<string, array<string, string>>  $style
     */
    private function animation(array $settings, array &$style, string $type, string $prefix): void
    {
        $name = static fn (mixed $value): ?string => is_string($value) ? match (true) {
            $value === 'none' => 'none',
            preg_match('/^(?:fade|slide)In(?:Up|Down|Left|Right)$/D', $value) === 1
                => 'l-' . strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $value)),
            str_starts_with($value, 'zoomIn') => 'l-zoom-in',
            str_starts_with($value, 'bounceIn') => 'l-bounce-in',
            $value === 'fadeIn' || str_starts_with($value, 'rotateIn') || str_starts_with($value, 'lightSpeedIn') || $value === 'rollIn'
                => 'l-fade-in',
            default => null,
        } : null;
        $before = $style;
        $this->each($settings, $prefix . 'animation', $style, 'animation-name', $type, $name);
        if ($style === $before) {
            return;
        }
        $speed = $settings['animation_duration'] ?? '';
        $speed = match ($speed) {
            'slow' => '2s',
            'fast' => '0.75s',
            default => null,
        };
        $this->put($style, 'desktop', 'animation-duration', $speed, $type);
        $delay = $settings[$prefix . 'animation_delay'] ?? null;
        $this->put($style, 'desktop', 'animation-delay', is_numeric($delay) && $delay > 0 ? min(99999, (int) $delay) . 'ms' : null, $type);
    }

    private static function keyword(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function border(mixed $value): ?string
    {
        return is_string($value) && in_array($value, ['solid', 'double', 'dotted', 'dashed', 'groove', 'none'], true) ? $value : null;
    }

    /**
     * A link setting's address; one Elementor fills from a tag is read from the tag: a link to an entry of the old
     * site becomes its ?p= address there, which the import rewrites to the entry here. A popup tag becomes a #popup- link.
     *
     * @param array<string, mixed> $settings
     */
    private function link(array $settings, string $key): string
    {
        $tag = $settings['__dynamic__'][$key] ?? null;
        if (is_string($tag) && preg_match('/name="([a-z-]+)" settings="([^"]*)"/', $tag, $match) === 1) {
            $options = json_decode(rawurldecode($match[2]), true);
            $options = is_array($options) ? $options : [];
            return match ($match[1]) {
                'internal-url' => is_numeric($options['post_id'] ?? null) && $this->address !== ''
                    ? $this->address . '?p=' . (int) $options['post_id'] : '',
                'contact-url' => match ($options['link_type'] ?? '') {
                    'email' => 'mailto:' . (string) ($options['mail_to'] ?? ''),
                    'tel' => 'tel:' . (string) ($options['tel_number'] ?? ''),
                    default => '',
                },
                // The import points an open link at the popup it became; see ImportLinks::linkMap().
                'popup' => match ($options['action'] ?? 'open') {
                    'close' => ($options['do_not_show_again'] ?? '') === 'yes' ? '#popup-never' : '#popup-close',
                    default => is_numeric($options['popup'] ?? null) ? '#elementor-popup-' . (int) $options['popup'] : '',
                },
                default => '',
            };
        }
        $link = $settings[$key] ?? null;
        $url = is_array($link) && is_string($link['url'] ?? null) ? trim($link['url']) : '';

        // WordPress prints an address without a scheme as one on the web, as esc_url() does, not as a path.
        $path = $url === '' || str_contains($url, ':') || in_array($url[0], ['/', '#', '?'], true)
            || preg_match('/^[a-z0-9-]+?\.php/i', $url) === 1;

        return $path ? $url : 'http://' . $url;
    }

    /**
     * Elementor's shadow control under $group ({group}_box_shadow_type and {group}_box_shadow) as CSS.
     *
     * @param array<string, mixed> $settings
     */
    private static function shadow(array $settings, string $group): ?string
    {
        $shadow = $settings[$group . '_box_shadow'] ?? null;
        if (($settings[$group . '_box_shadow_type'] ?? '') !== 'yes' || !is_array($shadow)) {
            return null;
        }

        return implode(' ', array_map(
            static fn (string $part): string => self::number((float) ($shadow[$part] ?? 0)) . 'px',
            ['horizontal', 'vertical', 'blur', 'spread'],
        )) . ' ' . (is_string($shadow['color'] ?? null) ? $shadow['color'] : 'rgba(0,0,0,0.5)');
    }

    private static function tag(mixed $tag): string
    {
        return is_string($tag) && in_array($tag, Blocks::TAGS, true) ? $tag : 'h2';
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * The kit's typography keys under another group's name: typography_font_size as typography_title_font_size.
     *
     * @param array<string, mixed> $font
     * @return array<string, mixed>
     */
    private static function rename(array $font, string $from, string $to): array
    {
        $renamed = [];
        foreach ($font as $key => $value) {
            if (str_starts_with($key, $from . '_')) {
                $renamed[$to . substr($key, strlen($from))] = $value;
            }
        }
        $renamed[$to . '_typography'] = 'custom';

        return $renamed;
    }

    /**
     * @param array<mixed> $element
     * @return array<string, mixed>
     */
    private static function settings(array $element): array
    {
        return is_array($element['settings'] ?? null) ? $element['settings'] : [];
    }

    /**
     * @param array<mixed> $element
     * @return list<array<mixed>>
     */
    private static function children(array $element): array
    {
        $children = is_array($element['elements'] ?? null) ? $element['elements'] : [];

        return array_values(array_filter($children, static fn (mixed $child): bool => is_array($child) && self::forGuests($child)));
    }

    /**
     * Whether a visitor who is not signed in sees the element. Essential Addons' conditional logic can show an element
     * to signed-in visitors only, and this site has no visitor accounts yet; logic of any other kind is left as it is.
     *
     * @param array<mixed> $element
     */
    private static function forGuests(array $element): bool
    {
        $settings = self::settings($element);
        if (($settings['eael_cl_enable'] ?? '') !== 'yes') {
            return true;
        }
        $action = $settings['eael_cl_visibility_action'] ?? 'show';
        if ($action === 'forcefully_hide') {
            return false;
        }
        $guest = [];
        foreach (is_array($settings['eael_cl_logics'] ?? null) ? $settings['eael_cl_logics'] : [] as $logic) {
            if (!is_array($logic) || ($logic['logic_type'] ?? 'login_status') !== 'login_status') {
                return true;
            }
            $guest[] = ($logic['login_status_operand'] ?? 'logged_in') === 'not_logged_in';
        }
        if ($guest === []) {
            return true;
        }
        $matches = ($settings['eael_cl_action_apply_if'] ?? 'all') === 'any'
            ? in_array(true, $guest, true)
            : !in_array(false, $guest, true);

        return $action === 'hide' ? !$matches : $matches;
    }

    /**
     * A Lumos node with Elementor's id when it is a usable one, so a second import keeps the same ids.
     *
     * @param array<mixed>                         $element
     * @param array<string, array<string, string>> $style
     * @param array<string, mixed>                 $more
     * @return Node
     */
    private function node(array $element, string $type, array $style, array $more): array
    {
        $id = is_string($element['id'] ?? null) ? strtolower($element['id']) : '';
        if (preg_match('/^[a-z0-9]{1,16}$/D', $id) !== 1 || isset($this->ids[$id])) {
            do {
                $id = bin2hex(random_bytes(4));
            } while (isset($this->ids[$id]));
        }
        $this->ids[$id] = true;
        // In the order Layout::clean keeps: devices in order, properties sorted.
        $sorted = [];
        foreach (array_keys(self::DEVICES) as $device) {
            if (isset($style[$device])) {
                ksort($style[$device]);
                $sorted[$device] = $style[$device];
            }
        }

        return ['id' => $id, 'type' => $type]
            + (isset($more['content']) ? ['content' => $more['content']] : [])
            + ($sorted === [] ? [] : ['style' => $sorted])
            + (isset($more['video']) ? ['video' => $more['video']] : [])
            + (isset($more['children']) ? ['children' => $more['children']] : []);
    }
}
