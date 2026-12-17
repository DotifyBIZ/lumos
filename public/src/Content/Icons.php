<?php

declare(strict_types=1);

namespace Dotify\Lumos\Content;

use Dotify\Lumos\App;
use Dotify\Lumos\View;

/**
 * The icons blocks draw: public/assets/blocks/icons.svg, one symbol per line. Heroicons outline (star), solid
 * (star-solid) and brand marks (brand-facebook). A block's icon is one of those names, or media:<id>, an SVG
 * of the media library.
 */
final class Icons
{
    /** What an icon the set does not have becomes. */
    public const FALLBACK = 'star';

    /** Font Awesome => Heroicons, where the names differ. */
    private const ALIASES = [
        'address-book' => 'book-open', 'address-card' => 'identification', 'angle-double-down' => 'chevron-double-down',
        'angle-double-left' => 'chevron-double-left', 'angle-double-right' => 'chevron-double-right',
        'angle-double-up' => 'chevron-double-up', 'angle-down' => 'chevron-down', 'angle-left' => 'chevron-left',
        'angle-right' => 'chevron-right', 'angle-up' => 'chevron-up', 'arrow-alt-circle-right' => 'arrow-right-circle',
        'arrow-circle-right' => 'arrow-right-circle', 'arrow-right-long' => 'arrow-long-right', 'arrow-left-long' => 'arrow-long-left',
        'balance-scale' => 'scale', 'ban' => 'no-symbol', 'bars' => 'bars-3', 'bell-slash' => 'bell-slash', 'blog' => 'newspaper',
        'book' => 'book-open', 'box' => 'cube', 'box-open' => 'archive-box', 'bullhorn' => 'megaphone', 'bullseye' => 'viewfinder-circle',
        'calendar-alt' => 'calendar-days', 'calendar-check' => 'calendar-days', 'calendar-days' => 'calendar-days', 'car' => 'truck',
        'caret-down' => 'chevron-down', 'caret-left' => 'chevron-left', 'caret-right' => 'chevron-right', 'caret-up' => 'chevron-up',
        'cart-shopping' => 'shopping-cart', 'certificate' => 'check-badge', 'chart-line' => 'presentation-chart-line',
        'chart-pie' => 'chart-pie', 'check-circle' => 'check-circle', 'check-double' => 'check', 'check-square' => 'check-circle',
        'circle-check' => 'check-circle', 'circle-info' => 'information-circle', 'circle-question' => 'question-mark-circle',
        'circle-xmark' => 'x-circle', 'clipboard-check' => 'clipboard-document-check', 'clipboard-list' => 'clipboard-document-list',
        'clock-rotate-left' => 'clock', 'close' => 'x-mark', 'cloud-download-alt' => 'cloud-arrow-down',
        'cloud-upload-alt' => 'cloud-arrow-up', 'code' => 'code-bracket', 'cog' => 'cog-6-tooth', 'cogs' => 'cog-6-tooth',
        'comment' => 'chat-bubble-left', 'comment-alt' => 'chat-bubble-bottom-center', 'comment-dots' => 'chat-bubble-left-ellipsis',
        'comments' => 'chat-bubble-left-right', 'compass' => 'map', 'copy' => 'document-duplicate', 'database' => 'circle-stack',
        'desktop' => 'computer-desktop', 'dollar-sign' => 'currency-dollar', 'download' => 'arrow-down-tray', 'edit' => 'pencil-square',
        'ellipsis-h' => 'ellipsis-horizontal', 'ellipsis-v' => 'ellipsis-vertical', 'envelope-open' => 'envelope-open',
        'envelope-open-text' => 'envelope-open', 'euro-sign' => 'currency-euro', 'exclamation' => 'exclamation-circle',
        'exclamation-circle' => 'exclamation-circle', 'exclamation-triangle' => 'exclamation-triangle',
        'external-link-alt' => 'arrow-top-right-on-square', 'external-link' => 'arrow-top-right-on-square', 'eye-slash' => 'eye-slash',
        'file' => 'document', 'file-alt' => 'document-text', 'file-lines' => 'document-text', 'file-pdf' => 'document-text',
        'file-invoice' => 'document-text', 'file-download' => 'document-arrow-down', 'filter' => 'funnel', 'fingerprint' => 'finger-print',
        'flag-checkered' => 'flag', 'folder-open' => 'folder-open', 'gear' => 'cog-6-tooth', 'gears' => 'cog-6-tooth',
        'globe-africa' => 'globe-europe-africa', 'globe-americas' => 'globe-americas', 'globe-asia' => 'globe-asia-australia',
        'globe-europe' => 'globe-europe-africa', 'globe' => 'globe-alt', 'graduation-cap' => 'academic-cap',
        'greater-than' => 'chevron-right',
        'hand-point-right' => 'hand-raised', 'hands-helping' => 'hand-raised', 'handshake' => 'hand-raised', 'hdd' => 'server',
        'headphones' => 'speaker-wave', 'headset' => 'lifebuoy', 'heart-pulse' => 'heart', 'history' => 'clock',
        'home' => 'home', 'hourglass' => 'clock', 'hourglass-half' => 'clock', 'house' => 'home', 'id-card' => 'identification',
        'image' => 'photo', 'images' => 'photo', 'inbox' => 'inbox', 'industry' => 'building-office-2', 'info' => 'information-circle',
        'info-circle' => 'information-circle', 'laptop' => 'computer-desktop', 'laptop-code' => 'code-bracket-square',
        'leaf' => 'sparkles', 'less-than' => 'chevron-left', 'level-up-alt' => 'arrow-up', 'lightbulb' => 'light-bulb',
        'list' => 'list-bullet',
        'list-alt' => 'queue-list', 'list-check' => 'clipboard-document-check', 'list-ol' => 'numbered-list',
        'list-ul' => 'list-bullet', 'location-arrow' => 'paper-airplane', 'location-dot' => 'map-pin', 'location-pin' => 'map-pin',
        'lock-open' => 'lock-open', 'long-arrow-alt-right' => 'arrow-long-right', 'long-arrow-right' => 'arrow-long-right',
        'magic' => 'sparkles', 'map-marked-alt' => 'map', 'map-marker' => 'map-pin', 'map-marker-alt' => 'map-pin',
        'map-signs' => 'map', 'mobile' => 'device-phone-mobile', 'mobile-alt' => 'device-phone-mobile',
        'mobile-screen' => 'device-phone-mobile', 'money-bill' => 'banknotes', 'money-bill-wave' => 'banknotes',
        'mouse-pointer' => 'cursor-arrow-rays', 'music' => 'musical-note', 'network-wired' => 'server-stack',
        'newspaper' => 'newspaper', 'paper-plane' => 'paper-airplane', 'paperclip' => 'paper-clip', 'pen' => 'pencil',
        'pen-to-square' => 'pencil-square', 'pencil-alt' => 'pencil', 'pen-fancy' => 'pencil', 'people-group' => 'user-group',
        'percent' => 'receipt-percent', 'phone-alt' => 'phone', 'phone-square' => 'phone', 'phone-volume' => 'phone-arrow-up-right',
        'piggy-bank' => 'banknotes', 'play-circle' => 'play-circle', 'plug' => 'bolt', 'plus-circle' => 'plus-circle',
        'power-off' => 'power', 'print' => 'printer', 'question' => 'question-mark-circle', 'question-circle' => 'question-mark-circle',
        'quote-left' => 'chat-bubble-left', 'quote-right' => 'chat-bubble-left', 'redo' => 'arrow-path', 'reply' => 'arrow-uturn-left',
        'robot' => 'cpu-chip', 'rocket' => 'rocket-launch', 'route' => 'map', 'rss' => 'rss', 'search' => 'magnifying-glass',
        'server' => 'server', 'share' => 'share', 'share-alt' => 'share', 'shield' => 'shield-check', 'shield-alt' => 'shield-check',
        'shield-halved' => 'shield-check', 'shipping-fast' => 'truck', 'shopping-bag' => 'shopping-bag',
        'shopping-basket' => 'shopping-cart',
        'sign-in-alt' => 'arrow-right-end-on-rectangle', 'sign-out-alt' => 'arrow-right-start-on-rectangle',
        'sitemap' => 'rectangle-group', 'sliders-h' => 'adjustments-horizontal', 'sliders' => 'adjustments-horizontal',
        'smile' => 'face-smile', 'spinner' => 'arrow-path', 'star-half-alt' => 'star', 'store' => 'building-storefront',
        'sync' => 'arrow-path', 'sync-alt' => 'arrow-path', 'tachometer-alt' => 'chart-bar', 'tags' => 'tag',
        'tasks' => 'clipboard-document-list',
        'th' => 'squares-2x2', 'th-large' => 'squares-2x2', 'thumbs-down' => 'hand-thumb-down', 'thumbs-up' => 'hand-thumb-up',
        'thumbtack' => 'map-pin', 'times' => 'x-mark', 'times-circle' => 'x-circle', 'tint' => 'beaker', 'tools' => 'wrench-screwdriver',
        'trash-alt' => 'trash', 'trash-can' => 'trash', 'tree' => 'sparkles', 'truck-fast' => 'truck', 'tv' => 'tv',
        'undo' => 'arrow-uturn-left',
        'university' => 'building-library', 'unlock' => 'lock-open', 'unlock-alt' => 'lock-open', 'upload' => 'arrow-up-tray',
        'user-alt' => 'user', 'user-circle' => 'user-circle', 'user-friends' => 'users', 'user-plus' => 'user-plus',
        'user-tie' => 'user', 'users-cog' => 'user-group', 'utensils' => 'cake', 'video' => 'video-camera', 'volume-up' => 'speaker-wave',
        'wallet' => 'wallet', 'warehouse' => 'building-office', 'wifi' => 'wifi', 'window-close' => 'x-mark', 'wrench' => 'wrench',
        'xmark' => 'x-mark',
    ];

