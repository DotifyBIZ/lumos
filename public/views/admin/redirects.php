<?php

declare(strict_types=1);

/**
 * Old addresses that lead on, newest first, the form for a new one, and the 404 log (RedirectsController).
 *
 * @var \Dotify\Lumos\View $this
 * @var int $page
 * @var array{items: list<array{id: int, locale: string, path: string, content_id: int|null, target: string, hits: int,
 *                              created_at: string, title: string|null}>, more: bool} $list
 * @var list<array{id: int, locale: string, path: string, hits: int, last_at: string}> $missing the 404 log, most asked first
 * @var array<int, string|null> $paths where each one made when a page moved leads now, by redirect
 * @var string $main the site's first language, whose addresses have no prefix
 * @var array<string, string> $errors
 * @var array<string, mixed> $old
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Redirects')]);
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$error = fn (string $key): string => $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']);
$address = static fn (string $locale, string $path): string => ($locale === $main ? '' : '/' . $locale) . ($path === '/' && $locale !== $main ? '' : $path);
$value = static fn (string $key): string => is_string($old[$key] ?? null) ? $old[$key] : '';
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Redirects') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <form class="card form" method="post" action="<?= $this->url('/admin/redirects') ?>">
        <?= $this->insert('partials/csrf') ?>
        <div class="grid grid--2">
            <div class="field">
                <label class="field__label" for="from"><?= $this->t('Old address') ?></label>
                <input class="input" id="from" name="from" required maxlength="700" spellcheck="false" placeholder="/old-page"
                    value="<?= $this->e($value('from')) ?>"<?= $invalid('from') ?>>
                <?= $error('from') ?>
            </div>
            <div class="field">
                <label class="field__label" for="to"><?= $this->t('Leads to') ?></label>
                <input class="input" id="to" name="to" required maxlength="1000" spellcheck="false" placeholder="/new-page"
                    value="<?= $this->e($value('to')) ?>"<?= $invalid('to') ?><?= $value('from') !== '' && $errors === [] ? ' autofocus' : '' ?>>
                <?= $error('to') ?>
            </div>
        </div>
        <div class="cluster">
            <button class="button button--primary" type="submit"><?= $this->icon('plus') ?> <?= $this->t('Add a redirect') ?></button>
        </div>
    </form>
    <?php if ($list['items'] === []) : ?>
    <div class="empty">
        <p class="empty__title"><?= $this->t('No redirects yet') ?></p>
    </div>
    <?php else : ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col"><?= $this->t('Old address') ?></th>
                    <th scope="col"><?= $this->t('Leads to') ?></th>
                    <th scope="col"><?= $this->t('Visits') ?></th>
                    <th scope="col"><?= $this->t('Date') ?></th>
                    <th scope="col"><span class="visually-hidden"><?= $this->t('Actions') ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($list['items'] as $redirect) : ?>
                <tr>
                    <td><code><?= $this->e($address($redirect['locale'], $redirect['path'])) ?></code></td>
                    <td>
                        <?php if ($redirect['content_id'] !== null) : ?>
                        <span class="table__primary"><?= $this->e((string) $redirect['title']) ?></span>
                        <code class="text-sm"><?= $this->e($address($redirect['locale'], (string) ($paths[$redirect['id']] ?? ''))) ?></code>
                        <?php else : ?>
                        <code><?= $this->e($redirect['target']) ?></code>
                        <?php endif; ?>
                    </td>
                    <td><?= $redirect['hits'] ?></td>
                    <td><?= $this->date($redirect['created_at']) ?></td>
                    <td>
                        <form method="post" action="<?= $this->url('/admin/redirects/' . $redirect['id'] . '/delete') ?>"
                            data-confirm="<?= $this->t('Delete this redirect? Its old address will no longer lead on.') ?>">
                            <?= $this->insert('partials/csrf') ?>
                            <button class="button button--ghost button--small button--icon" type="submit" aria-label="<?= $this->t('Delete') ?>"
                                title="<?= $this->t('Delete') ?>"><?= $this->icon('trash') ?></button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <?php if ($page > 1 || $list['more']) : ?>
    <nav class="cluster" aria-label="<?= $this->t('Pages of the list') ?>">
        <?php if ($page > 1) : ?>
        <a class="button button--ghost" href="<?= $this->url('/admin/redirects', ['page' => $page - 1]) ?>"><?= $this->icon('chevron-left') ?> <?= $this->t('Newer') ?></a>
        <?php endif; ?>
        <?php if ($list['more']) : ?>
        <a class="button button--ghost" href="<?= $this->url('/admin/redirects', ['page' => $page + 1]) ?>"><?= $this->t('Older') ?> <?= $this->icon('chevron-right') ?></a>
        <?php endif; ?>
    </nav>
    <?php endif; ?>
    <h2 class="card__title" id="missing-title"><?= $this->t('Not found') ?></h2>
    <?php if ($missing === []) : ?>
    <div class="empty">
        <p class="empty__title"><?= $this->t('Visitors have found every address so far') ?></p>
    </div>
    <?php else : ?>
    <div class="table-wrap">
        <table class="table" aria-labelledby="missing-title">
            <thead>
                <tr>
                    <th scope="col"><?= $this->t('Address') ?></th>
                    <th scope="col"><?= $this->t('Visits') ?></th>
                    <th scope="col"><?= $this->t('Last visit') ?></th>
                    <th scope="col"><span class="visually-hidden"><?= $this->t('Actions') ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($missing as $miss) : ?>
                <tr>
                    <td><code><?= $this->e($address($miss['locale'], $miss['path'])) ?></code></td>
                    <td><?= $miss['hits'] ?></td>
                    <td><?= $this->date($miss['last_at']) ?></td>
                    <td>
                        <div class="cluster">
                            <a class="button button--ghost button--small" href="<?= $this->url('/admin/redirects', ['from' => $address($miss['locale'], $miss['path'])]) ?>">
                                <?= $this->icon('arrow-uturn-right') ?> <?= $this->t('Redirect') ?></a>
                            <form method="post" action="<?= $this->url('/admin/redirects/missing/' . $miss['id'] . '/forget') ?>">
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
</div>
