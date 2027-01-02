<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\App;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\View;

/**
 * An entry's body: sections of columns, or containers, holding blocks, each
 * node styled per device (docs/adr/0003).
 *
 *   {"v": 1, "sections": [node, ...]}
 *   node: {"id": "k3x9a2mq", "type": "section" | "column" | "container" | a block type,
 *          "content": {...} (blocks), "style": {...}, "children": [...] (sections, columns and containers)}
 *   synced section: {"id": "p2m8x0qa", "type": "synced", "content": {"entry": 42}}
 *
 * A section holds 1 to 10 columns; a column holds blocks, or inner sections
 * whose columns hold blocks. A container is Elementor's flexbox or grid box:
 * it stands where a section or a block does and holds blocks and containers,
 * nested up to MAX_DEPTH deep. A synced section stands where a section does and
 * shows the sections of a template (ThemeParts, part "section"), so a change
 * to it shows wherever it is placed. clean() keeps a document only in this shape;
 * render() draws it and gathers the CSS and scripts the page needs.
 */
final class Layout
{
    public const EMPTY = ['v' => 1, 'sections' => []];

    private const ID = '/^[a-z0-9]{1,16}$/D';

    private const MAX_NODES = 5000;

    private const MAX_COLUMNS = 10;

    /** How deep containers may sit in containers. */
    private const MAX_DEPTH = 20;

    /** Media queries in the order their rules come, so a later one wins where both apply. */
    private const MEDIA = ['', '(min-width:768px)', '(max-width:1024px)', '(min-width:768px) and (max-width:1024px)', '(max-width:767px)'];

    /** A section's properties that style its inner box: content width, height, column alignment and gap. */
    private const SECTION_BOX = ['max-width', 'min-height', 'align-items', 'gap'];

    /** A container's properties that lay out what it holds, on its inner box: the rest style the container itself. */
    private const CONTAINER_BOX = [
        'flex-direction', 'flex-wrap', 'justify-content', 'align-items', 'align-content', 'gap', 'grid-template-columns', 'max-width',
    ];

    /** A column's properties that style the column itself; the rest style its inner box, inside the gap. */
    private const COLUMN_OWN = ['width', 'display', 'z-index', 'align-self'];

    /** @var array<string, true> */
    private array $seen = [];

    private int $count = 0;

    private int $depth = 0;

    /** @var array<string, array<mixed>> the stored style of each stored node */
    private array $styles = [];

    /** @var array<string, true> every stored style, as JSON, for copies */
    private array $known = [];

    /** @var list<string> */
    private array $kept = [];

    /** @param \Closure(int, bool=): (array{src: string, width: int|null, height: int|null}|null) $image */
    private function __construct(private readonly bool $design, private readonly bool $html, private readonly \Closure $image)
    {
    }

    /**
     * The document as it may be stored. Without $design, every node keeps its
     * stored style, and a new node has none or copies one already on the page:
     * people who may not design can still add, move and remove content.
     *
     * @param array<mixed>|null $stored the stored document; null for a new entry
     * @param bool              $design the author may change styles (content.design)
     * @param bool              $html   the author may write raw HTML (content.html)
     * @param \Closure(int, bool=): (array{src: string, width: int|null, height: int|null}|null) $image finds an uploaded image
     * @return array{v: int, sections: list<array<string, mixed>>}
     */
    public static function clean(mixed $input, ?array $stored, bool $design, bool $html, \Closure $image): array
    {
        if (!is_array($input) || ($input['v'] ?? null) !== 1) {
            throw self::unreadable();
        }
        $layout = new self($design, $html, $image);
        $layout->remember($stored['sections'] ?? null);

        return ['v' => 1, 'sections' => $layout->nodes($input['sections'] ?? null, 'root', false)];
    }

