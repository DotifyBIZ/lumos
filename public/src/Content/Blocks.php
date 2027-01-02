<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Modules;
use Dotify\Lumos\Settings;

/**
 * The blocks a layout's columns hold (docs/adr/0003) and the content each
 * stores:
 *
 *   heading  html: inline formatting, see Html::clean(); tag: h1-h6, p, div or span
 *   text     html: paragraphs, lists, quotes and headings, see Html::rich()
 *   image    media: an uploaded image, with its src, width and height; alt; url: a link
 *   button   label, url; icon: as an icon block's, or none; position: of the icon beside the label, left or right
 *   spacer   nothing: its height is a style
 *   divider  nothing: its line is a part to style
 *   counter  start, end, prefix, suffix, duration in ms, separator, title
 *   html     html, written only by people with content.html
 *   posts    count: how many of the newest posts it lists, 1 to 12; type: post, or the key of a content type (Types)
 *            whose entries it lists instead;
 *            layout: grid, or featured: the first large beside the others in a column;
 *            order: newest, oldest, title or random; format: the date's, short (6.10.2025), long (6 October 2025) or
 *            iso (2025-10-06)
 *   site-logo  nothing: it shows the logo of the site's settings, or its name
 *   menu     menu: the key of a menu (Menus), the theme's or the site's own; layout: horizontal or
 *            vertical; toggle: the width below which it folds behind a button, tablet, mobile or none
 *   anchor   anchor: the name a link to #name scrolls to; it draws nothing visible
 *   social   items: at most 20 links to the site's profiles, each a network (NETWORKS) and a url;
 *            site: whether it draws the profiles of the site's settings (Contact) in their place
 *   contact  field: one of the site's contact details (Contact::FIELDS), drawn as the settings have it
 *   icon     icon: a name of the icon set, media:<id>, an SVG of the library (Icons), or none; url: a link
 *   icon-box icon; title and text: inline formatting, see Html::clean(); url; tag: the title's, h1-h6, p,
 *            div or span; position: of the icon beside the text, top, left or right
 *   image-box  as an image (media, src, width, height, alt, url) with an icon box's title, text, tag and position
 *   icon-list  items: at most 50, each an icon, text (inline formatting) and a url; layout: vertical or horizontal
 *   call-to-action  as an image (media, src, width, height, alt, url) with an icon box's title, text, tag and position,
 *            and button: its label, or none; link: what the url links, the button or the whole box; skin: classic,
 *            the image above or beside the text, or cover, the text on the image; ribbon: a corner's label, or none;
 *            zoom: whether the image grows under the pointer
 *   gallery  images: at most 300, each a media id copied from the library with its own alt text;
 *            lightbox: whether a click shows the image large, with the others a key or a swipe away
 *   carousel images as a gallery's, each with a url and a caption, in a row that slides; arrows, dots: whether
 *            they show; autoplay: whether it slides on its own, every delay milliseconds, 1000-20000; loop: whether it
 *            starts again after the last
 *   lottie   a Lottie animation (Bodymovin JSON) of the library: media, src, width and height as an image's;
 *            loop: whether it plays again after the last frame; label: its text alternative, or empty for a decoration
 *   calendar events: at most 200, each a title, start and end (a day, or a day and time, see moment(); the end
 *            may be empty), all: whether it lasts the day, url: a link, and text: a description in plain text
 *   accordion items: at most 50, each a title and its text, rich as a text block's; single: one open at a time;
 *            open: the first open at first; icon and active: the icons closed and open, or none; position: the
 *            icon's, start or end; tag: the titles', h1-h6, or span
 *   tabs     items: at most 50, each a title and its text, as an accordion's; layout: the titles in a row,
 *            horizontal, or a column beside the text, vertical
 *   toc      a table of contents: the page's headings of the levels in levels (1-6, at most six, each once), as links
 *            to them (Toc), numbered or bulleted; title: its title, or the default when empty;
 *            scope: content to list only the headings in the post content, empty for the whole page
 *   sitemap  sections: at most ten lists of the site's live pages, posts, categories or tags, each with its
 *            source (page, post, category or tag), title, order (newest, oldest, az or za; terms go by name)
 *            and empty: whether terms with no live post show too; columns: 1-6; tag: the titles' tag
 *   form     a form, its fields and what happens once it is sent: see Forms
 *   search   a box that searches the site; placeholder and button: their texts; live: whether the first
 *            results show as the visitor types
 *   module   module: the key of a module (Modules); item: what of it to draw, as the module names it, which its
 *            filter block.<module> draws; nothing while the module is off
 *   missing  widget: an imported Elementor widget Lumos has no block for yet; it keeps its place,
 *            shows in the editor and draws nothing on the site
 *
 * A post template (see SiteController) also holds the post's own parts,
 * drawn from the post the view shares: post-title (tag), post-content,
 * post-image, post-excerpt, post-date, post-terms, post-author (the author's picture or initials, name and bio),
 * post-comments (where the post's comments and their form show; below the text when the template has none),
 * post-info (items: at most 20, each a
 * type of FACTS, an icon, before: a text before it, taxonomy: category or
 * tag, for terms, and text, for custom; layout: horizontal or vertical) and
 * post-navigation (previous and next: the links' labels; titles, arrows:
 * whether they show; category: only posts sharing a category).
 *
 * content() keeps only these shapes, so what is stored is safe to draw. The
 * template blocks/<type>.php draws a block; a theme overrides one by shipping
 * its own.
 */
