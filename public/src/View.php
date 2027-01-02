<?php

declare(strict_types=1);

namespace Dotify\Lumos;

use Dotify\Lumos\Exceptions\LumosException;

/**
 * Renders plain PHP templates. Inside a template `$this` is the view, so a
 * template writes `<?= $this->e($title) ?>` and `<?= $this->t('Save') ?>`.
 * Templates are looked up in the folders given, first match wins, which is how
 * a theme overrides a core template.
 *
 * Escape everything: e() for text and attributes, url() for links. Raw output
 * is only for HTML that Lumos built or sanitised itself.
 */
final class View
{
    /** @var array<string, mixed> */
    private array $shared;

    private ?string $layout = null;

    private bool $firstImageDrawn = false;

    /** @var array<string, mixed> */
    private array $layoutData = [];

    /** @var array<string, string> */
    private array $sections = [];

    /**
     * @param list<string>         $paths  template folders, searched in order
     * @param array<string, mixed> $shared values every template can read with get()
     */
    public function __construct(
        private readonly array $paths,
        private readonly Translator $translator,
        private readonly string $basePath = '',
        array $shared = [],
        private readonly string $assetVersion = '',
    ) {
        $this->shared = $shared;
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = []): string
    {
        $file = $this->find($template);
        $previousLayout = $this->layout;
        $this->layout = null;

        $content = $this->capture($file, $data);

        if ($this->layout !== null) {
            $layout = $this->layout;
            $layoutData = array_merge($data, $this->layoutData, ['content' => $content]);
            $this->layout = null;
            $this->layoutData = [];
            $content = $this->render($layout, $layoutData);
        }
        $this->layout = $previousLayout;

        return $content;
    }

    /**
     * Called from a template: wrap my output in this layout.
     *
     * @param array<string, mixed> $data
     */
    public function layout(string $template, array $data = []): void
    {
        $this->layout = $template;
        $this->layoutData = $data;
    }

    /**
     * Renders a partial template with its own data.
     *
     * @param array<string, mixed> $data
     */
    public function insert(string $template, array $data = []): string
    {
        $previousLayout = $this->layout;
        $html = $this->capture($this->find($template), $data);
        $this->layout = $previousLayout;

        return $html;
    }

    public function exists(string $template): bool
    {
        foreach ($this->paths as $path) {
            if (is_file($path . '/' . $template . '.php')) {
                return true;
            }
        }

        return false;
    }

    public function share(string $name, mixed $value): void
    {
        $this->shared[$name] = $value;
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return $this->shared[$name] ?? $default;
    }

    public function start(string $section): void
    {
        $this->sections[$section] = '';
        ob_start();
    }

    public function stop(string $section): void
    {
        $this->sections[$section] = (string) ob_get_clean();
    }

    public function section(string $section, string $default = ''): string
    {
        return $this->sections[$section] ?? $default;
    }

