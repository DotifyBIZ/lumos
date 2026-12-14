<?php

declare(strict_types=1);

/**
 * The article editor: the text on the left, the post's settings on the right.
 * assets/article.js runs the toolbar, the image picker and the check-ins that
 * show who else has the post open.
 *
 * @var \Dotify\Lumos\View $this
 * @var \Dotify\Lumos\Content\Entry|null $entry null for a new post
 * @var array{title: string, slug: string, excerpt: string, published_at: string, body: string, locale: string, category: string, tags: string} $values
 * @var list<array{id: int, taxonomy: string, name: string, slug: string}> $categories in the post's language
 * @var list<int> $chosen ids of the ticked categories
 * @var array{src: string, width: int|null, height: int|null, id: int}|null $image
 * @var string $updatedAt
 * @var array<string, mixed>|null $base the stored post as this form shows it, so a later save can merge with one made meanwhile
 * @var array<string, string> $yours what this person had in fields that clashed with someone else's save
 * @var list<string> $locales
 * @var array<string, string> $errors already translated
 * @var bool $canPublish
 * @var bool $canDelete
 * @var bool $live
 * @var bool $scheduled
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $entry === null ? $t->t('New post') : $entry->title]);
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$action = $entry === null ? '/admin/posts' : '/admin/posts/' . $entry->id;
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
        <p class="text-sm"><a href="<?= $this->url('/admin/posts') ?>"><?= $this->icon('arrow-left', 'icon icon--sm') ?> <?= $this->t('Posts') ?></a></p>
        <h1 class="page__title"><?= $entry === null ? $this->t('New post') : $this->t('Edit post') ?></h1>
    </div>
    <span class="badge badge--warning" data-post-editors hidden></span>
</header>
<?php if (isset($errors['form'])) : ?>
<div class="alert alert--danger" role="alert"><?= $this->icon('x-circle') ?><div><p class="alert__text"><?= $this->e($errors['form']) ?></p></div></div>
<?php endif; ?>
<div class="alert alert--warning" role="status" data-post-warning hidden><?= $this->icon('users') ?><div><p class="alert__text"></p></div></div>
<form class="post-editor" method="post" action="<?= $this->url($action) ?>" data-post-form>
    <?= $this->insert('partials/csrf') ?>
    <input type="hidden" name="updated_at" value="<?= $this->e($updatedAt) ?>">
    <?php if ($base !== null) : ?>
    <input type="hidden" name="base" value="<?= $this->e((string) json_encode($base, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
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
                ['removeFormat', '', $t->t('Clear formatting'), null],
            ] as [$command, $argument, $label, $glyph]) : ?>
            <button class="button button--ghost button--small button--icon" type="button" data-command="<?= $command ?>" data-argument="<?= $argument ?>"
                aria-label="<?= $this->e($label) ?>" title="<?= $this->e($label) ?>">
                <?php if ($glyph !== null) : ?><span class="post-editor__glyph post-editor__glyph--<?= $command === 'italic' ? 'italic' : 'plain' ?>"><?= $glyph ?></span><?php else : ?>
                <?= $this->icon(['insertUnorderedList' => 'list-bullet', 'insertOrderedList' => 'numbered-list', 'createLink' => 'link', 'removeFormat' => 'x-mark'][$command]) ?>
                <?php endif; ?>
            </button>
            <?php endforeach; ?>
        </div>
        <div class="post-editor__text entry" contenteditable="true" role="textbox" aria-multiline="true" aria-label="<?= $this->t('Text') ?>"
            data-post-text><?= $values['body'] ?></div>
        <input type="hidden" name="body" data-post-body>
        <?= $error('body') ?>
    </section>
    <aside class="card card__body post-editor__side stack">
        <div class="cluster">
            <?php if ($entry === null || !$live) : ?>
            <span class="badge badge--neutral"><?= $this->t('Draft') ?></span>
            <?php elseif ($scheduled) : ?>
            <span class="badge badge--info"><?= $this->t('Scheduled') ?></span>
            <?php else : ?>
            <span class="badge badge--success"><?= $this->t('Published') ?></span>
            <?php endif; ?>
        </div>
        <div class="cluster">
            <button class="button button--secondary" type="submit"><?= $this->t('Save') ?></button>
            <?php if ($canPublish) : ?>
            <button class="button button--primary" type="submit" name="status" value="<?= $live ? 'draft' : 'published' ?>">
                <?= $live ? $this->t('Unpublish') : $this->t('Publish') ?>
            </button>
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
        <div class="field">
            <span class="field__label" id="image-label"><?= $this->t('Main image') ?></span>
            <input type="hidden" name="image_id" value="<?= $image['id'] ?? '' ?>" data-post-image>
            <img class="post-editor__image" alt="" data-post-preview<?= $image === null ? ' hidden' : ' src="' . $this->url($image['src']) . '"' ?>>
            <div class="cluster">
                <button class="button button--secondary button--small" type="button" aria-describedby="image-label" data-post-choose>
                    <?= $this->icon('photo', 'icon icon--sm') ?> <?= $this->t('Choose an image') ?>
                </button>
                <button class="button button--ghost button--small button--icon" type="button" aria-label="<?= $this->t('Remove the image') ?>"
                    title="<?= $this->t('Remove the image') ?>" data-post-unset<?= $image === null ? ' hidden' : '' ?>><?= $this->icon('x-mark') ?></button>
            </div>
            <?= $error('image_id') ?>
        </div>
    </aside>
</form>
<?php if ($canDelete && $entry !== null) : ?>
<form method="post" action="<?= $this->url('/admin/posts/' . $entry->id . '/delete') ?>" data-confirm="<?= $this->t('Delete the post “%s”? This cannot be undone.', $entry->title) ?>">
    <?= $this->insert('partials/csrf') ?>
    <button class="button button--ghost button--small" type="submit"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $this->t('Delete the post') ?></button>
</form>
<?php endif; ?>
<dialog class="dialog post-picker" data-post-picker aria-labelledby="picker-title">
    <div class="dialog__header">
        <h2 class="dialog__title" id="picker-title"><?= $this->t('Choose an image') ?></h2>
        <form method="dialog"><button class="button button--ghost button--icon" aria-label="<?= $this->t('Close') ?>"><?= $this->icon('x-mark') ?></button></form>
    </div>
    <input class="input" type="search" data-post-search placeholder="<?= $this->t('Search') ?>" aria-label="<?= $this->t('Search') ?>">
    <div class="media-grid post-picker__grid" data-post-grid></div>
    <div class="dialog__actions">
        <button class="button button--secondary" type="button" data-post-more hidden><?= $this->t('Show more') ?></button>
    </div>
</dialog>
<script type="application/json" id="post-config"><?= json_encode([
    'library' => $this->url('/admin/media/library'),
    'editing' => $entry === null ? null : $this->url('/admin/posts/' . $entry->id . '/editing'),
    'updatedAt' => $updatedAt,
    'base' => $this->basePath(),
    'sprite' => $this->asset('assets/icons.svg'),
    'strings' => [
        'editing' => $t->t('Editing: %s'),
        'alsoEditing' => $t->t('Also editing this post: %s. Your saves merge; if you both change the same thing, the later save waits to be checked.'),
        'stale' => $t->t('Someone else saved this post since it was opened here. Saving merges your changes with theirs.'),
        'linkPrompt' => $t->t('Link address'),
        'noImages' => $t->t('No images yet. Upload them in the media library.'),
    ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
<script src="<?= $this->asset('assets/article.js') ?>" defer></script>