    /** Font Awesome brand => the brand mark Lumos has. */
    private const BRANDS = [
        'facebook' => 'facebook', 'facebook-f' => 'facebook', 'facebook-square' => 'facebook', 'square-facebook' => 'facebook',
        'instagram' => 'instagram', 'instagram-square' => 'instagram', 'square-instagram' => 'instagram',
        'twitter' => 'x', 'twitter-square' => 'x', 'x-twitter' => 'x', 'square-x-twitter' => 'x', 'square-twitter' => 'x',
        'linkedin' => 'linkedin', 'linkedin-in' => 'linkedin', 'youtube' => 'youtube', 'youtube-square' => 'youtube',
        'square-youtube' => 'youtube', 'tiktok' => 'tiktok',
    ];

    public static function exists(string $name): bool
    {
        return isset(self::symbols()[$name]);
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::symbols());
    }

    /** An icon of the set as inline SVG, hidden from screen readers: the text beside it, or a label, says what it means. */
    public static function svg(string $name): string
    {
        [$attributes, $inner] = self::symbols()[$name] ?? self::symbols()[self::FALLBACK];

        return '<svg ' . $attributes . ' aria-hidden="true" focusable="false">' . $inner . '</svg>';
    }

    /**
     * A block's icon as HTML: a name of the set, or an SVG of the library (from the app the view shares), inline when
     * it is plain shapes so it takes the colour around it, else as an image.
     */
    public static function html(string $icon, View $view): string
    {
        $app = $view->get('app');
        if (preg_match('/^media:(\d{1,10})$/', $icon, $match) !== 1 || !$app instanceof App) {
            return self::svg($icon);
        }
        $media = $app->media();
        $inline = $media->svg((int) $match[1]);
        if ($inline !== null) {
            return $inline;
        }
        $image = $media->image((int) $match[1]);

        return $image === null ? self::svg(self::FALLBACK) : '<img src="' . $view->url($image['src']) . '" alt="">';
    }

    /**
     * The icon of the set a Font Awesome class list such as "fas fa-globe-europe" names: solid for fas, the outline
     * for far, the brand mark for fab; null when the set has none like it.
     */
    public static function fromFontAwesome(string $classes): ?string
    {
        $style = 'solid';
        $name = '';
        foreach (preg_split('/\s+/', strtolower(trim($classes))) ?: [] as $class) {
            $style = match ($class) {
                'far', 'fa-regular' => 'outline',
                'fab', 'fa-brands' => 'brand',
                'fas', 'fa-solid', 'fa' => 'solid',
                default => $style,
            };
            if (preg_match('/^fa-([a-z0-9-]+)$/', $class, $match) === 1 && !in_array($match[1], ['solid', 'regular', 'brands'], true)) {
                $name = $match[1];
            }
        }
        if (isset(self::BRANDS[$name])) {
            return 'brand-' . self::BRANDS[$name];
        }
        if ($style === 'brand' || $name === '') {
            return null;
        }
        $found = self::ALIASES[$name] ?? $name;
        if (!self::exists($found)) {
            return null;
        }

        return $style === 'solid' && self::exists($found . '-solid') ? $found . '-solid' : $found;
    }

    /** @return array<string, array{string, string}> name => the symbol's attributes and markup */
    private static function symbols(): array
    {
        /** @var array<string, array{string, string}>|null $cache */
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            $sprite = (string) @file_get_contents(dirname(__DIR__, 2) . '/assets/blocks/icons.svg');
            preg_match_all('/^<symbol id="([a-z0-9-]+)" ([^>]*)>(.*)<\/symbol>$/m', $sprite, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $cache[$match[1]] = [$match[2], $match[3]];
            }
        }

        return $cache;
    }
}
