<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Icons;
use Dotify\Lumos\Http\Request;

/**
 * Buttons that share the page: plain links to each network's share page, so the page itself asks no network for
 * anything; print needs share.js.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{networks: list<string>, labels: bool} $block networks of Blocks::SHARES
 */
$request = $this->get('request');
$address = $request instanceof Request ? $request->origin() . $this->url($request->path) : '';
$post = $this->get('post');
$title = $post instanceof Entry ? $post->title : (string) $this->get('siteName', '');
$links = [
    'facebook' => 'https://www.facebook.com/sharer/sharer.php?' . http_build_query(['u' => $address]),
    'x' => 'https://x.com/intent/post?' . http_build_query(['url' => $address, 'text' => $title]),
    'linkedin' => 'https://www.linkedin.com/sharing/share-offsite/?' . http_build_query(['url' => $address]),
    'email' => 'mailto:?' . http_build_query(['subject' => $title, 'body' => $address], '', '&', PHP_QUERY_RFC3986),
];
$icons = ['facebook' => 'brand-facebook', 'x' => 'brand-x', 'linkedin' => 'brand-linkedin', 'email' => 'envelope', 'print' => 'printer'];
$names = ['facebook' => 'Facebook', 'x' => 'X', 'linkedin' => 'LinkedIn', 'email' => $this->t('Email'), 'print' => $this->t('Print')];
?>
<ul class="l-share__list">
    <?php foreach ($block['networks'] as $network) :
        $inside = Icons::svg($icons[$network]) . ($block['labels'] ? '<span>' . $this->e($names[$network]) . '</span>' : '');
        $label = $block['labels'] ? '' : ' aria-label="' . $this->e($names[$network]) . '"';
        ?>
    <li>
        <?php if ($network === 'print') : ?>
        <button class="l-share__item l-share__item--print" type="button" data-l-print<?= $label ?>><?= $inside ?></button>
        <?php else : ?>
        <a class="l-share__item l-share__item--<?= $network ?>" href="<?= $this->e($links[$network]) ?>"<?= $network === 'email' ? '' : ' target="_blank" rel="noopener"' ?><?= $label ?>><?= $inside ?></a>
        <?php endif; ?>
    </li>
    <?php endforeach; ?>
</ul>
