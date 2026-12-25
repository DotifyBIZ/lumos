<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Content\SiteStyle;
use Dotify\Lumos\Exceptions\ValidationException;

/**
 * The fonts step of an import (Importer).
 *
 * @phpstan-import-type State from Importer
 */
final class ImportFonts
{
    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
    ) {
    }

    /**
     * The fonts the imported layouts and the kit's style use, kept on this site (Fonts), one family a step. A family
     * Google Fonts does not have is noted; its text shows in the theme's font.
     *
     * @param State $state
     */
    public function fonts(array &$state): bool
    {
        if ($this->run->dry()) {
            return false;
        }
        // The families are read from every imported layout once, on the first step, and kept in the state.
        if (!isset($state['fonts'])) {
            $families = [];
            $bodies = [$this->app->settings()->get(SiteStyle::SETTING)];
            foreach ($this->run->maps($state['site'], null, ['page', 'post', 'entry', 'part', 'single', 'missing']) as $row) {
                $bodies[] = $this->app->entries()->find($row['target'])?->body;
            }
            foreach ($bodies as $body) {
                $json = $body === null ? '' : (string) json_encode($body, Importer::JSON);
                preg_match_all('/font-family":"\\\\"([A-Za-z0-9 ]{1,60})\\\\"/', $json, $match);
                foreach ($match[1] as $family) {
                    $families[$family] = true;
                }
            }
            $families = array_map(strval(...), array_keys($families));
            sort($families);
            $state['fonts'] = $families;

            return $families !== [];
        }
        $began = $this->run->now();
        $taken = 0;
        $fonts = $this->app->fonts();
        while (($family = $state['fonts'][$state['offset']] ?? null) !== null) {
            if ($taken++ > 0 && $this->run->now() - $began >= Importer::STEP_SECONDS) {
                return true;
            }
            $state['offset']++;
            try {
                $had = $fonts->has($family);
                $fonts->add($family);
                $this->run->count($state, 'font', $had ? 'updated' : 'created');
            } catch (ValidationException $exception) {
                $this->run->problem($state, 'font', ['name' => $family], $exception->first());
            }
        }

        return false;
    }
}
