<?php

declare(strict_types=1);

/**
 * What visitors search for, the searches that found nothing first, and how the site's search finds things: words
 * that mean the same, and results pinned first (SearchController).
 *
 * @var \Dotify\Lumos\View $this
 * @var array{empty: list<array{id: int, locale: string, query: string, shown: string, searches: int, results: int, last_at: string}>,
 *            top: list<array{id: int, locale: string, query: string, shown: string, searches: int, results: int, last_at: string}>} $terms
 * @var string $main the site's first language
 * @var string $synonyms one group a line, its words separated by commas
 * @var list<array{index: int, query: string, title: string|null, address: string|null}> $pins
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Site search')]);
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$error = fn (string $key): string => $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']);
$value = static fn (string $key, string $default = ''): string => is_string($old[$key] ?? null) ? $old[$key] : $default;
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Site search') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <?php foreach (['empty' => $t->t('Searches with no results'), 'top' => $t->t('Most searched')] as $list => $heading) : ?>
    <h2 class="card__title" id="terms-<?= $list ?>"><?= $this->e($heading) ?></h2>
    <?php if ($terms[$list] === []) : ?>
    <div class="empty">
        <p class="empty__title"><?= $list === 'empty' ? $this->t('Every search has found something so far') : $this->t('No searches yet') ?></p>
    </div>
    <?php else : ?>
    <div class="table-wrap">
        <table class="table" aria-labelledby="terms-<?= $list ?>">
            <thead>
                <tr>
                    <th scope="col"><?= $this->t('Search for') ?></th>
                    <th scope="col"><?= $this->t('Searches') ?></th>
                    <?php if ($list === 'top') : ?>
                    <th scope="col"><?= $this->t('Results') ?></th>
                    <?php endif; ?>
                    <th scope="col"><?= $this->t('Last search') ?></th>
                    <th scope="col"><span class="visually-hidden"><?= $this->t('Actions') ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($terms[$list] as $term) : ?>
                <tr>
                    <td><?= $this->e($term['shown']) ?><?= $term['locale'] === $main ? '' : ' <span class="text-sm text-muted">' . $this->e($term['locale']) . '</span>' ?></td>
                    <td><?= $term['searches'] ?></td>
                    <?php if ($list === 'top') : ?>
                    <td><?= $term['results'] ?></td>
                    <?php endif; ?>
                    <td><?= $this->date($term['last_at']) ?></td>
                    <td>
                        <div class="cluster">
                            <a class="button button--ghost button--small" href="<?= $this->url('/admin/search', ['query' => $term['shown']]) ?>#pinned-title">
                                <?= $this->icon('plus') ?> <?= $this->t('Pin a result') ?></a>
                            <form method="post" action="<?= $this->url('/admin/search/terms/' . $term['id'] . '/forget') ?>">
                                <?= $this->insert('partials/csrf') ?>
                                <button class="button button--ghost button--small button--icon" type="submit" aria-label="<?= $this->t('Take off the list') ?>"
                                    title="<?= $this->t('Take off the list') ?>"><?= $this->icon('x-mark') ?></button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <?php endforeach; ?>
    <h2 class="card__title" id="pinned-title"><?= $this->t('Pinned results') ?></h2>
    <form class="card form" method="post" action="<?= $this->url('/admin/search/pinned') ?>">
        <?= $this->insert('partials/csrf') ?>
        <div class="grid grid--2">
            <div class="field">
                <label class="field__label" for="query"><?= $this->t('Search for') ?></label>
                <input class="input" id="query" name="query" required maxlength="200" value="<?= $this->e($value('query')) ?>"<?= $invalid('query') ?>>
                <?= $error('query') ?>
            </div>
            <div class="field">
                <label class="field__label" for="address"><?= $this->t('Page or post address') ?></label>
                <input class="input" id="address" name="address" required maxlength="1000" spellcheck="false" placeholder="/o-nas"
                    value="<?= $this->e($value('address')) ?>"<?= $invalid('address') ?><?= $value('query') !== '' && $errors === [] ? ' autofocus' : '' ?>>
                <?= $error('address') ?>
            </div>
        </div>
        <div class="cluster">
            <button class="button button--primary" type="submit"><?= $this->icon('plus') ?> <?= $this->t('Pin a result') ?></button>
        </div>
    </form>
    <?php if ($pins === []) : ?>
    <div class="empty">
        <p class="empty__title"><?= $this->t('No pinned results yet') ?></p>
    </div>
    <?php else : ?>
    <div class="table-wrap">
        <table class="table" aria-labelledby="pinned-title">
            <thead>
                <tr>
                    <th scope="col"><?= $this->t('Search for') ?></th>
                    <th scope="col"><?= $this->t('Shown first') ?></th>
                    <th scope="col"><span class="visually-hidden"><?= $this->t('Actions') ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($pins as $pin) : ?>
                <tr>
                    <td><?= $this->e($pin['query']) ?></td>
                    <td>
                        <?php if ($pin['title'] === null) : ?>
                        <span class="text-muted"><?= $this->t('Deleted') ?></span>
                        <?php else : ?>
                        <span class="table__primary"><?= $this->e($pin['title']) ?></span>
                        <code class="text-sm"><?= $this->e((string) $pin['address']) ?></code>
                        <?php endif; ?>
                    </td>
                    <td>
                        <form method="post" action="<?= $this->url('/admin/search/pinned/' . $pin['index'] . '/delete') ?>">
                            <?= $this->insert('partials/csrf') ?>
                            <button class="button button--ghost button--small button--icon" type="submit" aria-label="<?= $this->t('Unpin') ?>"
                                title="<?= $this->t('Unpin') ?>"><?= $this->icon('x-mark') ?></button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <h2 class="card__title"><?= $this->t('Synonyms') ?></h2>
    <form class="card form" method="post" action="<?= $this->url('/admin/search/synonyms') ?>">
        <?= $this->insert('partials/csrf') ?>
        <div class="field">
            <label class="field__label" for="synonyms"><?= $this->t('Words that mean the same, a group a line') ?></label>
            <textarea class="textarea" id="synonyms" name="synonyms" rows="8" spellcheck="false"
                placeholder="kawa, espresso, latte"<?= $invalid('synonyms') ?>><?= $this->e($value('synonyms', $synonyms)) ?></textarea>
            <?= $error('synonyms') ?>
        </div>
        <div class="cluster">
            <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
        </div>
    </form>
</div>
