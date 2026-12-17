<?php

declare(strict_types=1);

/**
 * The site's own statistics (StatisticsController): visitors per day as bars, with a table of the same, then the
 * pages and the sites visitors came from.
 *
 * @var \Dotify\Lumos\View $this
 * @var int $days
 * @var list<int> $periods
 * @var array{days: list<array{day: string, visitors: int, views: int}>, visitors: int, views: int,
 *            pages: list<array{path: string, views: int, visitors: int}>, referrers: list<array{host: string, views: int}>} $summary
 * @var bool $enabled
 * @var bool $manage may turn counting off and on
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Statistics')]);
$peak = max(1, ...array_column($summary['days'], 'visitors'));
$first = $summary['days'][0]['day'];
$last = $summary['days'][count($summary['days']) - 1]['day'];
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Statistics') ?></h1>
    </div>
    <nav class="tabs" aria-label="<?= $this->t('Period') ?>">
        <?php foreach ($periods as $period) : ?>
        <a class="tabs__tab" href="<?= $this->url('/admin/statistics', ['days' => (string) $period]) ?>"<?=
            $period === $days ? ' aria-current="page" aria-selected="true"' : '' ?>><?= $this->t('%d days', $period) ?></a>
        <?php endforeach; ?>
    </nav>
</header>
<div class="page__body stack">
    <div class="stat-grid">
        <div class="stat"><span class="stat__label"><?= $this->t('Visitors') ?></span><span class="stat__value"><?= $summary['visitors'] ?></span></div>
        <div class="stat"><span class="stat__label"><?= $this->t('Page views') ?></span><span class="stat__value"><?= $summary['views'] ?></span></div>
    </div>

    <section class="card">
        <div class="card__body">
            <h2 class="card__title" id="visitors-title"><?= $this->t('Visitors per day') ?></h2>
            <p class="chart__peak"><?= $this->t('Most in a day: %d', $peak) ?></p>
            <svg class="chart" viewBox="0 0 900 200" role="img" aria-labelledby="visitors-title">
                <?php
                // Drawn by attributes, as the admin allows no inline style: each bar from the baseline, its top
                // rounded, with a 2px gap; the whole day's column answers the pointer.
                $slot = 900 / count($summary['days']);
                foreach ($summary['days'] as $i => $row) :
                    $tip = $this->date($row['day'], 'j.m') . ': ' . $t->t('%d visitors, %d views', $row['visitors'], $row['views']);
                    $x = $i * $slot + 1;
                    $w = max(1, $slot - 2);
                    $h = $row['visitors'] / $peak * 190;
                    $r = min(4, $w / 2, $h);
                    ?>
                <g class="chart__day"><title><?= $this->e($tip) ?></title>
                    <rect class="chart__hit" x="<?= round($i * $slot, 2) ?>" y="0" width="<?= round($slot, 2) ?>" height="200"/>
                    <?php if ($h > 0) : ?>
                    <path class="chart__bar" d="<?= sprintf(
                        'M%1$.2f,200V%2$.2fQ%1$.2f,%3$.2f %4$.2f,%3$.2fH%5$.2fQ%6$.2f,%3$.2f %6$.2f,%2$.2fV200Z',
                        $x,
                        200 - $h + $r,
                        200 - $h,
                        $x + $r,
                        $x + $w - $r,
                        $x + $w,
                    ) ?>"/>
                    <?php endif; ?>
                </g>
                <?php endforeach; ?>
            </svg>
            <div class="chart__axis" aria-hidden="true"><span><?= $this->date($first, 'j.m') ?></span><span><?= $this->date($last, 'j.m') ?></span></div>
            <details>
                <summary><?= $this->t('Show as a table') ?></summary>
                <div class="table-wrap">
                    <table class="table">
                        <thead><tr>
                            <th scope="col"><?= $this->t('Day') ?></th>
                            <th scope="col"><?= $this->t('Visitors') ?></th>
                            <th scope="col"><?= $this->t('Page views') ?></th>
                        </tr></thead>
                        <tbody>
                            <?php foreach (array_reverse($summary['days']) as $row) : ?>
                            <tr><td><?= $this->date($row['day'], 'j.m.Y') ?></td><td><?= $row['visitors'] ?></td><td><?= $row['views'] ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
        </div>
    </section>

    <div class="grid grid--2">
        <section class="card">
            <div class="card__body stack">
                <h2 class="card__title" id="pages-title"><?= $this->t('Pages') ?></h2>
                <?php if ($summary['pages'] === []) : ?>
                <p class="muted"><?= $this->t('Nothing counted yet') ?></p>
                <?php else : ?>
                <div class="table-wrap">
                    <table class="table table--fit" aria-labelledby="pages-title">
                        <thead><tr>
                            <th scope="col"><?= $this->t('Address') ?></th>
                            <th scope="col" class="table__num"><?= $this->t('Page views') ?></th>
                        </tr></thead>
                        <tbody>
                            <?php foreach ($summary['pages'] as $row) : ?>
                            <tr><td class="mono"><?= $this->e(rawurldecode($row['path'])) ?></td><td class="table__num"><?= $row['views'] ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </section>
        <section class="card">
            <div class="card__body stack">
                <h2 class="card__title" id="referrers-title"><?= $this->t('Came from') ?></h2>
                <?php if ($summary['referrers'] === []) : ?>
                <p class="muted"><?= $this->t('Nothing counted yet') ?></p>
                <?php else : ?>
                <div class="table-wrap">
                    <table class="table table--fit" aria-labelledby="referrers-title">
                        <thead><tr>
                            <th scope="col"><?= $this->t('Site') ?></th>
                            <th scope="col" class="table__num"><?= $this->t('Page views') ?></th>
                        </tr></thead>
                        <tbody>
                            <?php foreach ($summary['referrers'] as $row) : ?>
                            <tr><td><?= $this->e($row['host']) ?></td><td class="table__num"><?= $row['views'] ?></td></tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>
        </section>
    </div>

    <?php if ($manage) : ?>
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/statistics') ?>">
            <?= $this->insert('partials/csrf') ?>
            <input type="hidden" name="enabled" value="">
            <label class="check" title="<?= $this->t('No cookies, and nothing that tells who a visitor is') ?>">
                <input class="switch" type="checkbox" name="enabled" value="1"<?= $enabled ? ' checked' : '' ?>>
                <span><?= $this->t('Count visits') ?></span>
            </label>
            <div class="cluster">
                <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
            </div>
        </form>
    </section>
    <?php endif; ?>
</div>
