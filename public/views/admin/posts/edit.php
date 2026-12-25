<?php

declare(strict_types=1);

/**
 * The article editor: the text on the left, the post's settings on the right.
 * assets/article.js runs the toolbar and the check-ins that show who else has
 * the post open.
 *
 * @var \Dotify\Lumos\View $this
 * @var \Dotify\Lumos\Content\Entry|null $entry null for a new post
 * @var string $base where the type's entries are listed: /admin/posts, or /admin/content/<key> for an added type
 * @var array{key: string, name: string, plural: string, base: string, public: bool}|null $kind the added type; null for posts
 * @var array{title: string, slug: string, excerpt: string, published_at: string, publish_at: string, unpublish_at: string, body: string,
 *            locale: string, category: string, tags: string,
 *            comments: bool, members_only: bool,
 *            seo: array{title?: string, description?: string, image?: int, noindex?: bool, keyword?: string}} $values
 * @var array{id: int, src: string}|null $seoImage the image for link previews
 * @var array<string, bool> $keyword the saved post's focus keyword checks, passed or not
 * @var list<array{id: int, taxonomy: string, name: string, slug: string}> $categories in the post's language
 * @var list<int> $chosen ids of the ticked categories
 * @var list<array{key: string, label: string, kind: string, options: list<string>, required: bool, parent: string}> $fields the type's own (Fields)
 * @var array<string, string> $fieldValues by input name
 * @var array<string, array{id: int, src: string, name: string}> $fieldFiles what each image or file input holds
 * @var array<string, array<int, string>> $fieldChoices the entries an entry field may point to, by content type
 * @var list<array{locale: string, chosen: int|null, choices: array<int, string>}> $translations its versions in the other languages
 * @var array{src: string, width: int|null, height: int|null, id: int}|null $image
 * @var string $updatedAt
 * @var array<string, mixed>|null $saved the stored post as this form shows it, so a later save can merge with one made meanwhile
 * @var array<string, string> $yours what this person had in fields that clashed with someone else's save
 * @var array{at: string, changed: bool, restored: bool, live: mixed}|null $copy their unsaved changes from before: offered back, or restored
 * @var list<string> $locales
 * @var array<string, string> $errors already translated
 * @var bool $canPublish
 * @var bool $commentsOn the site takes comments on posts: each post may still say no
 * @var bool $canDelete
 * @var bool $live
 * @var array{on: bool, at: string|null, by: string|null} $review a change waiting for review: when, by whom
 * @var bool $scheduled
 */
$t = $this->translator();
$new = $kind === null ? $t->t('New post') : $t->t('New entry');
$this->layout('admin/layout', ['title' => $entry === null ? $new : $entry->title]);
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$action = $entry === null ? $base : $base . '/' . $entry->id;
// A field's error and, where it clashed with someone else's save, what this person had there: the text as cleaned HTML, the rest as plain text.
$error = function (string $key) use ($errors, $yours): string {
    $html = $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']);
    if (!isset($yours[$key])) {
        return $html;
    }
    $value = $yours[$key] === '' ? '—' : ($key === 'body' ? $yours[$key] : $this->e($yours[$key]));

    return $html . '<details class="post-editor__yours"><summary>' . $this->t('Your version') . '</summary>'
        . '<div' . ($key === 'body' ? ' class="entry"' : '') . '>' . $value . '</div></details>';
};
?>
<header class="page__header">
    <div>
        <p class="text-sm"><a href="<?= $this->url($base) ?>"><?= $this->icon('arrow-left', 'icon icon--sm') ?> <?= $kind === null ? $this->t('Posts') : $this->e($kind['plural']) ?></a></p>
        <h1 class="page__title"><?= $entry === null ? $this->e($new) : ($kind === null ? $this->t('Edit post') : $this->t('Edit entry')) ?></h1>
    </div>
    <span class="badge badge--warning" data-post-editors hidden></span>