final class Blocks
{
    /** Type => the parts its styles may name; a template draws a part with the class l-<type>__<part>. */
    public const TYPES = [
        'heading' => ['title'],
        'headline' => ['title', 'words'],
        'text' => [],
        'image' => ['img'],
        'button' => ['link'],
        'spacer' => [],
        'divider' => ['line'],
        'counter' => ['number', 'title'],
        'html' => [],
        'posts' => ['grid', 'card', 'image', 'text', 'title', 'date', 'excerpt', 'more', 'badge'],
        'menu' => ['list', 'link', 'dropdown', 'toggle'],
        'site-logo' => ['img', 'name'],
        // The language shown is current, not link, so its colour holds whatever order styles come in.
        'languages' => ['list', 'link', 'current'],
        'account' => ['list', 'link'],
        'anchor' => [],
        'social' => ['list', 'icon'],
        'contact' => ['link'],
        'icon' => ['icon'],
        'icon-box' => ['box', 'icon', 'title', 'text'],
        'image-box' => ['box', 'media', 'img', 'title', 'text'],
        'icon-list' => ['list', 'item', 'icon', 'text'],
        'call-to-action' => ['box', 'media', 'overlay', 'content', 'title', 'text', 'button', 'ribbon'],
        'gallery' => ['grid', 'item', 'img'],
        'carousel' => ['track', 'slide', 'img', 'arrow', 'dots'],
        'video' => ['frame', 'play'],
        'lottie' => [],
        'share' => ['list', 'item'],
        'map' => ['frame'],
        'pricing' => ['box', 'title', 'price', 'currency', 'period', 'list', 'item', 'button', 'ribbon'],
        'calendar' => ['grid', 'month', 'day', 'event', 'list', 'item', 'title', 'time', 'text'],
        'accordion' => ['list', 'item', 'title', 'icon', 'label', 'text'],
        // The titles are title, the chosen one current instead, so either's colour holds whatever order styles come in.
        'tabs' => ['box', 'bar', 'title', 'current', 'panel'],
        'toc' => ['title', 'list', 'item', 'link'],
        'sitemap' => ['section', 'title', 'list', 'item', 'link'],
        'form' => ['form', 'field', 'label', 'input', 'button', 'message'],
        'search' => ['form', 'input', 'button', 'results'],
        'post-title' => ['title'],
        'post-content' => [],
        'post-image' => ['img'],
        'post-excerpt' => [],
        'post-date' => [],
        'post-terms' => ['link'],
        'post-author' => ['avatar', 'name', 'bio'],
        'post-comments' => [],
        'post-info' => ['list', 'item', 'icon', 'text'],
        'post-navigation' => ['link', 'label', 'title', 'arrow', 'separator'],
        'module' => [],
        'missing' => [],
    ];

    /** Type => the part whose hover its other parts' hover styles follow, as Elementor's lists colour an item's icon. */
    public const HOVER_ON = ['icon-list' => 'item', 'call-to-action' => 'box', 'post-info' => 'item', 'post-navigation' => 'link'];

    /** What a post-info item tells of the post: its author, date, time, categories or tags, or a text of its own. */
    public const FACTS = ['author', 'date', 'time', 'terms', 'custom'];

    /** Types whose script, public/assets/blocks/<type>.js, a page loads when it has one. */
    public const SCRIPTS = ['counter', 'menu', 'gallery', 'video', 'share', 'map', 'headline', 'tabs', 'carousel', 'search', 'lottie'];

    /** How a headline's words change: typed letter by letter, or faded one into the next. */
    public const EFFECTS = ['typing', 'fade'];

    /** Where a share block sends the page: networks, an email, or the printer. */
    public const SHARES = ['facebook', 'x', 'linkedin', 'email', 'print'];

    /** The networks a social block draws an icon for; link is any other address. */
    public const NETWORKS = ['facebook', 'instagram', 'x', 'linkedin', 'youtube', 'tiktok', 'email', 'phone', 'link'];

    public const TAGS = ['h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div', 'span'];

    private const SEPARATORS = ['', ',', '.', ' ', "'"];

    /** The fields an icon box and an image box share. */
    private const BOX = ['title' => ['string'], 'text' => ['string'], 'tag' => ['string'], 'position' => ['string']];

