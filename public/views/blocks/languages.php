<?php

declare(strict_types=1);

/**
 * Links to the site's languages: to this entry's version in each, or to the
 * language's home page where it has none. The page's controller shares the
 * links; without them, as in the editor, each language's home page.
 *
 * @var \Dotify\Lumos\View $this
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$locale = (string) $this->get('locale', '');
/** @var list<array{locale: string, url: string}>|null $languages */
$languages = $this->get('languages');
if (!is_array($languages)) {
    $locales = $app->contentLocales();
    $languages = array_map(static fn (string $code): array => [
        'locale' => $code, 'url' => $code === $locales[0] ? '/' : '/' . $code,
    ], $locales);
}
?>
<ul class="l-languages__list">
    <?php foreach ($languages as $language) : ?>
    <li><?php if ($language['locale'] === $locale) : ?><span class="l-languages__current" lang="<?= $this->e($language['locale']) ?>" aria-current="page"><?=
        $this->e(strtoupper($language['locale'])) ?></span><?php else : ?><a class="l-languages__link" href="<?= $this->e($this->url($language['url'])) ?>"
        hreflang="<?= $this->e($language['locale']) ?>" lang="<?= $this->e($language['locale']) ?>"><?= $this->e(strtoupper($language['locale'])) ?></a><?php
        endif; ?></li>
    <?php endforeach; ?>
</ul>