</header>
<?php if (isset($errors['form'])) : ?>
<div class="alert alert--danger" role="alert"><?= $this->icon('x-circle') ?><div><p class="alert__text"><?= $this->e($errors['form']) ?></p></div></div>
<?php endif; ?>
<?php if ($copy !== null && $copy['restored']) : ?>
<div class="alert alert--success" role="status"><?= $this->icon('check-circle') ?><div><p class="alert__text"><?= $this->t('Your unsaved changes are back. Save to keep them.') ?></p></div></div>
<?php elseif ($copy !== null) : ?>
<div class="alert alert--info" role="status">
    <?= $this->icon('clock') ?>
    <div class="stack stack--sm">
        <p class="alert__text"><?= $this->t('You have unsaved changes from %s.', $this->date($copy['at'], 'j F Y, H:i')) ?>
            <?= $copy['changed'] ? $this->t('Saved again since then: restoring merges your changes in.') : '' ?></p>
        <form class="cluster" method="post" action="<?= $this->url($action . '/draft') ?>">
            <?= $this->insert('partials/csrf') ?>
            <a class="button button--primary button--small" href="<?= $this->url($action, ['restore' => '1']) ?>"><?= $this->t('Restore') ?></a>
            <button class="button button--ghost button--small" type="submit" name="discard" value="1"><?= $this->t('Discard') ?></button>
        </form>
    </div>
