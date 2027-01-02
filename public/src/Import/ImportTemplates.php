<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\SiteStyle;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * The templates step of an import (Importer): Elementor's templates and kit, first of all.
 *
 * @phpstan-import-type State from Importer
 */
final class ImportTemplates
{
    /** Said when the manifest names a kit that does not come in: its branding would be lost without a word. */
    public const NO_KIT = 'The Elementor kit of the site could not be read. Update Lumos Exporter on the site to 1.1.1 or later.';

    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
        private readonly Client $client,
    ) {
    }

    /**
     * Elementor's templates and kit, kept as the site sent them: the kit's colours and fonts for the pages that
     * follow, the templates for the Theme Builder to place. The kit's Theme Style becomes the site's (SiteStyle), over
     * what the WordPress theme drew where the exporter sent it (GeneratePress).
     *
     * @param State $state
     */
    public function templates(array &$state): bool
    {
        if (!in_array('elementor_library', $state['types'] ?? [], true)) {
            // No kit: the theme's look is the site's.
            if (isset($state['theme']) && !$this->run->dry()) {
                $this->app->settings()->set(SiteStyle::SETTING, $state['theme']['style']);
            }

            return false;
        }
        $list = $this->client->get('entries', ['type' => 'elementor_library', 'page' => $state['page']]);
        foreach (Importer::items($list) as $item) {
            $this->run->map($state['site'], 'template', $item, 0);
            $settings = $item['elementor']['settings'] ?? null;
            if ((int) ($item['id'] ?? 0) === ($state['kit'] ?? 0) && is_array($settings) && $settings !== []) {
                $state['kit_read'] = true;
                // The kit's colours become the brand's, which the converted layouts point at; the site's own stay.
                $palette = $this->app->palette();
                $colors = array_column($palette->all(), null, 'key');
                foreach (Elementor::palette($settings) as $color) {
                    $colors[$color['key']] = $color;
                }
                try {
                    // The kit's Theme Style wins over the theme's, as Elementor's stylesheet comes after it.
                    $style = Elementor::theme($settings);
                    foreach ($state['theme']['style'] ?? [] as $device => $values) {
                        $style[$device] = ($style[$device] ?? []) + $values;
                    }
                    if (!$this->run->dry()) {
                        $palette->save(array_values($colors));
                        $this->app->settings()->set(SiteStyle::SETTING, $style);
                    }
                    $this->run->count($state, 'setting', 'updated', $item);
                } catch (ValidationException $exception) {
                    $this->run->note($state, 'template', $item, $exception->first());
                }
            }
        }

        if ($this->run->next($state, $list)) {
            return true;
        }
        // Nothing but templates is written by now: the steps after this one bring in the content.
        if (($state['kit'] ?? 0) > 0 && !($state['kit_read'] ?? false)) {
            throw new ValidationException(['kit' => self::NO_KIT]);
        }

        return false;
    }
}
