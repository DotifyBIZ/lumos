<?php

declare(strict_types=1);

/**
 * A calculator's form: its fields, two empty rows to add more, the formula and how the total is written.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{id: int, name: string} $calculator
 * @var array<mixed> $values as the form sends them
 * @var array<string, string> $errors already translated
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $calculator['name']]);
$value = static fn (string $key): string => is_string($values[$key] ?? null) ? $values[$key] : '';
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$error = fn (string $key): string => $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']);
$fields = array_values(array_filter(is_array($values['fields'] ?? null) ? $values['fields'] : [], 'is_array'));
$kinds = ['checkboxes' => $t->t('Checkboxes'), 'choice' => $t->t('One choice'), 'number' => $t->t('Number'), 'note' => $t->t('Note')];
?>
<header class="page__header">
    <div>
        <p class="text-sm"><a href="<?= $this->url('/admin/calculators') ?>"><?= $this->icon('arrow-left', 'icon icon--sm') ?> <?= $this->t('Calculators') ?></a></p>
        <h1 class="page__title"><?= $this->e($calculator['name']) ?></h1>
    </div>
</header>
<div class="page__body stack">
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/calculators/' . $calculator['id']) ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="field">
                <label class="field__label" for="name"><?= $this->t('Calculator name') ?></label>
                <input class="input" id="name" name="name" required maxlength="80" autocomplete="off" value="<?= $this->e($value('name')) ?>"<?= $invalid('name') ?>>
                <?= $error('name') ?>
            </div>
            <p class="field__label" id="fields-label"><?= $this->t('Fields') ?></p>
            <?= $error('fields') ?>
            <div class="table-wrap">
                <table class="table" aria-labelledby="fields-label">
                    <thead>
                        <tr>
                            <th scope="col"><?= $this->t('Label') ?></th>
                            <th scope="col"><?= $this->t('Kind') ?></th>
                            <th scope="col" title="<?= $this->t('How the formula names it: small letters, digits and _') ?>"><?= $this->t('Name in the formula') ?></th>
                            <th scope="col" title="<?= $this->t('One a line: label = value, then | and a hint if any') ?>"><?= $this->t('Choices') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ([...$fields, [], []] as $index => $field) : ?>
                        <?php
                        $name = static fn (string $key): string => 'fields[' . $index . '][' . $key . ']';
                        $text = static fn (string $key): string => is_string($field[$key] ?? null) ? $field[$key] : '';
                        ?>
                        <tr>
                            <td>
                                <input class="input" name="<?= $name('label') ?>" maxlength="500" autocomplete="off" aria-label="<?= $this->t('Label') ?>"
                                    value="<?= $this->e($text('label')) ?>"<?= $invalid('fields.' . $index) ?>>
                                <?= $error('fields.' . $index) ?>
                            </td>
                            <td>
                                <select class="select" name="<?= $name('kind') ?>" aria-label="<?= $this->t('Kind') ?>">
                                    <?php foreach ($kinds as $kind => $label) : ?>
                                    <option value="<?= $kind ?>"<?= $text('kind') === $kind ? ' selected' : '' ?>><?= $this->e($label) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                            <td><input class="input" name="<?= $name('name') ?>" maxlength="32" autocomplete="off" spellcheck="false"
                                aria-label="<?= $this->t('Name in the formula') ?>" value="<?= $this->e($text('name')) ?>"></td>
                            <td><textarea class="textarea" name="<?= $name('choices') ?>" rows="3" aria-label="<?= $this->t('Choices') ?>"><?=
                                $this->e($text('choices')) ?></textarea></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="field">
                <label class="field__label" for="formula"><?= $this->t('Formula') ?></label>
                <input class="input" id="formula" name="formula" maxlength="500" autocomplete="off" spellcheck="false" placeholder="(basic + extra) * size"
                    value="<?= $this->e($value('formula')) ?>"<?= $invalid('formula') ?>>
                <?= $error('formula') ?>
            </div>
            <div class="grid grid--2">
                <div class="field">
                    <label class="field__label" for="total"><?= $this->t('Total label') ?></label>
                    <input class="input" id="total" name="total" maxlength="120" autocomplete="off" value="<?= $this->e($value('total')) ?>">
                </div>
                <div class="field">
                    <label class="field__label" for="currency"><?= $this->t('Currency') ?></label>
                    <input class="input" id="currency" name="currency" maxlength="10" autocomplete="off" value="<?= $this->e($value('currency')) ?>">
                </div>
                <div class="field">
                    <label class="field__label" for="decimals"><?= $this->t('Decimal places') ?></label>
                    <input class="input" id="decimals" name="decimals" type="number" min="0" max="4" value="<?= $this->e($value('decimals')) ?>">
                </div>
                <div class="field">
                    <label class="field__label" for="point"><?= $this->t('Decimal separator') ?></label>
                    <select class="select" id="point" name="point">
                        <?php foreach (['(,)' => ',', '(.)' => '.'] as $label => $point) : ?>
                        <option value="<?= $point ?>"<?= $value('point') === $point ? ' selected' : '' ?>><?= $label ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label class="field__label" for="thousands"><?= $this->t('Thousands separator') ?></label>
                    <select class="select" id="thousands" name="thousands">
                        <?php foreach (['' => $t->t('None'), ' ' => $t->t('Space'), '.' => '(.)', ',' => '(,)'] as $separator => $label) : ?>
                        <option value="<?= $this->e((string) $separator) ?>"<?= $value('thousands') === (string) $separator ? ' selected' : '' ?>><?=
                            $this->e($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <input type="hidden" name="after" value="">
            <label class="check">
                <input class="switch" type="checkbox" name="after" value="1"<?= $value('after') === '1' ? ' checked' : '' ?>>
                <span><?= $this->t('Currency after the number') ?></span>
            </label>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
            </div>
        </form>
    </section>
    <form method="post" action="<?= $this->url('/admin/calculators/' . $calculator['id'] . '/delete') ?>"
        data-confirm="<?= $this->t('Delete “%s”? This cannot be undone.', $calculator['name']) ?>">
        <?= $this->insert('partials/csrf') ?>
        <button class="button button--ghost button--small" type="submit"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $this->t('Delete the calculator') ?></button>
    </form>
</div>
