<?php

declare(strict_types=1);

/**
 * The content types added beside pages and posts, and the form for a new one or the one chosen.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{key: string, name: string, plural: string, base: string, public: bool}|null $type the one edited; null for a new one
 * @var list<array{key: string, plural: string, base: string, public: bool, count: int}> $builtIn posts and pages, whose fields are set here
 * @var list<array{key: string, name: string, plural: string, base: string, public: bool, count: int}> $types
 * @var array{name: string, plural: string, base: string, public: bool, fields: list<array<string, mixed>>} $values
 * @var array<string, string> $errors already translated
 */
$t = $this->translator();
$fixed = in_array($type['key'] ?? '', ['page', 'post'], true);
// What an entry field may point to: pages, posts and every content type.
$targets = ['page' => $t->t('Pages'), 'post' => $t->t('Posts')] + array_column($types, 'plural', 'key');
$this->layout('admin/layout', ['title' => $type === null ? $t->t('Content types') : $type['plural']]);
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$error = fn (string $key): string => $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']);
?>
<header class="page__header">
    <div>
        <?php if ($type !== null) : ?>
        <p class="text-sm"><a href="<?= $this->url('/admin/types') ?>"><?= $this->icon('arrow-left', 'icon icon--sm') ?> <?= $this->t('Content types') ?></a></p>
        <?php endif; ?>
        <h1 class="page__title"><?= $type === null ? $this->t('Content types') : $this->e($type['plural']) ?></h1>
    </div>
    <?php if ($type !== null) : ?>
    <div class="page__actions">
        <a class="button button--secondary" href="<?= $this->url(['post' => '/admin/posts', 'page' => '/admin/pages'][$type['key']] ?? '/admin/content/' . $type['key']) ?>"><?= $this->t('Entries') ?></a>
    </div>
    <?php endif; ?>
