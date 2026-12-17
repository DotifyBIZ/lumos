<?php

declare(strict_types=1);

/**
 * What a module draws in a page: its filter block.<module> gets the item and this view, and gives back HTML it has
 * escaped. Nothing while the module is off.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{module: string, item: string} $block cleaned when saved
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$html = $block['module'] === '' ? '' : $app->events->filter('block.' . $block['module'], '', $block['item'], $this);
echo is_string($html) ? $html : '';