    /** Field => its types, as content() keeps them: what a template prints as it is. */
    private const SHAPES = [
        'heading' => ['html' => ['string'], 'tag' => ['string']],
        'headline' => [
            'before' => ['string'], 'words' => ['array'], 'after' => ['string'], 'tag' => ['string'], 'effect' => ['string'],
            'delay' => ['int'],
        ],
        'text' => ['html' => ['string']],
        'image' => [
            'media' => ['int', 'null'], 'src' => ['string', 'null'], 'width' => ['int', 'null'], 'height' => ['int', 'null'],
            'alt' => ['string'], 'url' => ['string'],
        ],
        // An icon and its side came later than a button: one saved without them is still drawn.
        'button' => ['label' => ['string'], 'url' => ['string'], 'icon' => ['string', 'null'], 'position' => ['string', 'null']],
        'spacer' => [],
        'divider' => [],
        'counter' => [
            'start' => ['int', 'float'], 'end' => ['int', 'float'], 'prefix' => ['string'], 'suffix' => ['string'], 'duration' => ['int'],
            'separator' => ['string'], 'title' => ['string'],
        ],
        'html' => ['html' => ['string']],
        // Saved before posts had more than a count, the rest may be missing; the template fills it in.
        'posts' => [
            'count' => ['int'], 'category' => ['int', 'null'], 'look' => ['string', 'null'], 'image' => ['bool', 'null'],
            'date' => ['bool', 'null'], 'excerpt' => ['bool', 'null'], 'more' => ['string', 'null'], 'tag' => ['string', 'null'],
            'type' => ['string', 'null'], 'badge' => ['bool', 'null'], 'author' => ['bool', 'null'], 'format' => ['string', 'null'],
            'layout' => ['string', 'null'], 'order' => ['string', 'null'], 'leave' => ['array', 'null'],
        ],
        'menu' => ['menu' => ['string'], 'layout' => ['string'], 'toggle' => ['string']],
        'site-logo' => [],
        'languages' => [],
        'account' => [],
        'anchor' => ['anchor' => ['string']],
        'social' => ['items' => ['array'], 'site' => ['bool', 'null']],
        'contact' => ['field' => ['string']],
        'icon' => ['icon' => ['string'], 'url' => ['string']],
        'icon-box' => self::BOX + ['icon' => ['string'], 'url' => ['string']],
        'image-box' => self::BOX + [
            'media' => ['int', 'null'], 'src' => ['string', 'null'], 'width' => ['int', 'null'], 'height' => ['int', 'null'],
            'alt' => ['string'], 'url' => ['string'],
        ],
        'icon-list' => ['items' => ['array'], 'layout' => ['string']],
        'call-to-action' => self::BOX + [
            'media' => ['int', 'null'], 'src' => ['string', 'null'], 'width' => ['int', 'null'], 'height' => ['int', 'null'],
            'alt' => ['string'], 'url' => ['string'], 'button' => ['string'], 'link' => ['string'], 'skin' => ['string'],
            'ribbon' => ['string'], 'zoom' => ['bool'],
        ],
        'gallery' => ['images' => ['array'], 'lightbox' => ['bool']],
        'carousel' => [
            'images' => ['array'], 'arrows' => ['bool'], 'dots' => ['bool'], 'autoplay' => ['bool'], 'delay' => ['int'], 'loop' => ['bool'],
        ],
        'share' => ['networks' => ['array'], 'labels' => ['bool']],
        'map' => ['address' => ['string'], 'zoom' => ['int']],
        'pricing' => [
            'title' => ['string'], 'tag' => ['string'], 'price' => ['string'], 'sale' => ['string'], 'currency' => ['string'],
            'after' => ['bool'], 'period' => ['string'], 'features' => ['array'], 'button' => ['string'], 'url' => ['string'],
            'ribbon' => ['string'],
        ],
        'video' => [
            'youtube' => ['string'], 'start' => ['int'], 'media' => ['int', 'null'], 'src' => ['string', 'null'],
            'width' => ['int', 'null'], 'height' => ['int', 'null'], 'alt' => ['string'], 'url' => ['string'],
        ],
        'lottie' => [
            'media' => ['int', 'null'], 'src' => ['string', 'null'], 'width' => ['int', 'null'], 'height' => ['int', 'null'],
            'loop' => ['bool'], 'label' => ['string'],
        ],
        'calendar' => ['events' => ['array']],
        'accordion' => [
            'items' => ['array'], 'single' => ['bool'], 'open' => ['bool'], 'icon' => ['string'], 'active' => ['string'],
            'position' => ['string'], 'tag' => ['string'],
        ],
        'tabs' => ['items' => ['array'], 'layout' => ['string']],
        'form' => [
            'name' => ['string'], 'fields' => ['array'], 'button' => ['string'], 'success' => ['string'], 'email' => ['string'],
            'subject' => ['string'], 'labels' => ['bool'], 'mark' => ['bool'], 'redirect' => ['string'],
        ],
        'search' => ['placeholder' => ['string'], 'button' => ['string'], 'live' => ['bool']],
        'toc' => ['title' => ['string'], 'levels' => ['array'], 'numbers' => ['bool'], 'scope' => ['string']],
        'sitemap' => ['sections' => ['array'], 'columns' => ['int'], 'tag' => ['string']],
        'post-title' => ['tag' => ['string']],
        'post-content' => [],
        'post-image' => [],
        'post-excerpt' => [],
        'post-date' => [],
        'post-terms' => [],
        'post-author' => [],
        'post-comments' => [],
        'post-info' => ['items' => ['array'], 'layout' => ['string']],
        'post-navigation' => [
            'previous' => ['string'], 'next' => ['string'], 'titles' => ['bool'], 'arrows' => ['bool'], 'category' => ['bool'],
        ],
        'module' => ['module' => ['string'], 'item' => ['string']],
        'missing' => ['widget' => ['string']],
    ];

    /**
     * The parts a node's styles may name: a block's, or the overlay over a section's, column's or container's background.
     *
     * @return list<string>
     */
    public static function parts(string $type): array
    {
        return self::TYPES[$type] ?? (in_array($type, ['section', 'column', 'container'], true) ? ['overlay'] : []);
    }