</div>
<?php endif; ?>
<div class="alert alert--warning" role="status" data-post-warning hidden><?= $this->icon('users') ?><div><p class="alert__text"></p></div></div>
<form class="post-editor" method="post" action="<?= $this->url($action) ?>" data-post-form>
    <?= $this->insert('partials/csrf') ?>
    <input type="hidden" name="updated_at" value="<?= $this->e($updatedAt) ?>">
    <?php if ($saved !== null) : ?>
    <input type="hidden" name="base" value="<?= $this->e((string) json_encode($saved, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
    <?php endif; ?>
    <section class="card card__body post-editor__main">
        <input class="post-editor__title" name="title" required maxlength="300" autocomplete="off" placeholder="<?= $this->t('Title') ?>"
            aria-label="<?= $this->t('Title') ?>" value="<?= $this->e($values['title']) ?>"<?= $invalid('title') ?>>
        <?= $error('title') ?>
        <div class="post-editor__toolbar" role="toolbar" aria-label="<?= $this->t('Formatting') ?>">
            <?php foreach ([
                ['formatBlock', 'p', $t->t('Paragraph'), '¶'],
                ['formatBlock', 'h2', $t->t('Heading'), 'H2'],
                ['formatBlock', 'h3', $t->t('Subheading'), 'H3'],
                ['bold', '', $t->t('Bold'), 'B'],
                ['italic', '', $t->t('Italic'), 'I'],
                ['insertUnorderedList', '', $t->t('Bulleted list'), null],
                ['insertOrderedList', '', $t->t('Numbered list'), null],
                ['formatBlock', 'blockquote', $t->t('Quote'), '“'],
                ['createLink', '', $t->t('Link'), null],
                ['insertImage', '', $t->t('Image'), null],
                ['removeFormat', '', $t->t('Clear formatting'), null],
            ] as [$command, $argument, $label, $glyph]) : ?>
            <button class="button button--ghost button--small button--icon" type="button" data-command="<?= $command ?>" data-argument="<?= $argument ?>"
                aria-label="<?= $this->e($label) ?>" title="<?= $this->e($label) ?>">
                <?php if ($glyph !== null) : ?><span class="post-editor__glyph post-editor__glyph--<?= $command === 'italic' ? 'italic' : 'plain' ?>"><?= $glyph ?></span><?php else : ?>
                <?= $this->icon([
                    'insertUnorderedList' => 'list-bullet', 'insertOrderedList' => 'numbered-list', 'createLink' => 'link',
                    'insertImage' => 'photo', 'removeFormat' => 'x-mark',
                ][$command]) ?>
                <?php endif; ?>
            </button>
            <?php endforeach; ?>
        </div>
        <div class="post-editor__text entry" contenteditable="true" role="textbox" aria-multiline="true" aria-label="<?= $this->t('Text') ?>"
            data-post-text><?= $values['body'] ?></div>
        <input type="hidden" name="body" data-post-body>
        <div hidden data-post-image><?= $this->insert('partials/image-field', [
            'name' => 'text_image', 'label' => $t->t('Image'), 'image' => null, 'error' => '',
        ]) ?></div>
        <?= $error('body') ?>
    </section>
    <aside class="card card__body post-editor__side stack">
        <div class="cluster">
            <?php if ($review['at'] !== null) : ?>
            <span class="badge badge--warning"<?= $review['by'] === null ? '' : ' title="' . $this->t('Sent by %s', $review['by']) . '"' ?>>
                <?= $this->t('Awaiting review') ?></span>
            <?php endif; ?>
            <?php if ($entry === null || !$live) : ?>
            <span class="badge badge--neutral"><?= $this->t('Draft') ?></span>
            <?php elseif ($scheduled) : ?>
            <span class="badge badge--info"><?= $this->t('Scheduled') ?></span>
            <?php else : ?>
            <span class="badge badge--success"><?= $this->t('Published') ?></span>
            <?php endif; ?>
        </div>
        <div class="cluster post-editor__actions">
            <button class="button button--secondary" type="submit"><?= $this->t('Save') ?></button>
            <?php if ($canPublish && $review['at'] !== null) : ?>
            <?php $decide = $this->url($base . '/' . $entry->id . '/review'); ?>
            <button class="button button--secondary" type="submit" formaction="<?= $decide ?>" formnovalidate name="decision" value="reject">
                <?= $this->t('Reject') ?></button>
            <button class="button button--primary" type="submit" formaction="<?= $decide ?>" formnovalidate name="decision" value="approve">
                <?= $this->t('Approve') ?></button>
            <?php elseif ($canPublish) : ?>
            <button class="button button--primary" type="submit" name="status" value="<?= $live ? 'draft' : 'published' ?>">
                <?= $live ? $this->t('Unpublish') : $this->t('Publish') ?>
            </button>
            <?php elseif ($review['on'] && $entry !== null && !$live && $review['at'] === null) : ?>
            <button class="button button--primary" type="submit" name="status" value="published"><?= $this->t('Send for review') ?></button>
            <?php endif; ?>
        </div>
        <?php if ($entry === null && count($locales) > 1) : ?>
        <div class="field">
            <label class="field__label" for="locale"><?= $this->t('Language') ?></label>
            <select class="select" id="locale" name="locale">
                <?php foreach ($locales as $code) : ?>
                <option value="<?= $this->e($code) ?>"<?= $code === $values['locale'] ? ' selected' : '' ?>><?= $this->e(strtoupper($code)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <div class="field">
            <label class="field__label" for="published_at"><?= $this->t('Date') ?></label>
            <input class="input" id="published_at" name="published_at" type="datetime-local" value="<?= $this->e($values['published_at']) ?>"
                title="<?= $this->t('A later date publishes it then') ?>"<?= $invalid('published_at') ?>>
            <?= $error('published_at') ?>
        </div>
        <div class="field">
            <label class="field__label" for="publish_at"><?= $this->t('Publish on') ?></label>
            <input class="input" id="publish_at" name="publish_at" type="datetime-local" value="<?= $this->e($values['publish_at']) ?>"
                title="<?= $this->t('A draft goes live at this time') ?>"<?= $invalid('publish_at') ?>>
            <?= $error('publish_at') ?>
        </div>
        <div class="field">
            <label class="field__label" for="unpublish_at"><?= $this->t('Unpublish on') ?></label>
            <input class="input" id="unpublish_at" name="unpublish_at" type="datetime-local" value="<?= $this->e($values['unpublish_at']) ?>"
                title="<?= $this->t('A live entry goes back to draft at this time') ?>"<?= $invalid('unpublish_at') ?>>
            <?= $error('unpublish_at') ?>
        </div>
        <div class="field">
            <label class="field__label" for="slug"><?= $this->t('Address') ?></label>
            <input class="input" id="slug" name="slug" maxlength="190" autocomplete="off" spellcheck="false" value="<?= $this->e($values['slug']) ?>"
                title="<?= $this->t('Letters, digits and hyphens; empty: made from the title') ?>"<?= $invalid('slug') ?>>
            <?= $error('slug') ?>
        </div>
        <div class="field">
            <label class="field__label" for="excerpt"><?= $this->t('Summary') ?></label>
            <textarea class="input" id="excerpt" name="excerpt" rows="3" maxlength="1000"
                title="<?= $this->t('Shown in lists of posts') ?>"<?= $invalid('excerpt') ?>><?= $this->e($values['excerpt']) ?></textarea>
            <?= $error('excerpt') ?>
        </div>
        <?= $error('fields') ?>
        <?php
        // A group's fields, and each row of a repeater's, in a fieldset; a repeater has one empty row more, to add one.
        $labels = array_column($fields, 'label', 'key');
        $open = null;
        foreach (\Dotify\Lumos\Content\Fields::inputs($fields, $fieldValues) as $field) :
            $set = $field['in'] === '' ? null : $field['in'] . '.' . ($field['row'] ?? '');
            if ($set !== $open) {
                echo $open === null ? '' : '</fieldset>';
                echo $set === null ? '' : '<fieldset class="field post-editor__group"><legend class="field__label">'
                    . $this->e(($labels[$field['in']] ?? '') . ($field['row'] === null ? '' : ' ' . ($field['row'] + 1))) . '</legend>';
                $open = $set;
            }
            $id = 'field_' . $field['name'];
            $name = 'fields[' . $field['name'] . ']';
            $value = $fieldValues[$field['name']] ?? '';
            // A repeater's row is checked only when something is in it.
            $required = $field['required'] && $field['row'] === null ? ' required' : '';
            ?>
            <?php if (in_array($field['kind'], ['image', 'file'], true)) : ?>
        <?= $this->insert('partials/image-field', [
            'name' => $name, 'label' => $field['label'], 'image' => $fieldFiles[$field['name']] ?? null, 'any' => $field['kind'] === 'file',
            'error' => $error($id),
        ]) ?>
            <?php elseif ($field['kind'] === 'bool') : ?>
        <div class="field">
            <input type="hidden" name="<?= $this->e($name) ?>" value="">
            <label class="check"><input class="switch" type="checkbox" id="<?= $id ?>" name="<?= $this->e($name) ?>" value="1"<?=
                $value === '1' ? ' checked' : '' ?>> <span><?= $this->e($field['label']) ?></span></label>
            <?= $error($id) ?>
        </div>
            <?php else : ?>
        <div class="field">
            <label class="field__label" for="<?= $id ?>"><?= $this->e($field['label']) ?></label>
                <?php if ($field['kind'] === 'choice') : ?>
            <select class="select" id="<?= $id ?>" name="<?= $this->e($name) ?>"<?= $required ?><?= $invalid($id) ?>>
                <option value=""></option>
                    <?php foreach ($field['options'] as $option) : ?>
                <option<?= $option === $value ? ' selected' : '' ?>><?= $this->e($option) ?></option>
                    <?php endforeach; ?>
            </select>
                <?php elseif ($field['kind'] === 'entry') : ?>
            <select class="select" id="<?= $id ?>" name="<?= $this->e($name) ?>"<?= $required ?><?= $invalid($id) ?>>
                <option value=""></option>
                    <?php foreach ($fieldChoices[$field['options'][0]] ?? [] as $choice => $title) : ?>
                <option value="<?= $choice ?>"<?= (string) $choice === $value ? ' selected' : '' ?>><?= $this->e($title) ?></option>
                    <?php endforeach; ?>
            </select>
                <?php else : ?>
            <input class="input" id="<?= $id ?>" name="<?= $this->e($name) ?>" autocomplete="off"<?= $required ?><?= $invalid($id) ?>
                type="<?= ['number' => 'number', 'date' => 'date'][$field['kind']] ?? 'text' ?>"<?= $field['kind'] === 'number' ? ' step="any"' : '' ?>
                <?= $field['kind'] === 'link' ? ' spellcheck="false" placeholder="https://…"' : ' maxlength="1000"' ?> value="<?= $this->e($value) ?>">
                <?php endif; ?>
            <?= $error($id) ?>
        </div>
            <?php endif; ?>
        <?php endforeach; ?>
        <?= $open === null ? '' : '</fieldset>' ?>
        <?php if ($kind === null) : ?>
        <fieldset class="field post-editor__terms">
            <legend class="field__label"><?= $this->t('Categories') ?></legend>
            <?php foreach ($categories as $category) : ?>
            <label class="check"><input class="checkbox" type="checkbox" name="categories[]" value="<?= $category['id'] ?>"<?= in_array($category['id'], $chosen, true) ? ' checked' : '' ?>>
                <?= $this->e($category['name']) ?></label>
            <?php endforeach; ?>
            <input class="input" name="category" maxlength="100" autocomplete="off" placeholder="<?= $this->t('New category') ?>"
                aria-label="<?= $this->t('New category') ?>" value="<?= $this->e($values['category']) ?>"<?= $invalid('categories') ?>>
            <?= $error('categories') ?>
        </fieldset>
        <div class="field">
            <label class="field__label" for="tags"><?= $this->t('Tags') ?></label>
            <input class="input" id="tags" name="tags" autocomplete="off" value="<?= $this->e($values['tags']) ?>"
                title="<?= $this->t('Separated by commas') ?>"<?= $invalid('tags') ?>>
            <?= $error('tags') ?>
        </div>
        <?php endif; ?>
        <?php if ($translations !== []) : ?>
        <fieldset class="field post-editor__terms">
            <legend class="field__label"><?= $this->t('Translations') ?></legend>
            <?php foreach ($translations as $item) : ?>
            <div class="field">
                <label class="field__label" for="translation-<?= $item['locale'] ?>"><?= strtoupper($item['locale']) ?></label>
                <input type="hidden" name="translations_were[<?= $item['locale'] ?>]" value="<?= (int) $item['chosen'] ?>">
                <select class="select" id="translation-<?= $item['locale'] ?>" name="translations[<?= $item['locale'] ?>]">
                    <option value="0">—</option>
                    <?php foreach ($item['choices'] as $id => $title) : ?>
                    <option value="<?= $id ?>"<?= $id === $item['chosen'] ? ' selected' : '' ?>><?= $this->e($title) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endforeach; ?>
        </fieldset>
        <?php endif; ?>
        <?php if ($commentsOn) : ?>
        <input type="hidden" name="comments" value="">
        <label class="check">
            <input class="switch" type="checkbox" name="comments" value="1"<?= $values['comments'] ? ' checked' : '' ?>>
            <span><?= $this->t('Comments') ?></span>
        </label>
        <?php endif; ?>
        <input type="hidden" name="members_only" value="">
        <label class="check" title="<?= $this->t('Anyone else is asked to sign in') ?>">
            <input class="switch" type="checkbox" name="members_only" value="1"<?= $values['members_only'] ? ' checked' : '' ?>>
            <span><?= $this->t('Only for signed-in visitors') ?></span>
        </label>
        <div class="post-editor__image"><?= $this->insert('partials/image-field', [
            'name' => 'image_id', 'label' => $t->t('Main image'), 'image' => $image, 'error' => $error('image_id'),
        ]) ?></div>
        <fieldset class="field post-editor__group">
            <legend class="field__label"><?= $this->t('Search engines') ?></legend>
            <div class="field">
                <label class="field__label" for="seo-title"><?= $this->t('Search title') ?></label>
                <input class="input" id="seo-title" name="seo[title]" maxlength="190" value="<?= $this->e($values['seo']['title'] ?? '') ?>"
                    placeholder="<?= $this->e($values['title']) ?>"<?= $invalid('seo_title') ?>>
                <?= $error('seo_title') ?>
            </div>
            <div class="field">
                <label class="field__label" for="seo-description"><?= $this->t('Description') ?></label>
                <textarea class="input" id="seo-description" name="seo[description]" rows="3" maxlength="320"
                    placeholder="<?= $this->e($values['excerpt']) ?>"<?= $invalid('seo_description') ?>><?= $this->e($values['seo']['description'] ?? '') ?></textarea>
                <?= $error('seo_description') ?>
            </div>
            <div class="field">
                <label class="field__label" for="seo-keyword"><?= $this->t('Focus keyword') ?></label>
                <input class="input" id="seo-keyword" name="seo[keyword]" maxlength="100"
                    value="<?= $this->e($values['seo']['keyword'] ?? '') ?>"<?= $invalid('seo_keyword') ?>>
                <?= $error('seo_keyword') ?>
                <?php if ($keyword !== []) :
                    $checks = [
                        'title' => $t->t('In the search title'),
                        'description' => $t->t('In the description'),
                        'address' => $t->t('In the address'),
                        'intro' => $t->t('In the first paragraph'),
                        'headings' => $t->t('In a subheading'),
                        'density' => $t->t('Used often enough, not too often'),
                        'length' => $t->t('At least 300 words of text'),
                    ]; ?>
                <ul class="checks">
                    <?php foreach ($keyword as $check => $passed) : ?>
                    <li class="checks__item<?= $passed ? ' checks__item--passed' : '' ?>"><?= $this->icon($passed ? 'check-circle' : 'x-circle', 'icon icon--sm') ?>
                        <?= $this->e($checks[$check]) ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </div>
            <?= $this->insert('partials/image-field', [
                'name' => 'seo[image]', 'label' => $t->t('Image for link previews'), 'image' => $seoImage, 'error' => $error('seo_image'),
            ]) ?>
            <input type="hidden" name="seo[noindex]" value="">
            <label class="check">
                <input class="checkbox" type="checkbox" name="seo[noindex]" value="1"<?= ($values['seo']['noindex'] ?? false) ? ' checked' : '' ?>>
                <span><?= $this->t('Hide from search engines') ?></span>
            </label>
        </fieldset>
    </aside>
</form>
<?php if ($canDelete && $entry !== null) : ?>
<form method="post" action="<?= $this->url($base . '/' . $entry->id . '/delete') ?>" data-confirm="<?= $this->t('Delete “%s”? This cannot be undone.', $entry->title) ?>">
    <?= $this->insert('partials/csrf') ?>
    <button class="button button--ghost button--small" type="submit"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $kind === null ? $this->t('Delete the post') : $this->t('Delete the entry') ?></button>
</form>
<?php endif; ?>
<script type="application/json" id="post-config"><?= json_encode([
    'editing' => $entry === null ? null : $this->url($base . '/' . $entry->id . '/editing'),
    'live' => $entry === null ? null : $this->url($base . '/' . $entry->id . '/live'),
    'draft' => $entry === null ? null : $this->url($base . '/' . $entry->id . '/draft'),
    // An earlier copy of unsaved changes waiting for a choice, which is not written over; restored, the post it was made on.
    'offered' => $copy !== null && !$copy['restored'],
    'restored' => $copy !== null && $copy['restored'] ? $copy['live'] : null,
    'updatedAt' => $updatedAt,
    'base' => $this->basePath(),
    'sprite' => $this->asset('assets/icons.svg'),
    'strings' => [
        'editing' => $t->t('Editing: %s'),
        'alsoEditing' => $t->t('Also editing this post: %s. You see each other\'s changes as you make them.'),
        'stale' => $t->t('Someone else saved this post since it was opened here. Saving merges your changes with theirs.'),
        'linkPrompt' => $t->t('Link address'),
    ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
<script src="<?= $this->asset('assets/article.js') ?>" defer></script>
