<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Media\Media;

/**
 * The bodies of what an import brings in (Importer): Elementor's layouts converted, else the text. Kept for the run,
 * so the converter is made once.
 *
 * @phpstan-import-type State from Importer
 */
final class ImportLayouts
{
    /** The converter of this step, made when the first Elementor page needs it. */
    private ?Elementor $elementor = null;

    /** @var array<string, int>|null the library's images by their address on the old site, once asked for */
    private ?array $addresses = null;

    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
        private readonly Client $client,
        private readonly ?int $userId,
    ) {
    }

    /**
     * An entry's body: its Elementor layout converted, or else its text. Widgets that could not be converted are counted.
     *
     * @param State                $state
     * @param array<string, mixed> $item
     * @return array{v: int, sections: list<array<string, mixed>>}
     */
    public function layout(array &$state, array $item): array
    {
        $elementor = is_array($item['elementor'] ?? null) ? $item['elementor'] : [];
        $data = $elementor['data'] ?? null;
        if (($elementor['mode'] ?? null) === 'builder' && is_array($data) && $data !== []) {
            $this->elementor ??= $this->converter($state);
            try {
                $body = Layout::clean($this->elementor->layout($data), null, true, true, $this->app->media()->image(...));
                foreach ($this->elementor->missing as $widget => $count) {
                    $state['widgets'][$widget] = ($state['widgets'][$widget] ?? 0) + $count;
                }

                return $body;
            } catch (ValidationException) {
                $type = (string) ($item['type'] ?? 'page');
                $this->run->note($state, $type, $item, 'Its Elementor layout could not be read; its text came in instead.');
            }
        }

        return $this->body(self::html($this->textImages($state, $item, (string) ($item['content'] ?? ''))));
    }

    /**
     * The images in an entry's text as images of the library: by WordPress's wp-image-<id> class, or else by address,
     * a resized copy's (-1024x451) as its original's. One that is not in the library is left out, and the report says so.
     *
     * @param State                $state
     * @param array<string, mixed> $item
     */
    private function textImages(array &$state, array $item, string $html): string
    {
        $left = 0;
        $html = (string) preg_replace_callback('/<img\b[^>]*>/i', function (array $found) use ($state, &$left): string {
            $tag = (string) preg_replace('/\sdata-media\s*=\s*("[^"]*"|\'[^\']*\'|\S+)/i', '', $found[0]);
            $id = preg_match('/\bwp-image-(\d+)\b/', $tag, $class) === 1
                ? $this->run->mapped($state['site'], 'media', (int) $class[1])
                : null;
            $address = preg_match('/\ssrc\s*=\s*["\']?([^"\'\s>]+)/i', $tag, $src) === 1 ? html_entity_decode($src[1]) : '';
            if ($id === null && $address === '') {
                return ''; // an image without a file showed nothing on the old site either
            }
            $id ??= $this->mediaAt($state, $address);
            if ($id === null && $this->run->dry()) {
                // A dry run writes nothing: an image the address gives would come in.
                return $this->gives($address) ? '' : $this->leave($left);
            }
            $id ??= $this->fetched($state, $address);
            if ($id === null) {
                $left++;

                return '';
            }

            return '<img data-media="' . $id . '"' . substr($tag, 4);
        }, $html);
        if ($left > 0) {
            $reason = 'An image in its text is not in the library, so it is left out.';
            $this->run->note($state, (string) ($item['type'] ?? 'page'), $item, $reason);
        }

        return $html;
    }

    /**
     * An image the text shows from an address that is not in the library, such as one pasted from another site:
     * copied into the library once, so the page keeps it. Null when it cannot be had or is not an image.
     *
     * @param State $state
     */
    private function fetched(array $state, string $address): ?int
    {
        if (!str_starts_with($address, 'https://')) {
            return null;
        }
        // ponytail: the map's source ids are numbers, so an address's is its CRC32, as YouTube posters are.
        $source = crc32($address);
        $id = $this->run->mapped($state['site'], 'image', $source);
        if ($id !== null && $this->app->media()->image($id) !== null) {
            return $id;
        }
        $path = (string) tempnam(sys_get_temp_dir(), 'lumos-import-');
        try {
            $this->client->download($address, $path, $this->app->media()->maxFileBytes());
            // Its address may have no extension, as a pasted Google image's has not: the content says which it is.
            $extension = array_search((string) (new \finfo(FILEINFO_MIME_TYPE))->file($path), Media::TYPES, true);
            if (!is_string($extension) || !str_starts_with(Media::TYPES[$extension], 'image/')) {
                return null;
            }
            $name = pathinfo((string) parse_url($address, PHP_URL_PATH), PATHINFO_FILENAME) ?: 'image';
            $stored = $this->app->media()->storeFile($path, mb_substr(rawurldecode($name), 0, 60) . '.' . $extension, $this->userId);
            $this->run->map($state['site'], 'image', ['id' => $source, 'address' => $address], $stored['id']);

            return $stored['id'];
        } catch (ValidationException) {
            return null;
        } finally {
            @unlink($path);
        }
    }

    private function gives(string $address): bool
    {
        if (!str_starts_with($address, 'https://')) {
            return false;
        }
        try {
            $this->client->check($address);

            return true;
        } catch (ValidationException) {
            return false;
        }
    }

    private function leave(int &$left): string
    {
        $left++;

        return '';
    }

    /**
     * The library's image that came from an address on the old site, or from a resized copy of it.
     *
     * @param State $state
     */
    private function mediaAt(array $state, string $address): ?int
    {
        if ($this->addresses === null) {
            $this->addresses = [];
            foreach ($this->run->maps($state['site'], 'media') as $row) {
                $this->addresses[self::original((string) ($row['item']['address'] ?? ''))] = $row['target'];
            }
        }

        return $this->addresses[self::original($address)] ?? null;
    }

    /**
     * The address of the file an image address stands for, so that every form of one image is the same: a resized
     * copy (photo-1024x451.jpg), the copy Jetpack's image CDN serves (i0.wp.com/<site>/…), and the WebP that a
     * converter plugin added to the library in its place (photo-jpg-1.webp), are all photo.jpg.
     */
    public static function original(string $address): string
    {
        $address = strtok($address, '?#') ?: '';
        $address = (string) preg_replace('#^https?://i[0-3]\.wp\.com/#i', 'https://', $address);
        $address = (string) preg_replace('/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $address);

        return (string) preg_replace('/-(jpe?g|png|gif)(?:-\d+)?\.webp$/i', '.$1', $address);
    }

    /**
     * The converter, with the images that came in and the kit's colours and fonts.
     *
     * @param State $state
     */
    private function converter(array $state): Elementor
    {
        $kit = ['colors' => [], 'fonts' => []];
        $theme = [];
        foreach ($this->run->maps($state['site'], 'template') as $row) {
            $settings = $row['item']['elementor']['settings'] ?? null;
            if ((int) ($row['item']['id'] ?? 0) === ($state['kit'] ?? 0) && is_array($settings)) {
                $kit = Elementor::kit($settings);
                $theme = $settings;
            }
        }
        $library = function (?int $id): ?array {
            $item = $id === null ? null : $this->app->media()->find($id);
            $image = $id === null ? null : $this->app->media()->image($id);

            return $id === null || $item === null || $image === null ? null : ['id' => $id, 'alt' => (string) $item['alt']] + $image;
        };
        $media = fn (int $sourceId): ?array => $library($this->run->mapped($state['site'], 'media', $sourceId));
        // YouTube's picture of a video, copied into the library once, so the page shows it without asking YouTube.
        $poster = function (string $video) use ($state, $library): ?array {
            // ponytail: the map's source ids are numbers, so a video's is the CRC32 of its id; two sharing one share a poster.
            $source = crc32($video);
            $id = $this->run->mapped($state['site'], 'youtube', $source);
            if ($id !== null && $this->app->media()->find($id) !== null) {
                return $library($id);
            }
            if ($this->run->dry()) {
                return null;
            }
            // The widest picture first: the smaller one is 4:3, with black bars above and below a wide video.
            foreach (['maxresdefault', 'hqdefault'] as $size) {
                $path = (string) tempnam(sys_get_temp_dir(), 'lumos-import-');
                try {
                    $address = 'https://i.ytimg.com/vi/' . $video . '/' . $size . '.jpg';
                    $this->client->download($address, $path, $this->app->media()->maxFileBytes());
                    $stored = $this->app->media()->storeFile($path, $video . '.jpg', $this->userId);
                    $this->run->map($state['site'], 'youtube', ['id' => $source, 'video' => $video], $stored['id']);

                    return $library($stored['id']);
                } catch (ValidationException) {
                    // YouTube has no picture that wide for every video: the next size.
                } finally {
                    @unlink($path);
                }
            }

            return null;
        };

        $category = fn (int $sourceId): ?int => $this->run->mapped($state['site'], 'category', $sourceId);
        // A global widget's template: the elements the old site sent for it, from the templates step.
        $templates = [];
        foreach ($this->run->maps($state['site'], 'template') as $row) {
            $templates[(int) ($row['item']['id'] ?? 0)] = $row['item']['elementor']['data'] ?? null;
        }
        $template = static fn (int $id): ?array => is_array($templates[$id] ?? null) ? $templates[$id] : null;

        $dates = $state['dates'] ?? '';

        return new Elementor($media, $kit['colors'], $kit['fonts'], $state['address'], $poster, $category, $theme, $template, $dates);
    }

    /**
     * WordPress text as HTML: block markers go, and text written without paragraphs gets them, as WordPress
     * itself adds them when it shows the text.
     */
    private static function html(string $content): string
    {
        $content = (string) preg_replace('/<!--\s*\/?wp:.*?-->/s', '', $content);
        if (preg_match('/<(p|div|h[1-6]|ul|ol|table|blockquote|figure)[\s>]/i', $content) === 1) {
            return trim($content);
        }
        // ponytail: wpautop's simplest case, paragraphs and line breaks; shortcodes stay as text.
        $paragraphs = preg_split('/\n\s*\n/', str_replace("\r\n", "\n", trim($content))) ?: [];

        return implode('', array_map(
            static fn (string $paragraph): string => '<p>' . str_replace("\n", '<br>', trim($paragraph)) . '</p>',
            array_filter($paragraphs, static fn (string $paragraph): bool => trim($paragraph) !== ''),
        ));
    }

    /**
     * Text as a layout of one text block, as the article editor keeps a post.
     *
     * @return array{v: int, sections: list<array<string, mixed>>}
     */
    private function body(string $html): array
    {
        $text = ['id' => 'text', 'type' => 'text', 'content' => ['html' => $html]];
        $document = ['v' => 1, 'sections' => [['id' => 'post', 'type' => 'section', 'children' => [
            ['id' => 'column', 'type' => 'column', 'children' => [$text]],
        ]]]];

        return Layout::clean($document, null, true, true, $this->app->media()->image(...));
    }
}
