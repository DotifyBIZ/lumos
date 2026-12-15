<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Icons;

/**
 * A map of an address. Google's map loads only when the visitor opens it (map.js), so the page asks Google for
 * nothing until then; without the script, the button opens the address on Google Maps.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{address: string, zoom: int} $block
 */
if ($block['address'] === '') {
    return;
}
$embed = 'https://maps.google.com/maps?' . http_build_query(['q' => $block['address'], 'z' => $block['zoom'], 'output' => 'embed']);
$search = 'https://www.google.com/maps/search/?' . http_build_query(['api' => 1, 'query' => $block['address']]);
?>
<div class="l-map__frame">
    <a class="l-map__open" href="<?= $this->e($search) ?>" data-l-map="<?= $this->e($embed) ?>">
        <?= Icons::svg('map-pin') ?>
        <span class="l-map__address"><?= $this->e($block['address']) ?></span>
        <span class="l-map__show"><?= $this->t('Show the map') ?></span>
    </a>
</div>