    /**
     * Draws a stored document: its HTML, its CSS (the base CSS of the types it
     * uses, then the rules of its styled nodes) and the scripts its blocks
     * need, as paths below public/. The id and styles of each node are checked
     * again, as they are printed into attributes and CSS; block content is
     * trusted as clean() kept it. For the page editor, $editor marks every
     * node with its id.
     *
     * @param array<mixed>        $document as clean() keeps it
     * @param array<string, true> $printed  the types whose CSS the page already has, which this CSS leaves out; the
     *                                      types it adds join them. Printed once, before every rule, no layout's base
     *                                      CSS overrides another's rules.
     * @return array{html: string, css: string, scripts: list<string>}
     */
    public static function render(array $document, View $view, bool $editor = false, array &$printed = []): array
    {
        $sections = is_array($document['sections'] ?? null) ? $document['sections'] : [];
        $used = $sections === [] ? [] : ['layout' => true];
        $rules = array_fill_keys(self::MEDIA, '');
        // Printed into url() in CSS, where an encoded path is always safe.
        $base = implode('/', array_map('rawurlencode', explode('/', $view->basePath())));
        $html = '';
        // Documents drawn on one page (the page, its header and footer, its pop-ups) can share node ids, as a template
        // copied in Elementor keeps them: each gets a number, so one document's rules never style another's (name()).
        $outer = $view->get('layoutCurrent');
        $count = (int) $view->get('layoutCount', 0) + 1;
        $view->share('layoutCount', $count);
        $view->share('layoutCurrent', $count);
        foreach (array_values($sections) as $index => $section) {
            // The first section is in view when the page opens: its images load at once.
            $html .= is_array($section) && ($section['type'] ?? null) === 'synced'
                ? self::synced($section, $view, $used, $rules, $index > 0, $base, $editor)
                : self::draw($section, $view, $used, $rules, $index > 0, $base, $editor);
        }

        $view->share('layoutCurrent', $outer);

        // A table of contents lists the headings of the whole page, which only it knows once drawn.
        if (isset($used['toc'])) {
            $html = Toc::apply($html, $editor);
        }

        // An entrance animation waits for motion.js to play it as it comes into view; the editor shows it still.
        $motion = !$editor && str_contains(implode('', $rules), 'animation-name:');
        if ($motion) {
            $used['motion'] = true;
        }
        $css = '';
        foreach (array_keys($used) as $type) {
            if (!isset($printed[$type])) {
                $css .= self::baseCss($type);
                $printed[$type] = true;
            }
        }
        foreach ($rules as $media => $text) {
            if ($text !== '') {
                $css .= $media === '' ? $text : '@media' . $media . '{' . $text . '}';
            }
        }
        $scripts = [];
        foreach (Blocks::SCRIPTS as $type) {
            if (isset($used[$type])) {
                $scripts[] = 'assets/blocks/' . $type . '.js';
            }
        }

        if ($motion) {
            $scripts[] = 'assets/blocks/motion.js';
        }

        return ['html' => $html, 'css' => $css, 'scripts' => $scripts];
    }

    /**
     * The HTML of a layout that is one section, one column and one text block with no styles, as a post
     * keeps its text: printed as it is, it needs none of the layout's markup or CSS. Null for any other layout.
     *
     * @param array<mixed> $document as clean() keeps it
     */
    public static function onlyText(array $document): ?string
    {
        $node = ['children' => $document['sections'] ?? null];
        foreach (['section', 'column', 'text'] as $type) {
            $children = $node['children'] ?? null;
            $node = is_array($children) && count($children) === 1 ? ($children[0] ?? null) : null;
            if (!is_array($node) || ($node['type'] ?? null) !== $type || ($node['style'] ?? []) !== []) {
                return null;
            }
        }
        $html = $node['content']['html'] ?? null;

        return is_string($html) ? $html : null;
    }

    public static function unreadable(): ValidationException
    {
        return new ValidationException(['body' => 'The content could not be read. Reload the page and try again.']);
    }

    /**
     * @param 'root'|'section'|'column'|'container' $parent
     * @return list<array<string, mixed>>
     */
    private function nodes(mixed $nodes, string $parent, bool $inner): array
    {
        if (!is_array($nodes) || !array_is_list($nodes)) {
            throw self::unreadable();
        }
        $clean = [];
        foreach ($nodes as $node) {
            $clean[] = $this->node($node, $parent, $inner);
        }

        return $clean;
    }

