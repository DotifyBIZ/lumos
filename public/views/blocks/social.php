<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Contact;
use Dotify\Lumos\Content\Icons;

/**
 * Links to the site's profiles, each an icon of the set drawn inline, so a
 * page loads no icon font. An address on the web opens in a new tab. With site,
 * the profiles of the site's settings stand in for its own.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{items: list<array{network: string, url: string}>, site?: bool} $block urls checked when saved
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$items = ($block['site'] ?? false) ? Contact::profiles($app->settings()) : $block['items'];
/** Network => its icon in the set (Icons). */
$icons = [
    'facebook' => 'brand-facebook', 'instagram' => 'brand-instagram', 'x' => 'brand-x', 'linkedin' => 'brand-linkedin',
    'youtube' => 'brand-youtube', 'tiktok' => 'brand-tiktok', 'email' => 'envelope', 'phone' => 'phone', 'link' => 'link',
];
$names = [
    'facebook' => 'Facebook', 'instagram' => 'Instagram', 'x' => 'X', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'tiktok' => 'TikTok',
    'email' => $this->t('Email'), 'phone' => $this->t('Phone'), 'link' => $this->t('Link'),
];
?>
<ul class="l-social__list">
    <?php foreach ($items as $item) :
        $link = $item['url'] === '' ? '' : ' href="' . $this->e($item['url']) . '"'
            . (preg_match('#^https?://#i', $item['url']) === 1 ? ' target="_blank" rel="noopener"' : '');
        ?>
    <li><a class="l-social__icon l-social__icon--<?= $item['network'] ?>"<?= $link ?> aria-label="<?= $this->e($names[$item['network']]) ?>">
        <?= Icons::svg($icons[$item['network']]) ?></a></li>
    <?php endforeach; ?>
</ul>
