<?php

declare(strict_types=1);

/**
 * Headers, footers and popups built in the editor: the list and a new one, or one part, where it shows and, for a
 * popup, when it opens.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{id: int, part: string, title: string, status: string, locale: string, conditions: list<string>}> $parts
 * @var \Dotify\Lumos\Content\Entry|null $entry the part being edited
 * @var array{part: string, conditions: list<string>, settings: array{trigger: string, delay: int, times: int, width: int, place: string, full: bool, backdrop: bool, close: bool}}|null $part
 * @var array<string, string> $targets where a part can show => its name
 * @var array<string, string> $errors already translated
 * @var array<string, mixed> $old
 * @var bool $canEdit
 * @var bool $live
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $entry?->title ?? $t->t('Theme parts')]);
$names = ['header' => $t->t('Header'), 'footer' => $t->t('Footer'), 'popup' => $t->t('Popup'), 'section' => $t->t('Synced section')];
$where = static function (array $rules) use ($targets, $t): string {
    $shown = [];
    foreach ($rules as $rule) {
        [$mode, $target] = explode('/', $rule, 2);
        $name = $targets[$target] ?? $target;
        $shown[] = $mode === 'exclude' ? $t->t('not: %s', $name) : $name;
    }

    return $shown === [] ? $t->t('Nowhere') : implode(', ', $shown);
};
?>
<header class="page__header">
    <div>
        <?php if ($entry !== null) : ?>
        <p class="text-sm"><a href="<?= $this->url('/admin/theme-parts') ?>"><?= $this->icon('arrow-left', 'icon icon--sm') ?> <?= $this->t('Theme parts') ?></a></p>
        <?php endif; ?>
        <h1 class="page__title"><?= $entry === null ? $this->t('Theme parts') : $this->e($entry->title) ?></h1>
    </div>
</header>
<div class="page__body stack">
    <?php if (isset($errors['conditions']) || isset($errors['title'])) : ?>
    <div class="alert alert--danger" role="alert"><?= $this->icon('x-circle') ?><div><p class="alert__text"><?= $this->e($errors['conditions'] ?? $errors['title']) ?></p></div></div>
    <?php endif; ?>

    <?php if ($entry === null) : ?>
    <?php if ($parts !== []) : ?>
    <div class="table-wrap">
        <table class="table">
            <tbody>
                <?php foreach ($parts as $item) : ?>
                <tr>
                    <td><a class="table__primary" href="<?= $this->url('/admin/theme-parts/' . $item['id']) ?>"><?= $this->e($item['title']) ?></a></td>
                    <td><span class="badge badge--neutral"><?= $this->e($names[$item['part']] ?? $item['part']) ?></span></td>
                    <td><span class="badge <?= $item['status'] === 'published' ? 'badge--success' : 'badge--neutral' ?>">
                        <?= $item['status'] === 'published' ? $this->t('Published') : $this->t('Draft') ?></span></td>
                    <td class="text-sm"><?= $item['part'] === 'section' ? '' : $this->e($where($item['conditions'])) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/theme-parts') ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="cluster">
                <label class="visually-hidden" for="part-title"><?= $this->t('Title') ?></label>
                <input class="input" id="part-title" name="title" required maxlength="300" placeholder="<?= $this->t('Title') ?>"
                    value="<?= $this->e(is_string($old['title'] ?? null) ? $old['title'] : '') ?>">
                <label class="visually-hidden" for="part-kind"><?= $this->t('Part') ?></label>
                <select class="select" id="part-kind" name="part">
                    <?php foreach ($names as $value => $name) : ?>
                    <option value="<?= $value ?>"><?= $this->e($name) ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="button button--primary" type="submit"><?= $this->icon('plus') ?> <?= $this->t('Create') ?></button>
            </div>
        </form>
    </section>

    <?php else : ?>
    <section class="card">
        <div class="card__body stack">
            <div class="cluster">
                <span class="badge badge--neutral"><?= $this->e($names[$part['part'] ?? ''] ?? '') ?></span>
                <span class="badge <?= $live ? 'badge--success' : 'badge--neutral' ?>"><?= $live ? $this->t('Published') : $this->t('Draft') ?></span>
                <?php if ($canEdit) : ?>
                <a class="button button--secondary button--small" href="<?= $this->url('/admin/pages/' . $entry->id) ?>"
                    title="<?= $this->t('Build it and publish it in the editor') ?>"><?= $this->icon('pencil') ?> <?= $this->t('Open in the editor') ?></a>
                <?php endif; ?>
            </div>
            <?php if (($part['part'] ?? '') !== 'section') : ?>
            <form class="form" method="post" action="<?= $this->url('/admin/theme-parts/' . $entry->id) ?>">
                <?= $this->insert('partials/csrf') ?>
                <p class="field__label"><?= $this->t('Where it shows') ?></p>
                <?php foreach ([...($part['conditions'] ?? []), '', ''] as $rule) : ?>
                <?php [$mode, $target] = $rule === '' ? ['include', ''] : explode('/', $rule, 2); ?>
                <div class="cluster">
                    <select class="select" name="mode[]" aria-label="<?= $this->t('Show or hide') ?>">
                        <option value="include"<?= $mode === 'include' ? ' selected' : '' ?>><?= $this->t('Show on') ?></option>
                        <option value="exclude"<?= $mode === 'exclude' ? ' selected' : '' ?>><?= $this->t('Hide on') ?></option>
                    </select>
                    <select class="select" name="target[]" aria-label="<?= $this->t('Where') ?>">
                        <option value=""></option>
                        <?php foreach ($targets as $value => $name) : ?>
                        <option value="<?= $this->e($value) ?>"<?= $value === $target ? ' selected' : '' ?>><?= $this->e($name) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endforeach; ?>
                <?php if (($part['part'] ?? '') === 'popup') : ?>
                <?php $settings = $part['settings']; ?>
                <div class="field">
                    <label class="field__label" for="popup-link"><?= $this->t('Link that opens it') ?></label>
                    <input class="input" id="popup-link" value="#popup-<?= $entry->id ?>" readonly>
                </div>
                <div class="field">
                    <label class="field__label" for="popup-trigger"><?= $this->t('Opens') ?></label>
                    <select class="select" id="popup-trigger" name="trigger">
                        <option value="link"<?= $settings['trigger'] === 'link' ? ' selected' : '' ?>><?= $this->t('Only from its link') ?></option>
                        <option value="load"<?= $settings['trigger'] === 'load' ? ' selected' : '' ?>><?= $this->t('When the page loads') ?></option>
                    </select>
                </div>
                <div class="field">
                    <label class="field__label" for="popup-delay"><?= $this->t('After seconds') ?></label>
                    <input class="input" id="popup-delay" name="delay" type="number" min="0" max="600" value="<?= $settings['delay'] ?>">
                </div>
                <div class="field">
                    <label class="field__label" for="popup-times"><?= $this->t('Times per visitor') ?></label>
                    <input class="input" id="popup-times" name="times" type="number" min="0" max="100" value="<?= $settings['times'] ?>"
                        title="<?= $this->t('0 opens it on every visit') ?>">
                </div>
                <div class="field">
                    <label class="field__label" for="popup-width"><?= $this->t('Width in pixels') ?></label>
                    <input class="input" id="popup-width" name="width" type="number" min="200" max="1600" value="<?= $settings['width'] ?>">
                </div>
                <div class="field">
                    <label class="field__label" for="popup-place"><?= $this->t('Position') ?></label>
                    <select class="select" id="popup-place" name="place">
                        <?php foreach (['top' => $this->t('Top'), 'middle' => $this->t('Middle'), 'bottom' => $this->t('Bottom')] as $value => $name) : ?>
                        <option value="<?= $value ?>"<?= $settings['place'] === $value ? ' selected' : '' ?>><?= $name ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <label class="check">
                    <input class="switch" type="checkbox" name="full" value="1"<?= $settings['full'] ? ' checked' : '' ?>>
                    <?= $this->t('Full width') ?>
                </label>
                <label class="check" title="<?= $this->t('Without it the page stays in use while the popup is open') ?>">
                    <input class="switch" type="checkbox" name="backdrop" value="1"<?= $settings['backdrop'] ? ' checked' : '' ?>>
                    <?= $this->t('Dim the page') ?>
                </label>
                <label class="check">
                    <input class="switch" type="checkbox" name="close" value="1"<?= $settings['close'] ? ' checked' : '' ?>>
                    <?= $this->t('Close button') ?>
                </label>
                <?php endif; ?>
                <div class="form-actions">
                    <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </section>
    <form method="post" action="<?= $this->url('/admin/theme-parts/' . $entry->id . '/delete') ?>" data-confirm="<?= $this->t('Delete %s? This cannot be undone.', $entry->title) ?>">
        <?= $this->insert('partials/csrf') ?>
        <button class="button button--ghost button--small" type="submit"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $this->t('Delete') ?></button>
    </form>
    <?php endif; ?>
</div>