    /**
     * @param 'root'|'section'|'column'|'container' $parent
     * @param bool                                  $inner  the parent is an inner section, or a column of one
     * @return array<string, mixed>
     */
    private function node(mixed $node, string $parent, bool $inner): array
    {
        $type = is_array($node) ? ($node['type'] ?? null) : null;
        $id = is_array($node) ? ($node['id'] ?? null) : null;
        $fits = match ($parent) {
            'root' => $type === 'section' || $type === 'synced' || $type === 'container',
            'section' => $type === 'column',
            'column' => is_string($type) && (isset(Blocks::TYPES[$type]) || ($type === 'section' && !$inner) || $type === 'container'),
            'container' => is_string($type) && (isset(Blocks::TYPES[$type]) || $type === 'container'),
        };
        if (
            !is_array($node) || !is_string($type) || !$fits || !is_string($id) || preg_match(self::ID, $id) !== 1
            || isset($this->seen[$id]) || ++$this->count > self::MAX_NODES
        ) {
            throw self::unreadable();
        }
        $this->seen[$id] = true;

        if ($type === 'synced') {
            $entry = is_array($node['content'] ?? null) ? ($node['content']['entry'] ?? null) : null;
            if (!is_int($entry) || $entry < 1) {
                throw self::unreadable();
            }

            return ['id' => $id, 'type' => $type, 'content' => ['entry' => $entry]];
        }
        $clean = ['id' => $id, 'type' => $type];
        if (isset(Blocks::TYPES[$type])) {
            $clean['content'] = Blocks::content($type, $node['content'] ?? [], $this->html ? null : $this->kept, $this->image);
        }
        $style = Styles::clean($node['style'] ?? null, Blocks::parts($type));
        $video = $type === 'section' || $type === 'container' ? self::video($node['video'] ?? null) : null;
        if (!$this->design && !$this->mayKeep($id, $style + ($video === null ? [] : ['video' => $video]))) {
            throw new ValidationException(['body' => 'Only people allowed to change the design can change styles.']);
        }
        if ($style !== []) {
            $clean['style'] = $style;
        }
        if ($video !== null) {
            $clean['video'] = $video;
        }
        if ($type === 'section') {
            $columns = $this->nodes($node['children'] ?? null, 'section', $parent === 'column');
            if ($columns === [] || count($columns) > self::MAX_COLUMNS) {
                throw self::unreadable();
            }
            $clean['children'] = $columns;
        } elseif ($type === 'column') {
            $clean['children'] = $this->nodes($node['children'] ?? [], 'column', $inner);
        } elseif ($type === 'container') {
            if (++$this->depth > self::MAX_DEPTH) {
                throw self::unreadable();
            }
            $clean['children'] = $this->nodes($node['children'] ?? [], 'container', $inner);
            $this->depth--;
        }

        return $clean;
    }

    /**
     * A section's background video: a YouTube video, from a second on. Null for anything else.
     *
     * @return array{youtube: string, start: int}|null
     */
    private static function video(mixed $video): ?array
    {
        $id = is_array($video) ? ($video['youtube'] ?? null) : null;
        if (!is_string($id) || preg_match('/^[A-Za-z0-9_-]{11}$/D', $id) !== 1) {
            return null;
        }
        $start = $video['start'] ?? 0;

        return ['youtube' => $id, 'start' => is_int($start) ? max(0, min(86400, $start)) : 0];
    }

    /**
     * A section's YouTube video, playing muted behind it, only where the site's settings allow YouTube: it learns
     * of every visitor. Otherwise the section shows its background, the video's poster.
     *
     * @param array{youtube: string, start: int} $video
     */
    private static function backdrop(array $video, View $view, bool $lazy): string
    {
        if ($view->get('youtube') !== true) {
            return '';
        }
        // The id is checked by video(), so it is safe in the address.
        $query = http_build_query([
            'autoplay' => 1, 'mute' => 1, 'loop' => 1, 'playlist' => $video['youtube'], 'controls' => 0, 'playsinline' => 1,
            'disablekb' => 1, 'start' => $video['start'],
        ], '', '&amp;');

        return '<div class="l-section__video" aria-hidden="true"><iframe src="https://www.youtube-nocookie.com/embed/'
            . $video['youtube'] . '?' . $query . '" title="" tabindex="-1" allow="autoplay; encrypted-media"'
            . ($lazy ? ' loading="lazy"' : '') . '></iframe></div>';
    }

