<?php

declare(strict_types=1);

/**
 * Links to the site's profiles, each an icon drawn here, so a page loads no
 * icon font. An address on the web opens in a new tab.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{items: list<array{network: string, url: string}>} $block urls checked when saved
 */
$stroke = ' fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"';
$icons = [
    'facebook' => '<path d="M13.5 21v-7.5h2.6l.4-3h-3V8.6c0-.9.3-1.5 1.6-1.5h1.6V4.4a21 21 0 0 0-2.4-.1c-2.3 0-3.9 1.4-3.9 4v2.2H8v3h2.4V21z"/>',
    'instagram' => '<rect x="3.5" y="3.5" width="17" height="17" rx="5"' . $stroke . '/><circle cx="12" cy="12" r="4"' . $stroke
        . '/><circle cx="17.3" cy="6.7" r="1.2"/>',
    'x' => '<path d="M3.8 4h4.8l11.6 16h-4.8z"/><path d="m19.4 4-6 6.8m-2.8 3.2-6 6.8"' . $stroke . '/>',
    'linkedin' => '<circle cx="5.8" cy="5.8" r="2"/><path d="M4 9h3.6v11H4zm6 0h3.4v1.6c.5-.9 1.7-1.9 3.5-1.9 3.6 0 4.2 2.4 4.2 5.4V20h-3.6v-5.2'
        . 'c0-1.3 0-2.9-1.8-2.9s-2.1 1.4-2.1 2.8V20H10z"/>',
    'youtube' => '<path fill-rule="evenodd" d="M21.6 7.2a2.5 2.5 0 0 0-1.8-1.8C18.2 5 12 5 12 5s-6.2 0-7.8.4a2.5 2.5 0 0 0-1.8 1.8C2 8.8 2 12 2 12'
        . 's0 3.2.4 4.8a2.5 2.5 0 0 0 1.8 1.8c1.6.4 7.8.4 7.8.4s6.2 0 7.8-.4a2.5 2.5 0 0 0 1.8-1.8c.4-1.6.4-4.8.4-4.8s0-3.2-.4-4.8M10 15V9l5.2 3z"/>',
    'tiktok' => '<path d="M16.4 3h-3.2v12.2a2.7 2.7 0 1 1-2.7-2.7l.7.1V9.4l-.7-.1a5.9 5.9 0 1 0 5.9 5.9V9.3a7.4 7.4 0 0 0 4.3 1.4V7.5'
        . 'a4.3 4.3 0 0 1-4.3-4.5"/>',
    'email' => '<rect x="3" y="5" width="18" height="14" rx="2"' . $stroke . '/><path d="m3.5 6.5 8.5 7 8.5-7"' . $stroke . '/>',
    'phone' => '<path d="M5 3.5h3.2l1.6 4.3-2.2 1.5a11.5 11.5 0 0 0 7.1 7.1l1.5-2.2 4.3 1.6v3.2a2 2 0 0 1-2.1 2A16.6 16.6 0 0 1 3 5.6'
        . 'a2 2 0 0 1 2-2.1"' . $stroke . '/>',
    'link' => '<path d="M10 14a4.2 4.2 0 0 0 6 0l3-3a4.2 4.2 0 0 0-6-6l-1 1m2 4a4.2 4.2 0 0 0-6 0l-3 3a4.2 4.2 0 0 0 6 6l1-1"' . $stroke . '/>',
];
$names = [
    'facebook' => 'Facebook', 'instagram' => 'Instagram', 'x' => 'X', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'tiktok' => 'TikTok',
    'email' => $this->t('Email'), 'phone' => $this->t('Phone'), 'link' => $this->t('Link'),
];
?>
<ul class="l-social__list">
    <?php foreach ($block['items'] as $item) :
        $link = $item['url'] === '' ? '' : ' href="' . $this->e($item['url']) . '"'
            . (preg_match('#^https?://#i', $item['url']) === 1 ? ' target="_blank" rel="noopener"' : '');
        ?>
    <li><a class="l-social__icon l-social__icon--<?= $item['network'] ?>"<?= $link ?> aria-label="<?= $this->e($names[$item['network']]) ?>">
        <svg viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><?= $icons[$item['network']] ?></svg></a></li>
    <?php endforeach; ?>
</ul>
