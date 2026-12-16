<?php

declare(strict_types=1);

/**
 * A post, or another type's entry: its title, date and main image above the
 * text, and the type's filled fields below it. A theme without post.php shows
 * posts with page.php.
 *
 * @var \Dotify\Lumos\View $this
 * @var \Dotify\Lumos\Content\Entry $entry
 * @var string $body the entry's text, drawn
 * @var array{src: string, width: int|null, height: int|null}|null $image
 * @var list<array{id: int, taxonomy: string, name: string, slug: string}> $terms categories, then tags
 * @var list<array{key: string, label: string, kind: string, value: string, src: string, width: int|null, height: int|null, rows: list<list<array<string, mixed>>>}> $fields
 *      see Fields::shown(): a group's or a repeater's rows hold its filled fields
 */
$fields = (array) ($fields ?? []);
$shown = function (array $field) use (&$shown): string {
    if (($field['rows'] ?? []) !== []) {
        return implode('', array_map(fn (array $row): string => '<dl class="entry__row">' . implode('', array_map(
            fn (array $one): string => '<div class="entry__field entry__field--' . $this->e($one['key']) . '"><dt>' . $this->e($one['label'])
                . '</dt><dd>' . $shown($one) . '</dd></div>',
            $row,
        )) . '</dl>', $field['rows']));
    }

    return match ($field['kind']) {
        'bool' => $this->t('Yes'),
        // A day, the same in every time zone.
        'date' => (\DateTimeImmutable::createFromFormat('!Y-m-d', $field['value']) ?: new \DateTimeImmutable())->format('j.m.Y'),
        'link' => '<a href="' . $this->e($field['value']) . '">' . $this->e($field['value']) . '</a>',
        'image' => '<img src="' . $this->e($this->url($field['src'])) . '" alt=""'
            . ($field['width'] !== null ? ' width="' . $field['width'] . '" height="' . $field['height'] . '"' : '') . ' loading="lazy">',
        'file' => '<a href="' . $this->e($this->url($field['src'])) . '" download>' . $this->e($field['value']) . '</a>',
        'entry' => $field['src'] === '' ? $this->e($field['value']) : '<a href="' . $this->e($this->url($field['src'])) . '">' . $this->e($field['value']) . '</a>',
        default => nl2br($this->e($field['value']), false),
    };
};
$this->layout('layout', ['title' => $entry->title]);
?>
<article class="entry">
    <h1 class="entry__title"><?= $this->e($entry->title) ?></h1>
    <?php if ($entry->publishedAt !== null) : ?>
    <p class="entry__date"><time datetime="<?= $this->e(str_replace(' ', 'T', $entry->publishedAt)) ?>Z"><?= $this->date($entry->publishedAt, 'j.m.Y') ?></time></p>
    <?php endif; ?>
    <?php if ($terms !== []) : ?>
    <p class="entry__terms">
        <?php foreach ($terms as $term) : ?>
        <a href="<?= $this->url(rtrim((string) $this->get('home', '/'), '/') . '/' . $term['taxonomy'] . '/' . $term['slug']) ?>"><?=
            $term['taxonomy'] === 'tag' ? '#' : '' ?><?= $this->e($term['name']) ?></a>
        <?php endforeach; ?>
    </p>
    <?php endif; ?>
    <?php if ($image !== null) : ?>
    <img class="entry__image" src="<?= $this->url($image['src']) ?>" alt=""<?= $image['width'] !== null ? ' width="' . $image['width'] . '" height="' . $image['height'] . '"' : '' ?>>
    <?php endif; ?>
    <?= $body ?>
    <?php if ($fields !== []) : ?>
    <dl class="entry__fields">
        <?php foreach ($fields as $field) : ?>
        <div class="entry__field entry__field--<?= $this->e($field['key']) ?>">
            <dt><?= $this->e($field['label']) ?></dt>
            <dd><?= $shown($field) ?></dd>
        </div>
        <?php endforeach; ?>
    </dl>
    <?php endif; ?>
</article>
