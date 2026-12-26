<?php

declare(strict_types=1);

/**
 * Cookies (CookiesController): the outside tools loaded after consent, the banner with its preview, and what visitors
 * allowed. The preview (assets/consent-builder.js) is the site's own banner markup, drawn for each language.
 *
 * @var \Dotify\Lumos\View $this
 * @var array<string, string> $values
 * @var list<array{name: string, category: string, code: string, addresses: string, remove: string}>|null $code the site's own code, null for someone without content.html
 * @var array{layout: string, background: string, color: string, button_background: string, button_color: string, font: string, buttons: string, texts: array<string, array{title: string, text: string}>} $design
 * @var list<string> $low the colour pairs under 4.5:1
 * @var string $themeCss the theme's stylesheet, or ''
 * @var array<string, \Dotify\Lumos\Translator> $languages the site's languages, the main one first
 * @var list<array{family: string, faces: list<array{style: string, weight: string, range: string, src: string}>}> $fonts
 * @var array<string, string> $errors
 * @var list<array{id: int, title: string}> $pages
 * @var int $version
 * @var array{all: int, some: int, none: int} $totals
 * @var list<array{visitor: string, version: int, statistics: bool, marketing: bool, created_at: string}> $recent
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Cookies')]);
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$error = fn (string $key): string => $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']);
$input = fn (string $key, string $label, string $placeholder): string => '<div class="field">'
    . '<label class="field__label" for="' . $key . '">' . $this->e($label) . '</label>'
    . '<input class="input" id="' . $key . '" name="' . $key . '" value="' . $this->e($values[$key]) . '" placeholder="'
    . $this->e($placeholder) . '" autocomplete="off" spellcheck="false"' . $invalid($key) . '>' . $error($key) . '</div>';
/** @param array<string, string> $options */
$select = function (string $key, string $label, array $options) use ($design, $invalid, $error): string {
    $html = '';
    foreach ($options as $value => $name) {
        $html .= '<option value="' . $this->e((string) $value) . '"' . ((string) $value === $design[$key] ? ' selected' : '') . '>' . $this->e($name) . '</option>';
    }

    return '<div class="field"><label class="field__label" for="' . $key . '">' . $this->e($label) . '</label><select class="select" id="' . $key
        . '" name="' . $key . '" data-field="' . $key . '"' . $invalid($key) . '>' . $html . '</select>' . $error($key) . '</div>';
};
$color = fn (string $key, string $label): string => '<div class="field consent-builder__color"><input class="brand__color" type="color" id="' . $key
    . '" name="' . $key . '" value="' . $this->e($design[$key]) . '" data-field="' . $key . '"' . $invalid($key) . '><label class="field__label" for="'
    . $key . '">' . $this->e($label) . '</label>' . $error($key) . '</div>';