    /** Escapes text for HTML element content and quoted attribute values. */
    public function e(string|int|float|null $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /** Translated and escaped. */
    public function t(string $text, string|int|float ...$args): string
    {
        return $this->e($this->translator->t($text, ...$args));
    }

    /** Translated plural, escaped. */
    public function plural(string $singular, string $plural, int $count, string|int|float ...$args): string
    {
        return $this->e($this->translator->plural($singular, $plural, $count, ...$args));
    }

    public function translator(): Translator
    {
        return $this->translator;
    }

    /**
     * A URL inside this site, escaped for an attribute.
     *
     * @param array<string, string|int> $query
     */
    public function url(string $path, array $query = []): string
    {
        return $this->e(self::path($this->basePath, $path, $query));
    }

    /**
     * The srcset and sizes attributes of a library image that has smaller copies (Media::srcset), with a space before
     * them; empty without copies, or in a view without the site. $sizes is how wide the image shows; by default the
     * width of a section's content, or the share of it that the column the image stands in takes (Layout).
     */
    public function srcset(?int $media, ?string $sizes = null): string
    {
        if ($sizes === null) {
            $share = (float) $this->get('imageShare', 1.0);
            // Columns stack on phones, so there the image is as wide as the screen.
            $sizes = $share < 1
                ? sprintf('(min-width: 1140px) %dpx, (min-width: 768px) %svw, 100vw', (int) ceil(1140 * $share), round(100 * $share, 2))
                : '(min-width: 1140px) 1140px, 100vw';
        }
        $app = $this->shared['app'] ?? null;
        $set = $media !== null && $app instanceof App ? $app->media()->srcset($media) : [];
        if ($set === []) {
            return '';
        }
        $candidates = array_map(fn (array $image): string => $this->url($image['src']) . ' ' . $image['width'] . 'w', $set);

        return ' srcset="' . implode(', ', $candidates) . '" sizes="' . $this->e($sizes) . '"';
    }

    /**
     * The loading attributes of a content image, with a space before them: the first one drawn on the page is the
     * likely largest paint, so it loads at once with high priority; the others wait when $lazy.
     */
    public function loading(bool $lazy): string
    {
        if (!$this->firstImageDrawn) {
            $this->firstImageDrawn = true;

            return ' fetchpriority="high"';
        }

        return $lazy ? ' loading="lazy"' : '';
    }

    /** Where the site lives below the host, such as /lumos; empty at the root. */
    public function basePath(): string
    {
        return $this->basePath;
    }

    /** A static file under public/, with a version so browsers fetch it again after an update. */
    public function asset(string $path): string
    {
        $url = $this->basePath . '/' . ltrim($path, '/');

        return $this->e($this->assetVersion === '' ? $url : $url . '?v=' . rawurlencode($this->assetVersion));
    }

    /** An icon from the sprite in assets/icons.svg, hidden from screen readers. */
    public function icon(string $name, string $class = 'icon'): string
    {
        return '<svg class="' . $this->e($class) . '" aria-hidden="true"><use href="'
            . $this->asset('assets/icons.svg') . '#' . $this->e($name) . '"/></svg>';
    }

    /**
     * The menu of one of the places the theme names in its theme.json, drawn by partials/menu.php, which a
     * theme may override. Empty while the place has no menu.
     */
    public function menu(string $location): string
    {
        $menus = $this->get('menus');
        $menu = is_array($menus) ? ($menus[$location] ?? null) : null;
        if (!is_array($menu) || ($menu['items'] ?? []) === []) {
            return '';
        }

        return $this->insert('partials/menu', ['location' => $location] + $menu);
    }

    /** A UTC database time shown in the site's time zone, shared as "timezone". */
    public function date(?string $utc, string $format = 'Y-m-d H:i'): string
    {
        if ($utc === null || $utc === '') {
            return '';
        }
        $zone = $this->get('timezone', 'UTC');
        try {
            $time = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));

            $text = $time->setTimezone(new \DateTimeZone(is_string($zone) ? $zone : 'UTC'))->format($format);
            // A month's name in the site's language, as it reads after the day: 19 listopada 2020.
            $months = '/January|February|March|April|May|June|July|August|September|October|November|December/';

            return $this->e(str_contains($format, 'F')
                ? (string) preg_replace_callback($months, fn (array $month): string => $this->translator->t($month[0]), $text)
                : $text);
        } catch (\Exception) {
            return $this->e($utc);
        }
    }

    /**
     * A path inside this site. Control characters go and backslashes count as
     * slashes, as browsers read them, so "\evil.com" cannot leave the site.
     *
     * @param array<string, string|int> $query
     */
    public static function path(string $basePath, string $path, array $query = []): string
    {
        $path = str_replace('\\', '/', (string) preg_replace('/[\x00-\x1F\x7F]/', '', $path));
        $url = $basePath . '/' . ltrim($path, '/');
        if ($url !== '/' && str_ends_with($url, '/') && $path !== '/') {
            $url = rtrim($url, '/');
        }
        if ($url === '') {
            $url = '/';
        }

        return $query === [] ? $url : $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function find(string $template): string
    {
        if (preg_match('#^[a-z0-9][a-z0-9/_-]*$#', $template) !== 1 || str_contains($template, '..')) {
            throw new LumosException('Invalid template name: ' . $template);
        }
        foreach ($this->paths as $path) {
            $file = $path . '/' . $template . '.php';
            if (is_file($file)) {
                return $file;
            }
        }
        throw new LumosException('Template not found: ' . $template);
    }

    /**
     * Runs a template. It may call layout(), which changes $this->layout.
     *
     * @param array<string, mixed> $data
     * @phpstan-impure
     */
    private function capture(string $file, array $data): string
    {
        $level = ob_get_level();
        ob_start();
        try {
            (function (string $__file, array $__data): void {
                extract($__data, EXTR_SKIP);
                require $__file;
            })->call($this, $file, $data);
        } catch (\Throwable $exception) {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            throw $exception;
        }

        return (string) ob_get_clean();
    }
}
