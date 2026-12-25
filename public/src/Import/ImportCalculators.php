<?php

declare(strict_types=1);

namespace Dotify\Lumos\Import;

use Dotify\Lumos\App;
use Dotify\Lumos\Calculator\Calculators;

/**
 * The calculators step of an import (Importer).
 *
 * @phpstan-import-type State from Importer
 */
final class ImportCalculators
{
    public function __construct(
        private readonly Importer $run,
        private readonly App $app,
        private readonly Client $client,
    ) {
    }

    /**
     * Stylemix's cost calculators as calculators of the Calculator module, before the pages that place them; its
     * templates stay behind. Without the module they are left out, and the report says how to bring them.
     *
     * @param State $state
     */
    public function calculators(array &$state): bool
    {
        if (!in_array('cost-calc', $state['types'] ?? [], true)) {
            return false;
        }
        if (!in_array('calculator', $this->app->modules()->enabled(), true)) {
            $reason = 'Cost calculators need the Calculator module. Turn it on under Modules and import again.';
            $this->run->problem($state, 'calculator', ['title' => 'Cost Calculator'], $reason);

            return false;
        }
        $list = $this->client->get('entries', ['type' => 'cost-calc', 'page' => $state['page']]);
        $calculators = new Calculators($this->app->db());
        foreach (Importer::items($list) as $item) {
            if (($item['status'] ?? '') !== 'publish') {
                $this->run->count($state, 'calculator', 'skipped');
                continue;
            }
            [$definition, $left] = Calculators::fromStylemix(is_array($item['fields'] ?? null) ? $item['fields'] : []);
            $name = trim((string) ($item['title'] ?? '')) ?: 'Calculator';
            $id = $this->run->mapped($state['site'], 'calculator', (int) ($item['id'] ?? 0));
            $id = $id !== null && $calculators->find($id) !== null ? $id : null;
            $this->run->count($state, 'calculator', $id === null ? 'created' : 'updated', $item);
            if (!$this->run->dry()) {
                $id ??= $calculators->create($name);
                $calculators->save($id, $name, $definition);
            }
            $this->run->map($state['site'], 'calculator', $item, $id ?? 0);
            $this->run->note($state, 'calculator', $item, 'Set its currency: the plugin kept it in its own settings.');
            foreach ($left as $field) {
                $named = ['id' => $item['id'] ?? 0, 'title' => $name . ' – ' . $field];
                $this->run->note($state, 'calculator', $named, 'This field could not come in.');
            }
        }

        return $this->run->next($state, $list);
    }
}
