<?php

declare(strict_types=1);

/**
 * The admin's search: entries, files and people, each only for someone who may see its list.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $query
 * @var list<array{id: int, type: string, locale: string, title: string, path: string, status: string, kind: string, href: string|null}> $entries
 * @var list<array<string, mixed>> $files
 * @var list<\Dotify\Lumos\Auth\User> $people
 * @var list<bool> $manageable whether the signed-in user may change each person
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Search')]);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $query === '' ? $this->t('Search') : $this->t('Results for “%s”', $query) ?></h1>
    </div>
</header>
<div class="stack">
    <?php if ($query !== '' && $entries === [] && $files === [] && $people === []) : ?>
    <div class="empty">
        <p class="empty__title"><?= $this->t('Nothing found') ?></p>
    </div>
    <?php endif; ?>
    <?php if ($entries !== []) : ?>
    <h2 class="card__title" id="found-entries"><?= $this->t('Content') ?></h2>
    <div class="table-wrap">
        <table class="table" aria-labelledby="found-entries">
            <tbody>
                <?php foreach ($entries as $entry) : ?>
                <tr>
                    <td>
                        <?php if ($entry['href'] !== null) : ?>
                        <a class="table__primary" href="<?= $this->url($entry['href']) ?>"><?= $this->e($entry['title']) ?></a>
                        <?php else : ?>
                        <span class="table__primary"><?= $this->e($entry['title']) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="muted nowrap"><?= $this->e($entry['kind']) ?></td>
                    <td class="muted"><?= $this->e($entry['path']) ?></td>
                    <td>
                        <?php if ($entry['status'] === 'published') : ?>
                        <span class="badge badge--success"><?= $this->t('Published') ?></span>
                        <?php else : ?>
                        <span class="badge badge--neutral"><?= $this->t('Draft') ?></span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <?php if ($files !== []) : ?>
    <h2 class="card__title" id="found-files"><?= $this->t('Media') ?></h2>
    <div class="table-wrap">
        <table class="table" aria-labelledby="found-files">
            <tbody>
                <?php foreach ($files as $file) : ?>
                <tr>
                    <td><a class="table__primary" href="<?= $this->url('/admin/media', ['q' => (string) $file['filename']]) ?>"><?= $this->e((string) $file['filename']) ?></a></td>
                    <td class="muted"><?= $this->e((string) $file['alt']) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <?php if ($people !== []) : ?>
    <h2 class="card__title" id="found-people"><?= $this->t('Users') ?></h2>
    <div class="table-wrap">
        <table class="table" aria-labelledby="found-people">
            <tbody>
                <?php foreach ($people as $index => $person) : ?>
                <tr>
                    <td>
                        <?php if ($manageable[$index] ?? false) : ?>
                        <a class="table__primary" href="<?= $this->url('/admin/users/' . $person->id) ?>"><?= $this->e($person->name) ?></a>
                        <?php else : ?>
                        <span class="table__primary"><?= $this->e($person->name) ?></span>
                        <?php endif; ?>
                    </td>
                    <td class="muted"><?= $this->e($person->email) ?></td>
                    <td class="muted"><?= $this->t($person->roleName) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>