</header>
<div class="page__body stack">
    <?php if (isset($errors['form'])) : ?>
    <div class="alert alert--danger" role="alert"><?= $this->icon('x-circle') ?><div><p class="alert__text"><?= $this->e($errors['form']) ?></p></div></div>
    <?php endif; ?>
    <?php if ($type === null) : ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col"><?= $this->t('Content type') ?></th>
                    <th scope="col"><?= $this->t('Address') ?></th>
                    <th scope="col"><?= $this->t('Entries') ?></th>
                    <th scope="col"><?= $this->t('Status') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ([...$builtIn, ...$types] as $one) : ?>
                <tr>
                    <td><a class="table__primary" href="<?= $this->url('/admin/types/' . $one['key']) ?>"><?= $this->e($one['plural']) ?></a></td>
                    <td><?= $one['base'] === '' ? '' : '<code>/' . $this->e($one['base']) . '</code>' ?></td>
                    <td><a href="<?= $this->url(['post' => '/admin/posts', 'page' => '/admin/pages'][$one['key']] ?? '/admin/content/' . $one['key']) ?>"><?=
                        $one['count'] ?></a></td>
                    <td><span class="badge badge--<?= $one['public'] ? 'success' : 'neutral' ?>"><?= $one['public'] ? $this->t('Public') : $this->t('Internal') ?></span></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url($type === null ? '/admin/types' : '/admin/types/' . $type['key']) ?>">
            <?= $this->insert('partials/csrf') ?>
            <?php if ($type === null) : ?>
            <h2 class="card__title"><?= $this->t('New content type') ?></h2>
            <?php endif; ?>
            <?php if (!$fixed) : ?>
            <div class="grid grid--2">
                <div class="field">
                    <label class="field__label" for="name"><?= $this->t('Name of one') ?></label>
                    <input class="input" id="name" name="name" required maxlength="60" autocomplete="off" placeholder="<?= $this->t('Event') ?>"
                        value="<?= $this->e($values['name']) ?>"<?= $invalid('name') ?>>
                    <?= $error('name') ?>
                </div>
                <div class="field">
                    <label class="field__label" for="plural"><?= $this->t('Name of many') ?></label>
                    <input class="input" id="plural" name="plural" required maxlength="60" autocomplete="off" placeholder="<?= $this->t('Events') ?>"
                        value="<?= $this->e($values['plural']) ?>"<?= $invalid('plural') ?>>
                    <?= $error('plural') ?>
                </div>
            </div>
            <div class="field">
                <label class="field__label" for="base"><?= $this->t('Address') ?></label>
                <input class="input" id="base" name="base" maxlength="40" autocomplete="off" spellcheck="false"
                    title="<?= $this->t('Letters, digits and hyphens; empty: made from the name of many') ?>"
                    value="<?= $this->e($values['base']) ?>"<?= $invalid('base') ?>>
                <?= $error('base') ?>
            </div>
            <input type="hidden" name="public" value="">
            <label class="check" title="<?= $this->t('Its entries have pages on the site') ?>">
                <input class="switch" type="checkbox" name="public" value="1"<?= $values['public'] ? ' checked' : '' ?>>
                <span><?= $this->t('Public') ?></span>
            </label>
            <?php endif; ?>
            <p class="field__label" id="fields-label"><?= $this->t('Fields') ?></p>
            <?= $error('fields') ?>
            <div class="table-wrap">
                <table class="table" aria-labelledby="fields-label">
                    <thead>
                        <tr>
                            <th scope="col"><?= $this->t('Label') ?></th>
                            <th scope="col"><?= $this->t('Holds') ?></th>
                            <th scope="col"><?= $this->t('Choices') ?></th>
                            <th scope="col"><?= $this->t('Required') ?></th>
                            <th scope="col" title="<?= $this->t('Inside the group or repeater above') ?>"><?= $this->t('In a group') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ([...$values['fields'], [], []] as $index => $field) : ?>
                        <?php $name = static fn (string $key): string => 'fields[' . $index . '][' . $key . ']'; ?>
                        <tr>
                            <td>
                                <input type="hidden" name="<?= $name('key') ?>" value="<?= $this->e((string) ($field['key'] ?? '')) ?>">
                                <input class="input" name="<?= $name('label') ?>" maxlength="60" autocomplete="off" aria-label="<?= $this->t('Label') ?>"
                                    value="<?= $this->e((string) ($field['label'] ?? '')) ?>">
                            </td>
                            <td>
                                <select class="select" name="<?= $name('kind') ?>" aria-label="<?= $this->t('Holds') ?>">
                                    <?php foreach ([
                                        'text' => $t->t('Text'), 'number' => $t->t('Number'), 'choice' => $t->t('Choice'), 'date' => $t->t('Date'),
                                        'link' => $t->t('Link'), 'bool' => $t->t('Yes or no'), 'image' => $t->t('Image'), 'file' => $t->t('File'),
                                        'group' => $t->t('Group'), 'repeater' => $t->t('Repeater'),
                                    ] as $kind => $text) : ?>
                                    <option value="<?= $kind ?>"<?= ($field['kind'] ?? 'text') === $kind ? ' selected' : '' ?>><?= $this->e($text) ?></option>
                                    <?php endforeach; ?>
                                    <optgroup label="<?= $this->t('Entry') ?>">
                                        <?php foreach ($targets as $target => $text) : ?>
                                        <option value="entry:<?= $this->e($target) ?>"<?= ($field['kind'] ?? '') === 'entry:' . $target ? ' selected' : '' ?>><?=
                                            $this->e($text) ?></option>
                                        <?php endforeach; ?>
                                    </optgroup>
                                </select>
                            </td>
                            <td><input class="input" name="<?= $name('options') ?>" autocomplete="off" aria-label="<?= $this->t('Choices') ?>"
                                title="<?= $this->t('For a choice: separated by commas') ?>" value="<?= $this->e((string) ($field['options'] ?? '')) ?>"></td>
                            <td><input class="checkbox" type="checkbox" name="<?= $name('required') ?>" value="1" aria-label="<?= $this->t('Required') ?>"<?=
                                ($field['required'] ?? '') === '1' ? ' checked' : '' ?>></td>
                            <td><input class="checkbox" type="checkbox" name="<?= $name('inside') ?>" value="1" aria-label="<?= $this->t('In a group') ?>"<?=
                                ($field['inside'] ?? '') === '1' ? ' checked' : '' ?>></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $type === null ? $this->t('Add') : $this->t('Save') ?></button>
            </div>
        </form>
    </section>
    <?php if ($type !== null && !$fixed) : ?>
    <form method="post" action="<?= $this->url('/admin/types/' . $type['key'] . '/delete') ?>"
        data-confirm="<?= $this->t('Delete “%s”? This cannot be undone.', $type['plural']) ?>">
        <?= $this->insert('partials/csrf') ?>
        <button class="button button--ghost button--small" type="submit"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $this->t('Delete the content type') ?></button>
    </form>
    <?php endif; ?>
</div>
