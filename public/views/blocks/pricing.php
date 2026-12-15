<?php

declare(strict_types=1);

/**
 * A pricing table: a title, a price for a period, crossed out under a sale price, the features the plan has and
 * lacks, a button and a ribbon.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{title: string, tag: string, price: string, sale: string, currency: string, after: bool, period: string,
 *            features: list<array{text: string, off: bool}>, button: string, url: string, ribbon: string} $block
 */
$tag = in_array($block['tag'], \Dotify\Lumos\Content\Blocks::TAGS, true) ? $block['tag'] : 'h2';
$amount = function (string $price) use ($block): string {
    $currency = '<span class="l-pricing__currency">' . $this->e($block['currency']) . '</span>';

    return $block['after'] ? $this->e($price) . $currency : $currency . $this->e($price);
};
?>
<div class="l-pricing__box">
    <?php if ($block['ribbon'] !== '') : ?>
    <span class="l-pricing__ribbon"><?= $this->e($block['ribbon']) ?></span>
    <?php endif; ?>
    <<?= $tag ?> class="l-pricing__title"><?= $this->e($block['title']) ?></<?= $tag ?>>
    <p class="l-pricing__tag">
        <?php if ($block['sale'] !== '') : ?>
        <del class="l-pricing__price l-pricing__price--was"><?= $amount($block['price']) ?></del>
        <span class="l-pricing__price"><?= $amount($block['sale']) ?></span>
        <?php else : ?>
        <span class="l-pricing__price"><?= $amount($block['price']) ?></span>
        <?php endif; ?>
        <span class="l-pricing__period"><?= $this->e($block['period']) ?></span>
    </p>
    <?php if ($block['features'] !== []) : ?>
    <ul class="l-pricing__list">
        <?php foreach ($block['features'] as $feature) : ?>
        <li class="l-pricing__item<?= $feature['off'] ? ' l-pricing__item--off' : '' ?>"><?= $feature['off']
            ? '<del>' . $this->e($feature['text']) . '</del>' : $this->e($feature['text']) ?></li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php if ($block['button'] !== '') : ?>
    <a class="l-pricing__button"<?= $block['url'] !== '' ? ' href="' . $this->e($block['url']) . '"' : '' ?>><?= $this->e($block['button']) ?></a>
    <?php endif; ?>
</div>