    /** @param array<string, mixed> $style */
    private function mayKeep(string $id, array $style): bool
    {
        if (isset($this->styles[$id])) {
            return $style === $this->styles[$id];
        }

        return $style === [] || isset($this->known[json_encode($style)]);
    }

    /** Notes the stored styles and raw HTML, for the checks in node(). */
    private function remember(mixed $nodes): void
    {
        if (!is_array($nodes)) {
            return;
        }
        foreach ($nodes as $node) {
            if (!is_array($node) || !is_string($node['id'] ?? null)) {
                continue;
            }
            $style = is_array($node['style'] ?? null) ? $node['style'] : [];
            // A section's background video is part of its design, as its style is.
            if (is_array($node['video'] ?? null)) {
                $style['video'] = $node['video'];
            }
            $this->styles[$node['id']] = $style;
            if ($style !== []) {
                $this->known[(string) json_encode($style)] = true;
            }
            $content = $node['content'] ?? null;
            if (($node['type'] ?? null) === 'html' && is_array($content) && is_string($content['html'] ?? null)) {
                $this->kept[] = $content['html'];
            }
            $this->remember($node['children'] ?? null);
        }
    }

    /**
     * A synced section: the sections of its template, as the view's "sections" finds it published. Not one of its
     * own synced sections, which could hold it again. In the editor it is one part, marked with its own id.
     *
     * @param array<mixed>          $node
     * @param array<string, true>   $used
     * @param array<string, string> $rules
     */
    private static function synced(array $node, View $view, array &$used, array &$rules, bool $lazy, string $base, bool $editor): string
    {
        $id = $node['id'] ?? null;
        $entry = is_array($node['content'] ?? null) ? ($node['content']['entry'] ?? null) : null;
        if (!is_string($id) || preg_match(self::ID, $id) !== 1 || !is_int($entry)) {
            return '';
        }
        $find = $view->get('sections');
        $body = $find instanceof \Closure ? $find($entry) : null;
        $html = '';
        foreach (is_array($body) && is_array($body['sections'] ?? null) ? $body['sections'] : [] as $section) {
            if (is_array($section) && in_array($section['type'] ?? null, ['section', 'container'], true)) {
                $html .= self::draw($section, $view, $used, $rules, $lazy, $base, false);
            }
        }

        return $editor ? '<div class="l-synced" data-l-id="' . $id . '">' . $html . '</div>' : $html;
    }

    /**
     * @param array<string, true>   $used  the types drawn so far
     * @param array<string, string> $rules media query => the rules so far
     */
    private static function draw(mixed $node, View $view, array &$used, array &$rules, bool $lazy, string $base, bool $editor): string
    {
        if (
            !is_array($node) || !is_string($node['type'] ?? null) || !is_string($node['id'] ?? null)
            || preg_match(self::ID, $node['id']) !== 1
        ) {
            return '';
        }
        $type = $node['type'];
        // Nothing of a node that cannot be drawn: no CSS and no script for it or what it holds.
        $block = isset(Blocks::TYPES[$type]);
        if ($block ? !Blocks::drawable($type, $node['content'] ?? null) : !in_array($type, ['section', 'column', 'container'], true)) {
            return '';
        }
        $class = '';
        $style = $node['style'] ?? null;
        if (is_array($style) && $style !== []) {
            $name = self::name($node['id'], $view);
            $class = self::css($type, $name, $style, $rules, $base, $view) ? ' l-n-' . $name : '';
        }
        // The id is checked above, so it is safe in an attribute.
        $mark = $editor ? ' data-l-id="' . $node['id'] . '"' : '';
        // A column of a set width shows its images at that share of the content (View::srcset), so a phone or a
        // laptop downloads a copy the size it shows; a column in a column, at a share of that.
        $share = (float) $view->get('imageShare', 1.0);
        $desktop = is_array($style) ? ($style['desktop'] ?? null) : null;
        $width = is_array($desktop) && is_string($desktop['width'] ?? null) ? $desktop['width'] : '';
        if ($type === 'column' && preg_match('/^(\d{1,3}(?:\.\d+)?)%$/', $width, $percent) === 1) {
            $view->share('imageShare', $share * min(100.0, (float) $percent[1]) / 100);
        }
        $inside = '';
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $child) {
            $inside .= self::draw($child, $view, $used, $rules, $lazy, $base, $editor);
        }
        $view->share('imageShare', $share);

