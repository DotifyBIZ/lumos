<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var bool $secured whether the user has a second step at sign-in
 * @var list<array{icon: string, text: string, href: string}> $todos what waits for the user, each row a link to where it is handled
 * @var bool $databaseFailed whether a database change failed, shown to owners
 * @var array{count: int, items: list<array{title: string, href: string, scheduled: bool}>} $drafts unpublished entries, the latest few
 * @var int $comments comments waiting for approval
 * @var int $submissions form submissions of the last 7 days
 * @var int $visits page views of the last 7 days
 * @var list<array{id: int, created_at: string, action: string, subject: string, ip: string, user: string|null, details: array<string, mixed>}> $activity
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$user = $app->auth()->user();
$this->layout('admin/layout', ['title' => $this->translator()->t('Dashboard')]);
$t = $this->translator();
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Hello, %s', $user?->name ?? '') ?></h1>
    </div>
</header>
<div class="page__body">
    <?php if ($databaseFailed) : ?>
    <div class="alert alert--danger" role="alert">
        <?= $this->icon('exclamation-triangle') ?>
        <div>
            <p class="alert__title"><?= $this->t('A database change failed.') ?></p>
            <p class="alert__text"><?= $this->t('Lumos tries it again on its own.') ?></p>
        </div>
        <a class="button button--secondary button--small" href="<?= $this->url('/admin/update') ?>"><?= $this->t('Details') ?></a>
    </div>
    <?php endif; ?>
    <?php if (!$secured) : ?>
    <div class="alert alert--warning" role="status">
        <?= $this->icon('shield-check') ?>
        <div>
            <p class="alert__title"><?= $this->t('Protect your account') ?></p>
            <p class="alert__text"><?= $this->t('Add a passkey or an authenticator app, so a password alone cannot open your account.') ?></p>
        </div>
        <a class="button button--secondary button--small" href="<?= $this->url('/admin/account') ?>"><?= $this->t('Set it up') ?></a>
    </div>
    <?php endif; ?>
    <?php if ($todos === []) : ?>
    <p class="todos__empty"><?= $this->icon('check-circle') ?> <?= $this->t('Nothing waiting.') ?></p>
    <?php else : ?>
    <ul class="todos">
        <?php foreach ($todos as $todo) : ?>
        <li><a class="todo" href="<?= $this->url($todo['href']) ?>"><?= $this->icon($todo['icon']) ?><span class="todo__text"><?= $this->e($todo['text']) ?></span><?= $this->icon('chevron-right', 'icon todo__go') ?></a></li>
        <?php endforeach; ?>
    </ul>
    <?php endif; ?>
    <?php if ($drafts['count'] + $comments + $submissions + $visits > 0) : ?>
    <div class="stat-grid">
        <?php foreach ([
            [$drafts['count'], '/admin/pages', $t->t('Drafts')],
            [$comments, '/admin/comments', $t->t('Awaiting approval')],
            [$submissions, '/admin/submissions', $t->t('New submissions')],
            [$visits, '/admin/statistics', $t->t('Page views in 7 days')],
        ] as [$count, $href, $label]) :
            if ($count === 0) {
                continue;
            }
            ?>
        <a class="stat card--interactive" href="<?= $this->url($href) ?>"><span class="stat__label"><?= $this->e($label) ?></span><span class="stat__value"><?= $count ?></span></a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php if ($drafts['items'] !== [] || $activity !== []) : ?>
    <div class="grid grid--2">
        <?php if ($drafts['items'] !== []) : ?>
        <section class="card">
            <div class="card__header"><h2 class="card__title"><?= $this->t('Drafts') ?></h2></div>
            <div class="card__body">
                <table class="table table--fit">
                    <tbody>
                    <?php foreach ($drafts['items'] as $draft) : ?>
                        <tr>
                            <td><a class="table__primary" href="<?= $this->url($draft['href']) ?>"><?= $this->e($draft['title']) ?></a></td>
                            <td class="table__num"><?php if ($draft['scheduled']) : ?><span class="badge badge--info"><?= $this->t('Scheduled') ?></span><?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>
        <?php if ($activity !== []) :
            $labels = require __DIR__ . '/activity-labels.php';
            ?>
        <section class="card">
            <div class="card__header">
                <h2 class="card__title"><?= $this->t('Latest changes') ?></h2>
                <a class="button button--ghost button--small" href="<?= $this->url('/admin/activity') ?>"><?= $this->t('Activity') ?></a>
            </div>
            <div class="card__body">
                <table class="table table--fit">
                    <tbody>
                    <?php foreach ($activity as $entry) : ?>
                        <tr>
                            <td><?= $this->e($labels[$entry['action']] ?? $entry['action']) ?> <span class="muted"><?= $entry['user'] === null ? '' : $this->e($entry['user']) ?></span></td>
                            <td class="table__num text-sm muted"><?= $this->date($entry['created_at']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
