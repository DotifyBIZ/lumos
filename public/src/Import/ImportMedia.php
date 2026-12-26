<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Exceptions\ValidationException;
use Dotify\Lumos\Media\Media;

/**
 * The media step of an import (Importer): the old site's library, a few files a step.
 *
 * @phpstan-import-type State from Importer
 */
final class ImportMedia
{
    /** Media files downloaded in one step. */
    private const FILES_PER_STEP = 5;

    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
        private readonly Client $client,
        private readonly ?int $userId,
    ) {
    }

    /** @param State $state */
    public function media(array &$state): bool
    {
        $began = $this->run->now();
        $taken = 0;
        $list = $this->client->get('media', ['page' => $state['page']]);
        $items = Importer::items($list);
        $media = $this->app->media();
        foreach (array_slice($items, $state['offset'], self::FILES_PER_STEP) as $item) {
            if ($taken++ > 0 && $this->run->now() - $began >= Importer::STEP_SECONDS) {
                break; // the offset says where the next step goes on
            }
            $state['offset']++;
            $id = (int) ($item['id'] ?? 0);
            $alt = (string) ($item['alt'] ?? '');
            $mapped = $this->run->mapped($state['site'], 'media', $id);
            if ($mapped !== null && $media->find($mapped) !== null) {
                if (!$this->run->dry()) {
                    $media->updateAlt($mapped, $alt);
                }
                $this->run->map($state['site'], 'media', $item, $mapped);
                $this->run->count($state, 'media', 'updated', $item);
                continue;
            }
            $address = (string) ($item['address'] ?? '');
            $name = basename((string) (parse_url($address, PHP_URL_PATH) ?? '')) ?: 'file';
            $path = (string) tempnam(sys_get_temp_dir(), 'lumos-import-');
            try {
                if ($this->run->dry()) {
                    // What the library refuses by its name, then whether the site gives the file, without downloading it.
                    if (!isset(Media::TYPES[strtolower(pathinfo($name, PATHINFO_EXTENSION))])) {
                        $refused = 'This type of file is not allowed. Use JPG, PNG, GIF, WebP, AVIF, SVG, PDF or Lottie JSON.';
                        throw new ValidationException(['file' => $refused]);
                    }
                    $this->client->check($address);
                    $stored = ['id' => 0];
                } else {
                    $this->client->download($address, $path, $media->maxFileBytes());
                    $stored = $media->storeFile($path, rawurldecode($name), $this->userId);
                    $media->updateAlt($stored['id'], $alt);
                }
                $this->run->map($state['site'], 'media', $item, $stored['id']);
                $this->run->count($state, 'media', 'created', $item);
            } catch (ValidationException $exception) {
                $this->run->problem($state, 'media', $item + ['title' => $name], $exception->first());
            } finally {
                @unlink($path);
            }
        }
        if ($state['offset'] < count($items)) {
            return true;
        }
        $state['offset'] = 0;

        return $this->run->next($state, $list);
    }
}
