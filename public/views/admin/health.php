<?php

declare(strict_types=1);

/**
 * Health (Admin\HealthController): each check of SiteHealth with its state.
 *
 * @var \Dotify\Lumos\View $this
 * @var array<string, array{state: string, value: int|string|null}> $checks
 * @var int $now
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Health')]);
$labels = [
    'php' => $t->t('PHP'),
    'database' => $t->t('Database'),
    'disk' => $t->t('Free disk'),
    'backup' => $t->t('Last backup'),
    'offsite' => $t->t('Last off-site copy'),
    'task' => $t->t('Last task run'),
    'mail' => $t->t('Last mail test'),
    'cache' => $t->t('Page cache'),
    'sign_ins' => $t->t('Failed sign-ins in 24 hours'),
    'migrations' => $t->t('Pending database updates'),
    'images' => $t->t('Smaller image copies'),
];
$states = [
    'good' => [$t->t('Good'), 'badge--success'],
    'warning' => [$t->t('Warning'), 'badge--warning'],
    'problem' => [$t->t('Problem'), 'badge--danger'],
];
$ago = static function (int $at) use ($now, $t): string {
    $age = max(0, $now - $at);

    return $age < 3600 ? $t->t('Less than an hour ago') : ($age < 172800 ? $t->t('%d hours ago', intdiv($age, 3600)) : $t->t('%d days ago', intdiv($age, 86400)));
};
$text = static function (string $key, int|string|null $value, string $state) use ($t, $ago): string {
    if (in_array($key, ['backup', 'offsite', 'task', 'mail'], true)) {
        return $value === null ? ($key === 'offsite' && $state === 'good' ? $t->t('Off') : $t->t('Never')) : $ago((int) $value);
    }

    return match ($key) {
        'disk' => $value === null ? $t->t('Unknown') : ((int) $value >= 1073741824
            ? $t->t('%s GB', number_format((int) $value / 1073741824, 0, '.', ' '))
            : $t->t('%s MB', number_format((int) $value / 1048576, 0, '.', ' '))),
        'cache' => $value === null ? $t->t('Off') : $t->t('%d pages', (int) $value),
        'images' => $value === null ? $t->t('Not available') : (string) $value,
        default => (string) $value,
    };
};
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Health') ?></h1>
    </div>
</header>
<div class="page__body">
    <div class="table-wrap">
        <table class="table">
            <tbody>
                <?php foreach ($checks as $key => $check) : ?>
                <tr>
                    <th scope="row"><?= $this->e($labels[$key] ?? $key) ?></th>
                    <td><?= $this->e($text($key, $check['value'], $check['state'])) ?></td>
                    <td><span class="badge <?= $this->e($states[$check['state']][1]) ?>"><?= $this->e($states[$check['state']][0]) ?></span></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
