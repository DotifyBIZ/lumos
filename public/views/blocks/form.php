<?php

declare(strict_types=1);

/**
 * A form (Forms): its fields, a field people never see that stays empty in their messages, and a token that says
 * where and when it was drawn (SiteController::form). Without a page to send to, as in the editor, it sends nowhere.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{name: string, fields: list<array{id: string, type: string, label: string, placeholder: string, required: bool,
 *            options: list<string>, width: int}>, button: string, success: string, email: string, subject: string,
 *            labels: bool, redirect: string} $block cleaned when saved
 * @var string $id the block's id, checked when saved
 */
$sign = $this->get('formSign');
$token = $sign instanceof \Closure ? (string) $sign($id) : null;
$result = $this->get('formResult');
$said = is_array($result) && ($result['block'] ?? null) === $id ? (string) ($result['result'] ?? '') : null;
$label = $block['labels'] ? 'l-form__label' : 'l-form__label l-form__label--hidden';
?>
<form class="l-form__form" id="form-<?= $id ?>" method="post"<?= $token === null ? '' : ' action="' . $this->url('/forms') . '"' ?>>
    <?php if ($said === 'sent') : ?>
    <p class="l-form__message" role="status"><?= $this->e($block['success'] !== '' ? $block['success'] : $this->translator()->t('Thank you. Your message is sent.')) ?></p>
    <?php elseif ($said !== null) : ?>
    <p class="l-form__message" role="alert"><?= match ($said) {
        'expired' => $this->t('The form was open too long, or sent too soon. Send it again.'),
        'busy' => $this->t('Too many messages were sent from here. Try again in a few minutes.'),
        default => $this->t('Check the fields and send it again.'),
    } ?></p>
    <?php endif; ?>
    <?php if ($token !== null) : ?>
    <input type="hidden" name="token" value="<?= $this->e($token) ?>">
    <?php endif; ?>
    <p class="l-form__trap" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></p>
    <?php foreach ($block['fields'] as $field) :
        $name = 'f[' . $field['id'] . ']';
        $for = 'form-' . $id . '-' . $field['id'];
        $required = $field['required'] ? ' required' : '';
        $text = $this->e($field['label']) . ($field['required'] && $block['labels'] && ($block['mark'] ?? true) ? ' *' : '');
        $placeholder = $field['placeholder'] === '' ? '' : ' placeholder="' . $this->e($field['placeholder']) . '"';
        ?>
    <div class="l-form__field l-form__field--<?= $field['width'] ?>">
        <?php if ($field['type'] === 'acceptance') : ?>
        <label class="l-form__check"><input type="checkbox" name="<?= $name ?>" value="1"<?= $required ?>> <span><?= $this->e($field['label']) ?></span></label>
        <?php elseif ($field['type'] === 'radio' || $field['type'] === 'checkbox') : ?>
        <fieldset class="l-form__group">
            <legend class="<?= $label ?>"><?= $text ?></legend>
            <?php foreach ($field['options'] as $option) : ?>
            <label class="l-form__check"><input type="<?= $field['type'] ?>" name="<?= $name . ($field['type'] === 'checkbox' ? '[]' : '') ?>"
                value="<?= $this->e($option) ?>"<?= $field['type'] === 'radio' ? $required : '' ?>> <span><?= $this->e($option) ?></span></label>
            <?php endforeach; ?>
        </fieldset>
        <?php else : ?>
        <label class="<?= $label ?>" for="<?= $for ?>"><?= $text ?></label>
            <?php if ($field['type'] === 'textarea') : ?>
        <textarea class="l-form__input" id="<?= $for ?>" name="<?= $name ?>" rows="<?= (int) ($field['rows'] ?? 5) ?>" maxlength="5000"<?= $required . $placeholder ?>></textarea>
            <?php elseif ($field['type'] === 'select') : ?>
        <select class="l-form__input" id="<?= $for ?>" name="<?= $name ?>"<?= $required ?>>
            <option value=""><?= $this->e($field['placeholder']) ?></option>
                <?php foreach ($field['options'] as $option) : ?>
            <option><?= $this->e($option) ?></option>
                <?php endforeach; ?>
        </select>
            <?php else : ?>
        <input class="l-form__input" id="<?= $for ?>" name="<?= $name ?>" type="<?= $field['type'] ?>" maxlength="5000"<?= $required . $placeholder ?><?=
            ['email' => ' autocomplete="email"', 'tel' => ' autocomplete="tel"'][$field['type']] ?? '' ?>>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
    <div class="l-form__field">
        <button class="l-form__button" type="submit"><?= $this->e($block['button'] !== '' ? $block['button'] : $this->translator()->t('Send')) ?></button>
    </div>
</form>
