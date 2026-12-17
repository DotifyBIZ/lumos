<?php

declare(strict_types=1);

use Dotify\Lumos\Calculator\Calculators;

/**
 * A calculator in a page. It shows the total before anything is ticked; assets/calculator.js works it out again
 * as the visitor ticks and picks, from the formula and the values of the inputs.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{id: int, name: string, definition: array{fields: list<array{kind: string, name: string, label: string,
 *      choices: list<array{label: string, value: float, hint: string}>}>, formula: string, total: string,
 *      format: array{currency: string, after: bool, decimals: int, point: string, thousands: string}}} $calculator
 */
$definition = $calculator['definition'];
$id = 'calc-' . $calculator['id'];
// Addresses and links in a note are clickable; everything else in it is text.
$note = fn (string $text): string => (string) preg_replace_callback(
    '~\b[\w.+-]+@[\w-]+(?:\.[\w-]+)+\b|https?://[^\s<]+[^\s<.,;:!?)]~u',
    fn (array $match): string => '<a href="' . (str_contains($match[0], '@') && !str_starts_with($match[0], 'http') ? 'mailto:' : '') . $match[0] . '">'
        . $match[0] . '</a>',
    $this->e($text),
);
?>
<form class="calc" data-calc data-formula="<?= $this->e($definition['formula']) ?>"
    data-format="<?= $this->e(json_encode($definition['format'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>">
    <?php foreach ($definition['fields'] as $index => $field) : ?>
    <?php if ($field['kind'] === 'note') : ?>
    <p class="calc__note"><?= $note($field['label']) ?></p>
    <?php elseif ($field['kind'] === 'number') : ?>
    <p class="calc__field">
        <label class="calc__label" for="<?= $id . '-' . $index ?>"><?= $this->e($field['label']) ?></label>
        <input class="calc__number" id="<?= $id . '-' . $index ?>" type="number" inputmode="decimal" min="0" step="any" value="0"
            data-name="<?= $this->e($field['name']) ?>">
    </p>
    <?php else : ?>
    <fieldset class="calc__field">
        <legend class="calc__label"><?= $this->e($field['label']) ?></legend>
        <?php foreach ($field['choices'] as $at => $choice) : ?>
        <label class="calc__choice">
            <input type="<?= $field['kind'] === 'choice' ? 'radio' : 'checkbox' ?>" name="<?= $id . '-' . $index ?>" value="<?= $choice['value'] ?>"
                data-name="<?= $this->e($field['name']) ?>"<?= $field['kind'] === 'choice' && $at === 0 ? ' checked' : '' ?>>
            <span><?= $this->e($choice['label']) ?></span>
            <?php if ($choice['hint'] !== '') : ?><small class="calc__hint"><?= $this->e($choice['hint']) ?></small><?php endif; ?>
        </label>
        <?php endforeach; ?>
    </fieldset>
    <?php endif; ?>
    <?php endforeach; ?>
    <p class="calc__total">
        <span class="calc__total-label"><?= $this->e($definition['total']) ?></span>
        <output class="calc__sum" aria-live="polite"><?= $this->e(Calculators::money(Calculators::start($definition), $definition['format'])) ?></output>
    </p>
</form>
<link rel="stylesheet" href="<?= $this->asset('modules/calculator/assets/calculator.css') ?>">
<script src="<?= $this->asset('modules/calculator/assets/calculator.js') ?>" defer></script>
