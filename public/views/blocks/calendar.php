<?php

declare(strict_types=1);

/**
 * A month of events as a table, the month of the first one still to come (else the last), and under it a list of
 * all of them, which is all a phone shows. Days are the site's own, so no time zone comes into it.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{events: list<array{title: string, start: string, end: string, all: bool, url: string, text: string}>} $block
 */
$zone = $this->get('timezone', 'UTC');
$today = (new \DateTimeImmutable('now', new \DateTimeZone(is_string($zone) ? $zone : 'UTC')))->format('Y-m-d');
$shown = $today;
foreach ($block['events'] as $event) {
    if (substr($event['end'] !== '' ? $event['end'] : $event['start'], 0, 10) >= $today) {
        $shown = substr($event['start'], 0, 10) > $today ? $event['start'] : $today;
        break;
    }
    $shown = $event['start'];
}
$first = new \DateTimeImmutable(substr($shown, 0, 7) . '-01');
$year = (int) $first->format('Y');
$months = [
    1 => $this->t('January %d', $year), 2 => $this->t('February %d', $year), 3 => $this->t('March %d', $year),
    4 => $this->t('April %d', $year), 5 => $this->t('May %d', $year), 6 => $this->t('June %d', $year),
    7 => $this->t('July %d', $year), 8 => $this->t('August %d', $year), 9 => $this->t('September %d', $year),
    10 => $this->t('October %d', $year), 11 => $this->t('November %d', $year), 12 => $this->t('December %d', $year),
];
$weekdays = [$this->t('Mon'), $this->t('Tue'), $this->t('Wed'), $this->t('Thu'), $this->t('Fri'), $this->t('Sat'), $this->t('Sun')];
// Event days of the month: a date => the events on it, an event on each day it lasts.
$days = [];
$length = (int) $first->format('t');
foreach ($block['events'] as $event) {
    for ($day = 1; $day <= $length; $day++) {
        $date = $first->format('Y-m-') . sprintf('%02d', $day);
        if ($date >= substr($event['start'], 0, 10) && $date <= substr($event['end'] !== '' ? $event['end'] : $event['start'], 0, 10)) {
            $days[$date][] = $event;
        }
    }
}
$empty = (int) $first->format('N') - 1;
/** A day as it reads in a list, 31 grudnia 2026, with the time when there is one. */
$moment = function (string $value, bool $all) {
    $time = new \DateTimeImmutable($value);

    return $time->format('j') . ' ' . $this->t($time->format('F')) . ' ' . $time->format('Y')
        . (!$all && strlen($value) > 10 ? ', ' . $time->format('H:i') : '');
};
?>
<table class="l-calendar__grid">
    <caption class="l-calendar__month"><?= $this->e($months[(int) $first->format('n')]) ?></caption>
    <thead>
        <tr>
            <?php foreach ($weekdays as $weekday) : ?>
            <th scope="col"><?= $this->e($weekday) ?></th>
            <?php endforeach; ?>
        </tr>
    </thead>
    <tbody>
        <?php for ($cell = 0; $cell < (int) ceil(($empty + $length) / 7) * 7; $cell++) : ?>
            <?php if ($cell % 7 === 0) : ?>
        <tr>
            <?php endif; ?>
            <?php $day = $cell - $empty + 1; ?>
            <?php if ($day < 1 || $day > $length) : ?>
            <td></td>
            <?php else : ?>
                <?php $date = $first->format('Y-m-') . sprintf('%02d', $day); ?>
            <td class="l-calendar__day<?= $date === $today ? ' l-calendar__day--today' : '' ?>">
                <span class="l-calendar__number"><?= $day ?></span>
                <?php foreach ($days[$date] ?? [] as $event) : ?>
                <span class="l-calendar__event"><?= $this->e($event['title']) ?></span>
                <?php endforeach; ?>
            </td>
            <?php endif; ?>
            <?php if ($cell % 7 === 6) : ?>
        </tr>
            <?php endif; ?>
        <?php endfor; ?>
    </tbody>
</table>
<?php if ($block['events'] !== []) : ?>
<ol class="l-calendar__list">
    <?php foreach ($block['events'] as $event) : ?>
    <li class="l-calendar__item">
        <?php if ($event['url'] !== '') : ?>
        <a class="l-calendar__title" href="<?= $this->e($event['url']) ?>"><?= $this->e($event['title']) ?></a>
        <?php else : ?>
        <span class="l-calendar__title"><?= $this->e($event['title']) ?></span>
        <?php endif; ?>
        <span class="l-calendar__time"><time datetime="<?= $this->e($event['start']) ?>"><?= $this->e($moment($event['start'], $event['all'])) ?></time><?php
        if ($event['end'] !== '') :
            ?> &ndash; <time datetime="<?= $this->e($event['end']) ?>"><?= $this->e($moment($event['end'], $event['all'])) ?></time><?php
        endif; ?></span>
        <?php if ($event['text'] !== '') : ?>
        <span class="l-calendar__text"><?= $this->e($event['text']) ?></span>
        <?php endif; ?>
    </li>
    <?php endforeach; ?>
</ol>
<?php endif; ?>