    /**
     * Whether stored content has the shape content() gives it. A body stored by an older version, or
     * without content(), may not; it is then not drawn, as templates print what they get as it is.
     *
     * @phpstan-assert-if-true array<string, mixed> $content
     */
    public static function drawable(string $type, mixed $content): bool
    {
        if (!is_array($content) || !isset(self::SHAPES[$type])) {
            return false;
        }
        foreach (self::SHAPES[$type] as $field => $types) {
            if (!in_array(get_debug_type($content[$field] ?? null), $types, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string>|null $keptHtml null when the author may write raw HTML; otherwise
     *                                    the html blocks already on the page, which they may keep, copy or move but not change
     * @param \Closure(int, bool=): (array{src: string, width: int|null, height: int|null}|null) $image finds an uploaded image
     * @return array<string, mixed>
     */
    public static function content(string $type, mixed $content, ?array $keptHtml, \Closure $image): array
    {
        if (!is_array($content)) {
            throw Layout::unreadable();
        }

        return match ($type) {
            'heading' => [
                'html' => Html::clean(self::raw($content['html'] ?? '')),
                'tag' => in_array($content['tag'] ?? null, self::TAGS, true) ? $content['tag'] : 'h2',
            ] + self::source($content),
            'headline' => [
                'before' => self::text($content['before'] ?? ''),
                // ponytail: ten words of 100 letters at most, enough for any headline.
                'words' => array_slice(array_values(array_filter(array_map(
                    static fn (mixed $word): string => mb_substr(self::text($word), 0, 100),
                    is_array($content['words'] ?? null) ? $content['words'] : [],
                ), static fn (string $word): bool => $word !== '')), 0, 10),
                'after' => self::text($content['after'] ?? ''),
                'tag' => in_array($content['tag'] ?? null, self::TAGS, true) ? $content['tag'] : 'h2',
                'effect' => in_array($content['effect'] ?? null, self::EFFECTS, true) ? $content['effect'] : 'typing',
                'delay' => is_int($content['delay'] ?? null) ? max(500, min(20000, $content['delay'])) : 2500,
            ],
            'text' => ['html' => Html::rich(self::raw($content['html'] ?? ''), $image)] + self::source($content),
            'image' => self::image($content, $image),
            'button' => [
                'label' => self::text($content['label'] ?? ''), 'url' => self::link($content['url'] ?? ''),
                'icon' => self::icon($content['icon'] ?? '', $image),
                'position' => in_array($content['position'] ?? null, ['left', 'right'], true) ? $content['position'] : 'left',
            ],
            'counter' => self::counter($content),
            'html' => self::html($content, $keptHtml),
            'posts' => self::posts($content),
            'menu' => [
                'menu' => is_string($content['menu'] ?? null) && preg_match(Menus::LOCATION, $content['menu']) === 1
                    ? $content['menu'] : '',
                'layout' => in_array($content['layout'] ?? null, ['horizontal', 'vertical'], true) ? $content['layout'] : 'horizontal',
                'toggle' => in_array($content['toggle'] ?? null, ['tablet', 'mobile', 'none'], true) ? $content['toggle'] : 'tablet',
            ],
            // As WordPress keeps a class name: letters, digits, _ and -.
            'anchor' => ['anchor' => substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', self::raw($content['anchor'] ?? '')), 0, 64)],
            'social' => ['items' => self::social($content['items'] ?? []), 'site' => ($content['site'] ?? false) === true],
            'contact' => [
                'field' => is_string($content['field'] ?? null) && isset(Contact::FIELDS[$content['field']]) ? $content['field'] : 'phone',
            ],
            'icon' => ['icon' => self::icon($content['icon'] ?? '', $image), 'url' => self::link($content['url'] ?? '')],
            'icon-box' => ['icon' => self::icon($content['icon'] ?? '', $image), 'url' => self::link($content['url'] ?? '')]
                + self::box($content),
            'image-box' => self::image($content, $image) + self::box($content),
            'icon-list' => [
                'items' => self::items($content['items'] ?? [], $image),
                'layout' => in_array($content['layout'] ?? null, ['vertical', 'horizontal'], true) ? $content['layout'] : 'vertical',
            ],
            // Its title is an h2 unless it says otherwise, as Elementor's is.
            'call-to-action' => self::image($content, $image) + self::box(['tag' => $content['tag'] ?? 'h2'] + $content) + [
                'button' => self::text($content['button'] ?? ''),
                'link' => in_array($content['link'] ?? null, ['button', 'box'], true) ? $content['link'] : 'button',
                'skin' => in_array($content['skin'] ?? null, ['classic', 'cover'], true) ? $content['skin'] : 'classic',
                'ribbon' => self::text($content['ribbon'] ?? ''),
                'zoom' => ($content['zoom'] ?? true) === true,
            ],
            'video' => self::video($content, $image),
            'lottie' => self::lottie($content, $image),
            'share' => [
                'networks' => is_array($content['networks'] ?? null)
                    ? array_values(array_intersect(array_unique(array_filter($content['networks'], 'is_string')), self::SHARES))
                    : ['facebook', 'x', 'linkedin'],
                'labels' => ($content['labels'] ?? true) === true,
            ],
            'map' => [
                'address' => mb_substr(self::text($content['address'] ?? ''), 0, 200),
                'zoom' => is_int($content['zoom'] ?? null) ? max(1, min(20, $content['zoom'])) : 14,
            ],
            'pricing' => [
                'title' => mb_substr(self::text($content['title'] ?? ''), 0, 200),
                'tag' => in_array($content['tag'] ?? null, self::TAGS, true) ? $content['tag'] : 'h2',
                'price' => mb_substr(self::text($content['price'] ?? ''), 0, 20),
                'sale' => mb_substr(self::text($content['sale'] ?? ''), 0, 20),
                // Spaces kept: " zł" after a price is how the author parts them.
                'currency' => mb_substr((string) preg_replace('/\s+/u', ' ', self::raw($content['currency'] ?? '')), 0, 20),
                'after' => ($content['after'] ?? false) === true,
                'period' => mb_substr(self::text($content['period'] ?? ''), 0, 50),
                'features' => self::features($content['features'] ?? []),
                'button' => mb_substr(self::text($content['button'] ?? ''), 0, 100),
                'url' => self::link($content['url'] ?? ''),
                'ribbon' => mb_substr(self::text($content['ribbon'] ?? ''), 0, 50),
            ],
            'gallery' => [
                'images' => self::gallery($content['images'] ?? [], $image),
                'lightbox' => ($content['lightbox'] ?? true) === true,
            ],
            'carousel' => [
                'images' => self::gallery($content['images'] ?? [], $image, true),
                'arrows' => ($content['arrows'] ?? true) === true,
                'dots' => ($content['dots'] ?? true) === true,
                'autoplay' => ($content['autoplay'] ?? true) === true,
                'delay' => is_int($content['delay'] ?? null) ? max(1000, min(20000, $content['delay'])) : 5000,
                'loop' => ($content['loop'] ?? true) === true,
            ],
            'calendar' => ['events' => self::events($content['events'] ?? [])],
            'accordion' => [
                'items' => self::panes($content['items'] ?? []),
                'single' => ($content['single'] ?? true) === true,
                'open' => ($content['open'] ?? true) === true,
                'icon' => self::icon($content['icon'] ?? 'plus', $image),
                'active' => self::icon($content['active'] ?? 'minus', $image),
                'position' => ($content['position'] ?? null) === 'end' ? 'end' : 'start',
                'tag' => in_array($content['tag'] ?? null, ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true) ? $content['tag'] : 'span',
            ],
            'tabs' => [
                'items' => self::panes($content['items'] ?? []),
                'layout' => ($content['layout'] ?? null) === 'vertical' ? 'vertical' : 'horizontal',
            ],
            'form' => Forms::clean($content),
            'search' => [
                'placeholder' => mb_substr(self::text($content['placeholder'] ?? ''), 0, 200),
                'button' => mb_substr(self::text($content['button'] ?? ''), 0, 100),
                'live' => ($content['live'] ?? true) === true,
            ],
            'toc' => [
                'title' => mb_substr(self::text($content['title'] ?? ''), 0, 200),
                'levels' => self::levels($content['levels'] ?? [2, 3, 4]),
                'numbers' => ($content['numbers'] ?? true) === true,
                'scope' => ($content['scope'] ?? '') === 'content' ? 'content' : '',
            ],
            'sitemap' => [
                'sections' => self::sitemap($content['sections'] ?? []),
                'columns' => max(1, min(6, (int) ($content['columns'] ?? 4))),
                'tag' => in_array($content['tag'] ?? null, self::TAGS, true) ? $content['tag'] : 'h2',
            ],
            'post-title' => ['tag' => in_array($content['tag'] ?? null, self::TAGS, true) ? $content['tag'] : 'h1'],
            'post-info' => [
                'items' => self::facts($content['items'] ?? [], $image),
                'layout' => in_array($content['layout'] ?? null, ['vertical', 'horizontal'], true) ? $content['layout'] : 'horizontal',
            ],
            'post-navigation' => [
                'previous' => self::text($content['previous'] ?? ''),
                'next' => self::text($content['next'] ?? ''),
                'titles' => ($content['titles'] ?? true) === true,
                'arrows' => ($content['arrows'] ?? true) === true,
                'category' => ($content['category'] ?? false) === true,
            ],
            'spacer', 'divider', 'site-logo', 'languages', 'account',
            'post-content', 'post-image', 'post-excerpt', 'post-date', 'post-terms', 'post-author', 'post-comments' => [],
            'module' => [
                'module' => is_string($content['module'] ?? null) && preg_match(Modules::KEY, $content['module']) === 1
                    ? $content['module'] : '',
                'item' => substr((string) preg_replace('/[^A-Za-z0-9_-]/', '', self::raw($content['item'] ?? '')), 0, 64),
            ],
            'missing' => ['widget' => self::widget($content['widget'] ?? '')],
            default => throw new \LogicException('Unknown block type: ' . $type),
        };
    }

    /**
     * Where a heading or text takes its words from: in the entry that is drawn, its title, its excerpt or one of its
     * fields ("field:name"); or on any page, the site's name or tagline ("site:name", "site:tagline"). The block's own
     * text stays for where there is no entry or the source is empty.
     *
     * @param array<string, mixed> $content
     * @return array{source?: string}
     */
    private static function source(array $content): array
    {
        $source = $content['source'] ?? null;

        $valid = is_string($source)
            && preg_match('/^(?:title|excerpt|site:name|site:tagline|field:[a-z][a-z0-9_]{0,39})$/D', $source) === 1;

        return $valid ? ['source' => $source] : [];
    }

    /** The text a block's source names in the entry or the site's settings, or '' when it has none or there is no entry. */
    public static function sourceText(mixed $block, mixed $entry, ?Settings $settings = null): string
    {
        $source = is_array($block) && is_string($block['source'] ?? null) ? $block['source'] : '';
        if (str_starts_with($source, 'site:')) {
            return $settings === null ? '' : trim($settings->string('site.' . substr($source, 5)));
        }
        if (!$entry instanceof Entry || $source === '') {
            return '';
        }

        return trim(match ($source) {
            'title' => $entry->title,
            'excerpt' => $entry->excerpt,
            default => $entry->fields[substr($source, 6)] ?? '',
        });
    }

    /**
     * @param array<mixed> $content
     * @param \Closure(int, bool=): (array{src: string, width: int|null, height: int|null}|null) $image
     * @return array<string, mixed>
     */
    private static function image(array $content, \Closure $image): array
    {
        $kept = ['alt' => self::text($content['alt'] ?? ''), 'url' => self::link($content['url'] ?? '')];
        $id = $content['media'] ?? null;
        if ($id === null) {
            return ['media' => null] + $kept;
        }
        // Copied from the library now, so drawing the page needs no lookup.
        $found = is_int($id) ? $image($id) : null;
        if ($found === null) {
            throw new ValidationException(['body' => 'An image is no longer in the media library. Choose it again.']);
        }

        return ['media' => $id] + $found + $kept;
    }

    /**
     * A Lottie animation of the library, copied as an image is.
     *
     * @param array<mixed> $content
     * @param \Closure(int, bool=): (array{src: string, width: int|null, height: int|null}|null) $image
     * @return array<string, mixed>
     */
    private static function lottie(array $content, \Closure $image): array
    {
        $kept = ['loop' => ($content['loop'] ?? true) === true, 'label' => mb_substr(self::text($content['label'] ?? ''), 0, 200)];
        $id = $content['media'] ?? null;
        if ($id === null) {
            return ['media' => null, 'src' => null, 'width' => null, 'height' => null] + $kept;
        }
        $found = is_int($id) ? $image($id, true) : null;
        if ($found === null) {
            throw new ValidationException(['body' => 'An animation is no longer in the media library. Choose it again.']);
        }

        return ['media' => $id] + $found + $kept;
    }

    /**
     * A YouTube video and its poster, an image of the library.
     *
     * @param array<mixed> $content
     * @return array<string, mixed>
     */
    private static function video(array $content, \Closure $image): array
    {
        $id = $content['youtube'] ?? '';
        $start = $content['start'] ?? 0;

        return [
            'youtube' => is_string($id) && preg_match('/^[A-Za-z0-9_-]{11}$/D', $id) === 1 ? $id : '',
            'start' => is_int($start) ? max(0, min(86400, $start)) : 0,
        ] + self::image($content, $image);
    }

    /**
     * @param array<mixed> $content
     * @return array<string, mixed>
     */
    private static function counter(array $content): array
    {
        $start = $content['start'] ?? 0;
        $end = $content['end'] ?? 100;
        $duration = $content['duration'] ?? 2000;
        $separator = $content['separator'] ?? '';
        if (
            !self::number($start) || !self::number($end) || !is_int($duration) || $duration < 0 || $duration > 60000
            || !in_array($separator, self::SEPARATORS, true)
        ) {
            throw Layout::unreadable();
        }

        return [
            'start' => $start,
            'end' => $end,
            'prefix' => self::text($content['prefix'] ?? ''),
            'suffix' => self::text($content['suffix'] ?? ''),
            'duration' => $duration,
            'separator' => $separator,
            'title' => self::text($content['title'] ?? ''),
        ];
    }

    /**
     * @param array<mixed> $content
     * @return array{count: int, category: int|null, look: string, image: bool, date: bool, excerpt: bool, more: string, tag: string,
     *   layout: string, order: string, leave: list<int>}
     */
    private static function posts(array $content): array
    {
        $count = $content['count'] ?? 3;
        if (!is_int($count)) {
            throw Layout::unreadable();
        }

        $category = $content['category'] ?? null;
        // The categories whose posts stay out of the list, as their own ids.
        $leave = array_values(array_unique(array_filter(
            is_array($content['leave'] ?? null) ? $content['leave'] : [],
            static fn (mixed $id): bool => is_int($id) && $id > 0,
        )));

        return [
            'count' => max(1, min(12, $count)),
            'category' => is_int($category) && $category > 0 ? $category : null,
            'look' => ($content['look'] ?? 'plain') === 'card' ? 'card' : 'plain',
            'image' => ($content['image'] ?? true) === true,
            'date' => ($content['date'] ?? true) === true,
            'excerpt' => ($content['excerpt'] ?? true) === true,
            // The first category over the image, the author before the date, and the date as 6.10.2025 or 6 October 2025.
            'badge' => ($content['badge'] ?? false) === true,
            'author' => ($content['author'] ?? false) === true,
            'format' => in_array($content['format'] ?? null, ['long', 'iso'], true) ? $content['format'] : 'short',
            'layout' => ($content['layout'] ?? 'grid') === 'featured' ? 'featured' : 'grid',
            'order' => in_array($content['order'] ?? null, Entries::ORDERS, true) ? $content['order'] : 'newest',
            'leave' => array_slice($leave, 0, 50),
            'more' => mb_substr(self::text($content['more'] ?? ''), 0, 100),
            'tag' => in_array($content['tag'] ?? null, self::TAGS, true) ? $content['tag'] : 'h3',
            // A type that is gone, or not made yet while a site comes in, lists nothing.
            'type' => is_string($content['type'] ?? null) && preg_match('/^[a-z][a-z0-9_-]{0,39}$/D', $content['type']) === 1
                && !in_array($content['type'], ['page', 'template'], true) ? $content['type'] : 'post',
        ];
    }

    /**
     * A sitemap's sections: what each lists, its title and order, at most ten.
     *
     * @return list<array{source: string, title: string, order: string, empty: bool}>
     */
    private static function sitemap(mixed $sections): array
    {
        $kept = [];
        foreach (is_array($sections) ? array_slice(array_values($sections), 0, 10) : [] as $section) {
            if (!is_array($section)) {
                continue;
            }
            $kept[] = [
                'source' => in_array($section['source'] ?? null, ['page', 'post', 'category', 'tag'], true) ? $section['source'] : 'page',
                'title' => mb_substr(self::text($section['title'] ?? ''), 0, 200),
                'order' => in_array($section['order'] ?? null, ['newest', 'oldest', 'az', 'za'], true) ? $section['order'] : 'newest',
                'empty' => ($section['empty'] ?? false) === true,
            ];
        }

        return $kept;
    }

    /** @return list<int> the heading levels, 1-6, each once, highest first */
    private static function levels(mixed $levels): array
    {
        if (!is_array($levels) || !array_is_list($levels) || count($levels) > 6) {
            throw Layout::unreadable();
        }
        foreach ($levels as $level) {
            if (!is_int($level) || $level < 1 || $level > 6) {
                throw Layout::unreadable();
            }
        }
        $levels = array_values(array_unique($levels));
        sort($levels);

        return $levels;
    }

    /** A name of the icon set, media:<id>, an SVG of the library, or none; a name the set no longer has falls back. */
    private static function icon(mixed $value, \Closure $image): string
    {
        $value = self::raw($value);
        if (preg_match('/^media:(\d{1,10})$/D', $value, $match) === 1) {
            $found = $image((int) $match[1]);
            if ($found === null || !str_ends_with(strtolower($found['src']), '.svg')) {
                throw new ValidationException(['body' => 'An icon is no longer in the media library. Choose it again.']);
            }

            return $value;
        }

        return $value === '' || Icons::exists($value) ? $value : Icons::FALLBACK;
    }

    /**
     * @param array<mixed> $content
     * @return array{title: string, text: string, tag: string, position: string}
     */
    private static function box(array $content): array
    {
        return [
            'title' => Html::clean(self::raw($content['title'] ?? '')),
            'text' => Html::clean(self::raw($content['text'] ?? '')),
            'tag' => in_array($content['tag'] ?? null, self::TAGS, true) ? $content['tag'] : 'h3',
            'position' => in_array($content['position'] ?? null, ['top', 'left', 'right'], true) ? $content['position'] : 'top',
        ];
    }

    /** @return list<array{icon: string, text: string, url: string}> */
    private static function items(mixed $items, \Closure $image): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items) > 50) {
            throw Layout::unreadable();
        }
        $kept = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw Layout::unreadable();
            }
            $kept[] = [
                'icon' => self::icon($item['icon'] ?? '', $image),
                'text' => Html::clean(self::raw($item['text'] ?? '')),
                'url' => self::link($item['url'] ?? ''),
            ];
        }

        return $kept;
    }

