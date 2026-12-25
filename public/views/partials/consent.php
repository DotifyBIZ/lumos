<?php

declare(strict_types=1);

/**
 * The cookie banner, closed: assets/consent.js opens it on the site, the Cookies screen in its preview. Its words are
 * the owner's in this language, or the defaults; the categories are fixed. Reject all and Accept all look the same.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{layout: string, buttons: string, texts: array<string, array{title: string, text: string}>} $design
 * @var \Dotify\Lumos\Translator $t the language of the page
 * @var string $policy the privacy policy's address, or ''
 * @var bool $button whether a small button opens the banner again
 */
$words = $design['texts'][$t->locale()] ?? ['title' => '', 'text' => ''];
$title = $words['title'] !== '' ? $words['title'] : $t->t('Cookies');
$text = $words['text'] !== '' ? $words['text'] : $t->t('We would like to use cookies to see how the site is used and to measure our ads. You decide.');
$option = fn (string $name, string $label): string => '<label class="l-consent__option"><input type="checkbox"'
    . ($name === '' ? ' checked disabled' : ' name="' . $name . '"') . '> ' . $this->e($label) . '</label>';
?>
<dialog class="l-consent l-consent--<?= $this->e($design['layout']) ?> l-consent--<?= $this->e($design['buttons']) ?>" aria-labelledby="l-consent-title">
<h2 class="l-consent__title" id="l-consent-title"><?= $this->e($title) ?></h2>
<p class="l-consent__text"><?= $this->e($text) ?><?php if ($policy !== '') : ?> <a class="l-consent__link" href="<?= $this->e($policy) ?>"><?= $this->e($t->t('Privacy policy')) ?></a><?php endif; ?></p>
<div class="l-consent__options" hidden><?= $option('', $t->t('Necessary')) . $option('s', $t->t('Statistics')) . $option('m', $t->t('Marketing')) ?></div>
<div class="l-consent__actions">
<button class="l-consent__button" type="button" data-consent="reject"><?= $this->e($t->t('Reject all')) ?></button>
<button class="l-consent__button l-consent__button--choose" type="button" data-consent="choose" data-save="<?= $this->e($t->t('Save choice')) ?>"><?= $this->e($t->t('Choose')) ?></button>
<button class="l-consent__button" type="button" data-consent="accept"><?= $this->e($t->t('Accept all')) ?></button>
</div>
</dialog>
<?php if ($button) : ?>
<button class="l-consent__open" type="button" hidden><?= $this->e($t->t('Cookie settings')) ?></button>
<?php endif; ?>