        if ($type === 'section') {
            $video = self::video($node['video'] ?? null);
            $backdrop = $video === null ? '' : self::backdrop($video, $view, $lazy);

            return '<section class="l-section' . ($backdrop === '' ? '' : ' l-section--video') . $class . '"' . $mark . '>' . $backdrop
                . '<div class="l-container">' . $inside . '</div></section>';
        }
        if ($type === 'column') {
            return '<div class="l-column' . $class . '"' . $mark . '><div class="l-wrap">' . $inside . '</div></div>';
        }
        if ($type === 'container') {
            $video = self::video($node['video'] ?? null);
            $backdrop = $video === null ? '' : self::backdrop($video, $view, $lazy);

            return '<div class="l-box' . ($backdrop === '' ? '' : ' l-box--video') . $class . '"' . $mark . '>' . $backdrop
                . '<div class="l-box__in">' . $inside . '</div></div>';
        }
        if ($type === 'missing') {
            // Only the editor shows it, with the widget's name.
            $widget = htmlspecialchars((string) $node['content']['widget'], ENT_QUOTES);

            return $editor ? '<div class="l-w l-missing"' . $mark . ' data-widget="' . $widget . '"></div>' : '';
        }
        $used[$type] = true;

        return '<div class="l-w l-' . $type . $class . '"' . $mark . '>'
            . $view->insert('blocks/' . $type, ['block' => $node['content'], 'lazy' => $lazy, 'id' => $node['id']])
            . '</div>';
    }

    /**
     * Adds one node's rules: each value under its device's media query, on the
     * node, its inner box or one of its parts. False, and no rules, when the
     * stored style is not one clean() would keep.
     *
     * @param array<mixed>          $style
     * @param array<string, string> $rules
     */
    private static function css(string $type, string $id, array $style, array &$rules, string $base, View $view): bool
    {
        try {
            $style = Styles::clean($style, Blocks::parts($type));
        } catch (ValidationException) {
            return false;
        }
        $node = '.l-n-' . $id;
        foreach ($style as $device => $values) {
            $sets = [];
            foreach ($values as $key => $value) {
                $rule = Styles::parse($key);
                if ($rule === null) {
                    continue;
                }
                $property = $rule['property'];
                $src = null;
                if ($property === 'background-image' && $value === 'post-image') {
                    // The shown post's featured image; without one the rule is left out and the colour shows.
                    $post = $view->get('post');
                    $app = $view->get('app');
                    $image = $post instanceof Entry && $post->imageId !== null && $app instanceof App
                        ? $app->media()->image($post->imageId) : null;
                    if ($image === null) {
                        continue;
                    }
                    $src = $image['src'];
                    $value = 'url(' . $base . implode('/', array_map('rawurlencode', explode('/', $src))) . ')';
                } elseif ($property === 'background-image' && str_starts_with($value, 'url(/')) {
                    $src = substr($value, 4, -1);
                    $value = 'url(' . $base . substr($value, 4);
                }
                $hover = $rule['hover'] ? ':hover' : '';
                $media = Styles::DEVICES[$device];
                // A section's or column's gap is the padding its children share (layout.css); a container's and a part's
                // are their own.
                $shared = $property === 'gap' && $rule['part'] === '' && $type !== 'container';
                $declaration = ($shared ? '--l-gap' : $property) . ':' . $value;
                $on = Blocks::HOVER_ON[$type] ?? $rule['part'];
                if (($type === 'section' || $type === 'container') && $rule['part'] === 'overlay') {
                    $selector = $node . $hover . '::before';
                } elseif ($type === 'column' && $rule['part'] === 'overlay') {
                    // Over the column's background, which its wrap draws.
                    $selector = $node . $hover . '>.l-wrap::before';
                } elseif ($rule['part'] !== '' && $hover !== '' && $on !== $rule['part']) {
                    $selector = $node . ' .l-' . $type . '__' . $on . ':hover .l-' . $type . '__' . $rule['part'];
                } elseif ($rule['part'] !== '') {
                    $selector = $node . ' .l-' . $type . '__' . $rule['part'] . $hover;
                } elseif ($type === 'section' && in_array($property, self::SECTION_BOX, true)) {
                    $selector = $node . $hover . '>.l-container';
                } elseif ($type === 'container' && in_array($property, self::CONTAINER_BOX, true)) {
                    $selector = $node . $hover . '>.l-box__in';
                    // A grid of columns, where the container sets them; a flexbox elsewhere.
                    $declaration .= $property === 'grid-template-columns' ? ';display:grid' : '';
                } elseif ($type === 'column' && !in_array($property, self::COLUMN_OWN, true)) {
                    $selector = $node . $hover . '>.l-wrap';
                } else {
                    $selector = $node . $hover;
                }
                if ($type === 'column' && $property === 'width') {
                    $declaration .= ';flex:none';
                    // Columns stack on phones unless the phone has a width of its own, as in Elementor.
                    if ($device !== 'mobile') {
                        $media = $device === 'desktop' ? '(min-width:768px)' : '(min-width:768px) and (max-width:1024px)';
                    }
                }
                // Phones get a library background's largest smaller copy, where no phone or tablet value of their own
                // takes its place. ponytail: one copy for every phone; media queries per copy if tablets need it too.
                $copy = $src === null ? null : self::phoneCopy($src, $view);
                $phone = Styles::DEVICES['mobile'];
                if ($copy !== null && $device === 'mobile') {
                    $declaration = 'background-image:url(' . $base . $copy . ')';
                } elseif ($copy !== null && !isset($style['mobile'][$key]) && ($device === 'tablet' || !isset($style['tablet'][$key]))) {
                    $sets[$phone][$selector][] = 'background-image:url(' . $base . $copy . ')';
                }
                $sets[$media][$selector][] = $declaration;
            }
            foreach ($sets as $media => $selectors) {
                foreach ($selectors as $selector => $declarations) {
                    $rules[$media] .= $selector . '{' . implode(';', $declarations) . '}';
                }
            }
        }

        return true;
    }

    /** The class a node's rules use: its id, and the document's number when an earlier document on the page took it. */
    private static function name(string $id, View $view): string
    {
        $current = (int) $view->get('layoutCurrent', 0);
        $ids = $view->get('layoutIds', []);
        $ids = is_array($ids) ? $ids : [];
        if (!isset($ids[$id])) {
            $ids[$id] = $current;
            $view->share('layoutIds', $ids);
        }

        return $ids[$id] === $current ? $id : $id . '-' . $current;
    }

    /** A library image's largest smaller copy (Media::srcset), encoded for url(); null when it has none. */
    private static function phoneCopy(string $src, View $view): ?string
    {
        $app = $view->get('app');
        $set = $app instanceof App ? $app->media()->srcset($src) : [];
        $copy = $set[count($set) - 2] ?? null;

        return $copy === null ? null : implode('/', array_map('rawurlencode', explode('/', $copy['src'])));
    }

    /** The base CSS of a type, from public/assets/blocks/<type>.css, without comments or line breaks. */
    public static function baseCss(string $type): string
    {
        /** @var array<string, string> $cache */
        static $cache = [];
        if (!isset($cache[$type])) {
            $file = dirname(__DIR__, 2) . '/assets/blocks/' . $type . '.css';
            $css = is_file($file) ? (string) file_get_contents($file) : '';
            $cache[$type] = trim((string) preg_replace(['#/\*.*?\*/#s', '/\s*\n\s*/'], '', $css));
        }

        return $cache[$type];
    }
}