    /** @return list<array{title: string, text: string}> */
    private static function panes(mixed $items): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items) > 50) {
            throw Layout::unreadable();
        }
        $kept = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw Layout::unreadable();
            }
            $kept[] = ['title' => self::text($item['title'] ?? ''), 'text' => Html::rich(self::raw($item['text'] ?? ''))];
        }

        return $kept;
    }

    /**
     * A gallery's images, each copied from the library with its own alt text.
     *
     * @return list<array<string, mixed>>
     */
    private static function gallery(mixed $images, \Closure $image, bool $slides = false): array
    {
        if (!is_array($images) || !array_is_list($images) || count($images) > 300) {
            throw Layout::unreadable();
        }
        $kept = [];
        foreach ($images as $item) {
            if (!is_array($item) || !is_int($item['media'] ?? null)) {
                throw Layout::unreadable();
            }
            $found = self::image(
                ['media' => $item['media'], 'alt' => $item['alt'] ?? '', 'url' => $slides ? $item['url'] ?? '' : ''],
                $image,
            );
            // A slide may link, and say something under its image; a gallery's image does neither.
            $kept[] = $slides ? $found + ['caption' => mb_substr(self::text($item['caption'] ?? ''), 0, 300)]
                : array_diff_key($found, ['url' => true]);
        }

        return $kept;
    }

    /** @return list<array{type: string, icon: string, before: string, taxonomy: string, text: string}> */
    private static function facts(mixed $items, \Closure $image): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items) > 20) {
            throw Layout::unreadable();
        }
        $kept = [];
        foreach ($items as $item) {
            if (!is_array($item) || !in_array($item['type'] ?? 'date', self::FACTS, true)) {
                throw Layout::unreadable();
            }
            $kept[] = [
                'type' => $item['type'] ?? 'date',
                'icon' => self::icon($item['icon'] ?? '', $image),
                'before' => self::text($item['before'] ?? ''),
                'taxonomy' => ($item['taxonomy'] ?? null) === 'tag' ? 'tag' : 'category',
                'text' => self::text($item['text'] ?? ''),
            ];
        }

        return $kept;
    }

    /** @return list<array{network: string, url: string}> */
    private static function social(mixed $items): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items) > 20) {
            throw Layout::unreadable();
        }
        $kept = [];
        foreach ($items as $item) {
            if (!is_array($item) || !in_array($item['network'] ?? null, self::NETWORKS, true)) {
                throw Layout::unreadable();
            }
            $kept[] = ['network' => $item['network'], 'url' => self::link($item['url'] ?? '')];
        }

        return $kept;
    }

    /**
     * @param array<mixed>      $content
     * @param list<string>|null $keptHtml
     * @return array{html: string}
     */
    private static function html(array $content, ?array $keptHtml): array
    {
        $html = trim(self::raw($content['html'] ?? ''));
        if (!mb_check_encoding($html, 'UTF-8')) {
            throw Layout::unreadable();
        }
        if ($html !== '' && $keptHtml !== null && !in_array($html, $keptHtml, true)) {
            throw new ValidationException(['body' => 'Only people allowed to add raw HTML can add or change HTML blocks.']);
        }

        return ['html' => $html];
    }

    /** An optional link: empty, or a target Html::url() allows. */
    /**
     * A pricing table's features: a text each, and whether the plan lacks it.
     *
     * @return list<array{text: string, off: bool}>
     */
    private static function features(mixed $value): array
    {
        $kept = [];
        foreach (array_slice(array_filter(is_array($value) ? $value : [], 'is_array'), 0, 50) as $feature) {
            $text = mb_substr(self::text($feature['text'] ?? ''), 0, 300);
            if ($text !== '') {
                $kept[] = ['text' => $text, 'off' => ($feature['off'] ?? false) === true];
            }
        }

        return $kept;
    }

    /**
     * A calendar's events, by start: the ones with no title or no readable start are left out.
     *
     * @return list<array{title: string, start: string, end: string, all: bool, url: string, text: string}>
     */
    private static function events(mixed $value): array
    {
        $kept = [];
        foreach (array_slice(array_filter(is_array($value) ? $value : [], 'is_array'), 0, 200) as $event) {
            $all = ($event['all'] ?? false) === true;
            $start = self::moment($event['start'] ?? '', $all);
            $end = self::moment($event['end'] ?? '', $all);
            $title = mb_substr(self::text($event['title'] ?? ''), 0, 200);
            if ($title === '' || $start === '') {
                continue;
            }
            $kept[] = [
                'title' => $title,
                'start' => $start,
                'end' => $end >= $start ? $end : '',
                'all' => $all,
                'url' => self::link($event['url'] ?? ''),
                'text' => mb_substr(trim((string) preg_replace('/[ \t]+/u', ' ', self::raw($event['text'] ?? ''))), 0, 2000),
            ];
        }
        usort($kept, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        return $kept;
    }

    /** A day, 2026-12-31, or a day and time, 2026-12-31T18:30, as a calendar keeps them; empty when it is neither. */
    public static function moment(mixed $value, bool $day = false): string
    {
        $found = is_string($value)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::\d{2})?)?$/', trim($value), $match) === 1;
        if (!$found || !checkdate((int) $match[2], (int) $match[3], (int) $match[1])) {
            return '';
        }
        $date = $match[1] . '-' . $match[2] . '-' . $match[3];
        if ($day || !isset($match[4])) {
            return $date;
        }

        $time = $match[4] . ':' . ($match[5] ?? '00');

        return $match[4] > '23' || ($match[5] ?? '00') > '59' ? $date : $date . 'T' . $time;
    }

    private static function link(mixed $value): string
    {
        $url = self::text($value);
        $safe = $url === '' ? '' : Html::url($url);
        if ($safe === null) {
            throw new ValidationException(['body' => 'A link must be a web address, an email link or a path on this site.']);
        }

        return $safe;
    }

    /** A number the page can print as it is: a float this size never turns into 1.0E-5 or 1.0E+14. */
    private static function number(mixed $value): bool
    {
        if (is_int($value)) {
            return abs($value) < 1e15;
        }

        return is_float($value) && abs($value) < 1e9 && ($value === 0.0 || abs($value) >= 1e-4);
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

    /** An Elementor widget's name, as Elementor writes them: a-z, 0-9, _ and -. */
    private static function widget(mixed $value): string
    {
        return substr((string) preg_replace('/[^a-z0-9_-]/', '', strtolower(self::raw($value))), 0, 60);
    }
}