$yes = fn (bool $allowed): string => $allowed ? $this->t('Yes') : $this->t('No');
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Cookies') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <form class="stack" method="post" action="<?= $this->url('/admin/cookies') ?>">
        <?= $this->insert('partials/csrf') ?>
        <section class="card">
            <div class="card__body form">
                <h2 class="card__title"><?= $this->t('Outside tools') ?></h2>
                <div class="grid grid--2">
                    <?= $input('ga4', $this->t('Google Analytics 4'), 'G-ABC123XYZ') ?>
                    <?= $input('gtm', $this->t('Google Tag Manager'), 'GTM-ABC1234') ?>
                    <?= $input('matomo_url', $this->t('Matomo address'), 'https://matomo.example.com/') ?>
                    <?= $input('matomo_site', $this->t('Matomo site number'), '1') ?>
                    <?= $input('pixel', $this->t('Meta Pixel'), '123456789012345') ?>
                </div>
            </div>
        </section>
        <?php if ($code !== null) : ?>
        <section class="card">
            <div class="card__body form">
                <h2 class="card__title"><?= $this->t('Your own code') ?></h2>
                <?= $error('code') ?>
                <?php foreach ($code as $i => $row) : ?>
                <?php $id = static fn (string $field): string => 'code_' . $i . '_' . $field; ?>
                <div class="form consent-code">
                    <div class="grid grid--2">
                        <div class="field">
                            <label class="field__label" for="<?= $id('name') ?>"><?= $this->t('Tool') ?></label>
                            <input class="input" id="<?= $id('name') ?>" name="code[<?= $i ?>][name]" maxlength="60" value="<?= $this->e($row['name']) ?>"
                                placeholder="Hotjar" autocomplete="off"<?= $invalid($id('name')) ?>>
                            <?= $error($id('name')) ?>
                        </div>
                        <div class="field">
                            <label class="field__label" for="<?= $id('category') ?>"><?= $this->t('Category') ?></label>
                            <select class="select" id="<?= $id('category') ?>" name="code[<?= $i ?>][category]">
                                <?php foreach (['statistics' => $this->t('Statistics'), 'marketing' => $this->t('Marketing')] as $value => $label) : ?>
                                <option value="<?= $value ?>"<?= $row['category'] === $value ? ' selected' : '' ?>><?= $label ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="field">
                        <label class="field__label" for="<?= $id('code') ?>"><?= $this->t('Code') ?></label>
                        <textarea class="input mono" id="<?= $id('code') ?>" name="code[<?= $i ?>][code]" rows="6" spellcheck="false"
                            placeholder="&lt;script&gt;…&lt;/script&gt;"<?= $invalid($id('code')) ?>><?= $this->e($row['code']) ?></textarea>
                        <?= $error($id('code')) ?>
                    </div>
                    <div class="field">
                        <label class="field__label" for="<?= $id('addresses') ?>" title="<?= $this->t('Left empty, the addresses in the code') ?>"><?= $this->t('Addresses it may use') ?></label>
                        <textarea class="input mono" id="<?= $id('addresses') ?>" name="code[<?= $i ?>][addresses]" rows="2" spellcheck="false"
                            placeholder="https://*.example.com"<?= $invalid($id('addresses')) ?>><?= $this->e($row['addresses']) ?></textarea>
                        <?= $error($id('addresses')) ?>
                    </div>
                    <?php if ($row['code'] !== '') : ?>
                    <label class="check">
                        <input type="checkbox" name="code[<?= $i ?>][remove]" value="1"<?= $row['remove'] === '1' ? ' checked' : '' ?>>
                        <span><?= $this->t('Remove') ?></span>
                    </label>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <div class="cluster">
                    <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
                </div>
            </div>
        </section>
        <?php endif; ?>
        <section class="card">
            <div class="card__body form" data-consent-builder data-css="<?= $this->asset('assets/consent.css') ?>"
                data-theme="<?= $themeCss === '' ? '' : $this->asset($themeCss) ?>"
                data-fonts="<?= $this->e((string) json_encode(['stacks' => \Dotify\Lumos\Consent::FONTS, 'families' => $fonts], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>">
                <div class="cluster cluster--between">
                    <h2 class="card__title"><?= $this->t('Banner') ?></h2>
                    <?php if (count($languages) > 1) : ?>
                    <div class="consent-builder__switch" role="group" aria-label="<?= $this->t('Language') ?>">
                        <?php foreach (array_keys($languages) as $i => $code) : ?>
                        <button class="button button--secondary button--small" type="button" data-language="<?= $this->e($code) ?>"
                            aria-pressed="<?= $i === 0 ? 'true' : 'false' ?>"><?= $this->e(strtoupper($code)) ?></button>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="consent-builder">
                    <div class="form">
                        <?php foreach (array_keys($languages) as $i => $code) : ?>
                        <?php $badge = count($languages) > 1 ? ' <span class="badge badge--neutral">' . $this->e(strtoupper($code)) . '</span>' : ''; ?>
                        <div class="form" data-words="<?= $this->e($code) ?>"<?= $i === 0 ? '' : ' hidden' ?> lang="<?= $this->e($code) ?>">
                            <div class="field">
                                <label class="field__label" for="title-<?= $this->e($code) ?>"><?= $this->t('Title') ?><?= $badge ?></label>
                                <input class="input" id="title-<?= $this->e($code) ?>" name="title[<?= $this->e($code) ?>]" maxlength="120"
                                    value="<?= $this->e($design['texts'][$code]['title'] ?? '') ?>" placeholder="<?= $this->e($languages[$code]->t('Cookies')) ?>"
                                    data-field="title"<?= $invalid('title-' . $code) ?>>
                                <?= $error('title-' . $code) ?>
                            </div>
                            <div class="field">
                                <label class="field__label" for="text-<?= $this->e($code) ?>"><?= $this->t('Text') ?><?= $badge ?></label>
                                <textarea class="textarea" id="text-<?= $this->e($code) ?>" name="text[<?= $this->e($code) ?>]" rows="3" maxlength="600"
                                    placeholder="<?= $this->e($languages[$code]->t('We would like to use cookies to see how the site is used and to measure our ads. You decide.')) ?>"
                                    data-field="text"<?= $invalid('text-' . $code) ?>><?= $this->e($design['texts'][$code]['text'] ?? '') ?></textarea>
                                <?= $error('text-' . $code) ?>
                            </div>
                        </div>
                        <?php endforeach; ?>
                        <div class="field">
                            <label class="field__label" for="page"><?= $this->t('Privacy policy') ?></label>
                            <select class="select" id="page" name="page" data-field="page"<?= $invalid('page') ?>>
                                <option value="0"><?= $this->t('None') ?></option>
                                <?php foreach ($pages as $page) : ?>
                                <option value="<?= $page['id'] ?>"<?= $values['page'] === (string) $page['id'] ? ' selected' : '' ?>><?= $this->e($page['title']) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?= $error('page') ?>
                        </div>
                        <div class="grid grid--2">
                            <?= $select('layout', $this->t('Layout'), [
                                'bar' => $this->t('Bar'), 'box' => $this->t('Box'), 'corner' => $this->t('Corner'), 'center' => $this->t('Centred'),
                            ]) ?>
                            <?= $select('buttons', $this->t('Button style'), [
                                'rounded' => $this->t('Rounded'), 'pill' => $this->t('Pill'), 'square' => $this->t('Square'), 'outline' => $this->t('Outline'),
                            ]) ?>
                        </div>
                        <?= $select('font', $this->t('Font'), ['' => $this->t('Theme font'), 'system-ui' => $this->t('System font'), 'Georgia' => 'Georgia']
                            + array_combine(array_column($fonts, 'family'), array_column($fonts, 'family'))) ?>
                        <div class="grid grid--2">
                            <?= $color('background', $this->t('Background')) ?>
                            <?= $color('color', $this->t('Text colour')) ?>
                            <?= $color('button_background', $this->t('Buttons')) ?>
                            <?= $color('button_color', $this->t('Button text')) ?>
                        </div>
                        <div class="alert alert--warning" role="status" data-low="text"<?= in_array('text', $low, true) ? '' : ' hidden' ?>>
                            <?= $this->icon('exclamation-triangle') ?><div><p class="alert__text"><?= $this->t('Text contrast is below 4.5:1.') ?></p></div>
                        </div>
                        <div class="alert alert--warning" role="status" data-low="buttons"<?= in_array('buttons', $low, true) ? '' : ' hidden' ?>>
                            <?= $this->icon('exclamation-triangle') ?><div><p class="alert__text"><?= $this->t('Button contrast is below 4.5:1.') ?></p></div>
                        </div>
                        <input type="hidden" name="button" value="">
                        <label class="check" title="<?= $this->t('Or link to #cookie-settings from a menu') ?>">
                            <input class="switch" type="checkbox" name="button" value="1"<?= $values['button'] === '1' ? ' checked' : '' ?>>
                            <span><?= $this->t('Button to change the choice') ?></span>
                        </label>
                        <div class="cluster">
                            <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
                        </div>
                    </div>
                    <div class="consent-builder__preview">
                        <div class="consent-builder__switch" role="group" aria-label="<?= $this->t('Width') ?>">
                            <button class="button button--secondary button--icon button--small" type="button" data-width="desktop" aria-pressed="true"
                                title="<?= $this->t('Desktop') ?>" aria-label="<?= $this->t('Desktop') ?>"><?= $this->icon('computer-desktop', 'icon icon--sm') ?></button>
                            <button class="button button--secondary button--icon button--small" type="button" data-width="phone" aria-pressed="false"
                                title="<?= $this->t('Phone') ?>" aria-label="<?= $this->t('Phone') ?>"><?= $this->icon('device-phone-mobile', 'icon icon--sm') ?></button>
                        </div>
                        <div class="consent-builder__stage">
                            <iframe class="consent-builder__frame" title="<?= $this->t('Preview') ?>" tabindex="-1" data-preview></iframe>
                        </div>
                        <?php foreach ($languages as $code => $translator) : ?>
                        <template data-banner="<?= $this->e($code) ?>"><?= $this->insert('partials/consent', [
                            'design' => $design, 't' => $translator, 'policy' => '#', 'button' => false,
                        ]) ?></template>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </section>
    </form>

    <section class="card">
        <div class="card__body stack">
            <h2 class="card__title"><?= $this->t('Consent in the last 30 days') ?></h2>
            <div class="grid grid--3">
                <div class="stat"><span class="stat__label"><?= $this->t('Accepted all') ?></span><span class="stat__value"><?= $totals['all'] ?></span></div>
                <div class="stat"><span class="stat__label"><?= $this->t('Chose some') ?></span><span class="stat__value"><?= $totals['some'] ?></span></div>
                <div class="stat"><span class="stat__label"><?= $this->t('Rejected all') ?></span><span class="stat__value"><?= $totals['none'] ?></span></div>
            </div>
            <?php if ($recent !== []) : ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr>
                        <th scope="col"><?= $this->t('When') ?></th>
                        <th scope="col"><?= $this->t('Visitor') ?></th>
                        <th scope="col"><?= $this->t('Statistics') ?></th>
                        <th scope="col"><?= $this->t('Marketing') ?></th>
                        <th scope="col" class="table__num"><?= $this->t('Version') ?></th>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($recent as $row) : ?>
                        <tr>
                            <td><?= $this->date($row['created_at'], 'j.m.Y H:i') ?></td>
                            <td class="mono"><?= $this->e($row['visitor']) ?></td>
                            <td><?= $yes($row['statistics']) ?></td>
                            <td><?= $yes($row['marketing']) ?></td>
                            <td class="table__num"><?= $row['version'] ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <form class="cluster" method="post" action="<?= $this->url('/admin/cookies/again') ?>">
                <?= $this->insert('partials/csrf') ?>
                <button class="button" type="submit" title="<?= $this->t('Question version %d', $version) ?>">
                    <?= $this->icon('arrow-path', 'icon icon--sm') ?> <?= $this->t('Ask everyone again') ?>
                </button>
            </form>
        </div>
    </section>
</div>
<script src="<?= $this->asset('assets/consent-builder.js') ?>" defer></script>
