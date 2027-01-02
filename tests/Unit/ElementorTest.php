<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Content\Blocks;
use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Icons;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Content\SiteStyle;
use Dotify\Lumos\Import\Elementor;
use PHPUnit\Framework\TestCase;

final class ElementorTest extends TestCase
{
    private const HERO = ['src' => '/uploads/2025/03/hero.jpg', 'width' => 1600, 'height' => 900];

    public function testTheKitsColoursBecomeBrandColoursThatLayoutsPointAt(): void
    {
        $settings = [
            'system_colors' => [['_id' => 'primary', 'title' => 'Primary', 'color' => '#6EC1E4'], ['_id' => 'bad', 'color' => 'red;}']],
            'custom_colors' => [['_id' => 'a1b2c3d', 'title' => '', 'color' => '#00000080']],
        ];
        self::assertSame([
            ['key' => 'primary', 'name' => 'Primary', 'value' => '#6EC1E4'],
            ['key' => 'a1b2c3d', 'name' => 'a1b2c3d', 'value' => '#00000080'],
        ], Elementor::palette($settings));
    }

    public function testTheKitsThemeStyleBecomesTheSitesOwnStyle(): void
    {
        $style = Elementor::theme(self::kit());
        self::assertSame([
            'desktop' => [
                'body.background-color' => '#FAFAFA', 'body.color' => 'var(--l-c-primary)', 'body.font-family' => '"Roboto"',
                'body.font-weight' => '400',
                'button.background-color' => 'var(--l-c-accent)', 'button.border-radius' => '4px 4px 4px 4px', 'button.color' => '#111111',
                'button.font-family' => '"Roboto Slab"', 'button.padding' => '10px 20px 10px 20px', 'button.text-transform' => 'uppercase',
                'field.border-color' => '#cccccc', 'field.border-style' => 'solid', 'field.border-width' => '1px 1px 1px 1px',
                'h2.font-size' => '36px', 'h2.font-weight' => '700',
                'layout.gap' => '24px', 'layout.max-width' => '1200px',
                'link.color' => '#0000EE', 'link:hover.color' => 'var(--l-c-accent)', 'paragraph.margin' => '0 0 1.2em',
            ],
            'mobile' => ['h2.font-size' => '28px'],
        ], $style, 'Global colours and fonts resolved; a colour or font Lumos cannot draw, and the custom CSS, left out.');

        $any = ':where(body) ';
        self::assertSame(
            'body{background-color:#FAFAFA;color:var(--l-c-primary);font-family:"Roboto";font-weight:400}'
            . $any . 'button,' . $any . 'input:where([type=button],[type=submit]),' . $any . '.l-form__button{'
            . 'background-color:var(--l-c-accent);border-radius:4px 4px 4px 4px;color:#111111;font-family:"Roboto Slab";'
            . 'padding:10px 20px 10px 20px;text-transform:uppercase}'
            . $any . 'input:where(:not([type=button],[type=submit],[type=checkbox],[type=radio])),' . $any . 'textarea,' . $any . 'select,'
            . $any . '.l-form__input{border-color:#cccccc;border-style:solid;border-width:1px 1px 1px 1px}'
            . $any . 'h2,' . $any . '.entry h2{font-size:36px;font-weight:700}'
            . ':root{--l-space:24px;--l-width:1200px}'
            . $any . 'a{color:#0000EE}' . $any . 'a:hover{color:var(--l-c-accent)}'
            . $any . 'p,' . $any . '.entry p{margin:0 0 1.2em}'
            . '@media(max-width:767px){' . $any . 'h2,' . $any . '.entry h2{font-size:28px}}',
            SiteStyle::css($style),
        );
        self::assertSame('', SiteStyle::css(['desktop' => ['h1.color' => 'red;}body{']]), 'A stored value it would not keep: nothing.');
        self::assertSame('', SiteStyle::css('body{}'));
        self::assertSame('', SiteStyle::css(null));
    }

    public function testAGlobalWidgetIsConvertedFromItsTemplate(): void
    {
        $heading = ['id' => 'tpl', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => ['title' => 'Shared']];
        $templates = [
            7 => [$heading],
            8 => [['id' => 'a', 'elType' => 'widget', 'widgetType' => 'global', 'settings' => ['templateID' => 7]]],
            9 => [['id' => 'b', 'elType' => 'widget', 'widgetType' => 'global', 'settings' => ['templateID' => 9]]],
        ];
        $converter = new Elementor(static fn (int $id): ?array => null, template: static fn (int $id): ?array => $templates[$id] ?? null);
        $global = static fn (string $id, int $template): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => 'global', 'settings' => ['templateID' => $template],
        ];
        $layout = $converter->layout([['id' => 's1', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c1', 'elType' => 'column', 'settings' => [], 'elements' => [
                $global('g1', 7), $global('g2', 8), $global('g3', 9), $global('g4', 99),
            ]],
        ]]]);
        $blocks = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(['heading', 'heading', 'missing', 'missing'], array_column($blocks, 'type'));
        self::assertStringContainsString('Shared', $blocks[0]['content']['html']);
        self::assertSame('g1', $blocks[0]['id']);
        self::assertSame(['global' => 2], $converter->missing, 'A loop and a missing template are reported.');
    }

    public function testAGlobalWidgetWhoseTemplateIsASectionOrContainerKeepsItsTree(): void
    {
        $heading = static fn (string $id, string $title): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => ['title' => $title],
        ];
        $templates = [
            1 => [['id' => 'sec', 'elType' => 'section', 'settings' => [], 'elements' => [
                ['id' => 'col', 'elType' => 'column', 'settings' => [], 'elements' => [$heading('h', 'In a section')]],
            ]]],
            2 => [['id' => 'box', 'elType' => 'container', 'settings' => [], 'elements' => [$heading('h', 'In a container')]]],
        ];
        $converter = new Elementor(static fn (int $id): ?array => null, template: static fn (int $id): ?array => $templates[$id] ?? null);
        $global = static fn (string $id, int $template): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => 'global', 'settings' => ['templateID' => $template],
        ];
        $layout = $converter->layout([
            ['id' => 's1', 'elType' => 'section', 'settings' => [], 'elements' => [
                ['id' => 'c1', 'elType' => 'column', 'settings' => [], 'elements' => [
                    $global('g1', 1), $global('g2', 1), $global('g3', 2),
                ]],
            ]],
            ['id' => 'k1', 'elType' => 'container', 'settings' => [], 'elements' => [$global('g4', 1), $global('g5', 2)]],
        ]);

        $blocks = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(['section', 'section', 'container'], array_column($blocks, 'type'), 'A section is an inner section.');
        self::assertStringContainsString('In a section', $blocks[0]['children'][0]['children'][0]['content']['html']);
        self::assertStringContainsString('In a container', $blocks[2]['children'][0]['content']['html']);
        $flat = $layout['sections'][1]['children'];
        self::assertSame(['heading', 'container'], array_column($flat, 'type'), 'In a container a section is its widgets.');

        $ids = [];
        $walk = static function (array $nodes) use (&$walk, &$ids): void {
            foreach ($nodes as $node) {
                $ids[] = $node['id'];
                $walk($node['children'] ?? []);
            }
        };
        $walk($layout['sections']);
        self::assertSame(array_unique($ids), $ids, 'Two uses of one template do not share ids.');
        self::assertSame('g1', $blocks[0]['id']);
        self::assertSame('g1col', $blocks[0]['children'][0]['id'], 'Inner ids lead with the widget id.');
        self::assertSame([], $converter->missing);
    }

    public function testAButtonThatSetsNoStyleOfItsOwnTakesTheKits(): void
    {
        $converter = new Elementor(static fn (int $id): ?array => null, ['accent' => '#F07E2E'], [], theme: self::kit());
        $layout = $converter->layout([['id' => 's1', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c1', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'b1', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => ['text' => 'Kit']],
                ['id' => 'b2', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [
                    'text' => 'Own', 'background_color' => '#00ff00', 'text_padding_mobile' => ['unit' => 'px', 'top' => '5'],
                    'typography_typography' => 'custom', 'typography_font_weight' => '700',
                ]],
            ]],
        ]]]);
        [$kit, $own] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame([
            'link.background-color' => 'var(--l-c-accent)', 'link.border-radius' => '4px 4px 4px 4px', 'link.color' => '#111111',
            'link.font-family' => '"Roboto Slab"', 'link.font-size' => '15px', 'link.padding' => '10px 20px 10px 20px',
            'link.text-transform' => 'uppercase',
        ], $kit['style']['desktop'], 'The kit\'s button style, as Elementor\'s Theme Style draws it.');
        self::assertSame('#00ff00', $own['style']['desktop']['link.background-color'], 'Its own colour.');
        $desktop = $own['style']['desktop'];
        self::assertSame(['700', 'uppercase'], [$desktop['link.font-weight'], $desktop['link.text-transform']], 'Own weight, kit case.');
        self::assertSame('12px 24px', $own['style']['desktop']['link.padding'], 'Its own padding on one device: none of the kit\'s.');
    }

    /** @return array<string, mixed> an Elementor kit's settings with its Theme Style */
    private static function kit(): array
    {
        $box = static fn (string $side): array => ['unit' => 'px', 'top' => $side, 'right' => $side, 'bottom' => $side, 'left' => $side];

        return [
            'system_colors' => [['_id' => 'primary', 'color' => '#151D39'], ['_id' => 'accent', 'color' => '#F07E2E']],
            'system_typography' => [['_id' => 'text', 'typography_typography' => 'custom', 'typography_font_family' => 'Roboto',
                'typography_font_weight' => '400']],
            '__globals__' => [
                'body_color' => 'globals/colors?id=primary', 'body_typography_typography' => 'globals/typography?id=text',
                'link_hover_color' => 'globals/colors?id=accent', 'button_background_color' => 'globals/colors?id=accent',
            ],
            'body_background_background' => 'classic', 'body_background_color' => '#FAFAFA',
            'link_normal_color' => '#0000EE',
            'h1_color' => 'red;}body{',
            'h2_typography_typography' => 'custom', 'h2_typography_font_size' => ['unit' => 'px', 'size' => 36],
            'h2_typography_font_size_mobile' => ['unit' => 'px', 'size' => 28], 'h2_typography_font_weight' => '700',
            'h3_typography_typography' => 'custom', 'h3_typography_font_family' => 'Bad"; } body {',
            'button_text_color' => '#111111', 'button_border_radius' => $box('4'),
            'button_padding' => ['unit' => 'px', 'top' => '10', 'right' => '20', 'bottom' => '10', 'left' => '20'],
            'button_typography_typography' => 'custom', 'button_typography_font_family' => 'Roboto Slab',
            'button_typography_text_transform' => 'uppercase',
            'form_field_border_border' => 'solid', 'form_field_border_width' => $box('1'), 'form_field_border_color' => '#cccccc',
            'container_width' => ['unit' => 'px', 'size' => 1200], 'paragraph_spacing' => ['unit' => 'em', 'size' => 1.2],
            'space_between_widgets' => ['column' => '24', 'row' => '24', 'isLinked' => true, 'unit' => 'px'],
            'custom_css' => 'selector { display: none }',
        ];
    }

    public function testASectionOfColumnsAndWidgetsComesAcrossWithItsStyles(): void
    {
        $converter = self::converter();
        $layout = $converter->layout([self::section()]);

        self::assertSame(['eael-adv-accordion' => 2], $converter->missing);
        self::assertSame($layout, Layout::clean($layout, null, true, true, self::images(...)), 'Everything it gives is drawable as it is.');

        $section = $layout['sections'][0];
        self::assertSame('4a1b2c3', $section['id'], 'Elementor ids are kept, so a second import keeps them too.');
        self::assertSame([
            'desktop' => [
                'align-items' => 'center', 'background-color' => 'var(--l-c-secondary)',
                'background-image' => 'url(/uploads/2025/03/hero.jpg)',
                'background-size' => 'cover', 'gap' => '20px', 'min-height' => '60vh', 'padding' => '80px 0px 80px 0px',
            ],
            'mobile' => ['display' => 'none', 'padding' => '40px 0px 40px 0px'],
        ], $section['style']);
        [$left, $right] = $section['children'];
        self::assertSame(
            ['desktop' => ['align-content' => 'center', 'width' => '58.333%'], 'tablet' => ['width' => '100%']],
            $left['style'],
        );

        [$heading, $text, $button, $missing] = $left['children'];
        $link = '<a href="https://old.example.com/o-nas/">Kim <em>jesteśmy</em></a>';
        self::assertSame(['html' => $link, 'tag' => 'h1'], $heading['content']);
        self::assertSame([
            'desktop' => [
                'text-align' => 'center', 'title.color' => 'var(--l-c-primary)', 'title.font-size' => '48px', 'title.line-height' => '1.2',
            ],
            'mobile' => ['title.font-size' => '28px'],
        ], $heading['style']);
        $kitText = ['color' => '#333333', 'font-family' => '"Roboto"', 'font-weight' => '400'];
        self::assertSame($kitText, $text['style']['desktop'], 'The kit\'s text font.');
        self::assertSame(['label' => 'Napisz', 'url' => '/kontakt/', 'icon' => '', 'position' => 'left'], $button['content']);
        self::assertSame('15px 30px', $button['style']['desktop']['link.padding'], 'Elementor\'s medium size.');
        // The kit's accent, as Elementor colours a button.
        self::assertSame('var(--l-c-accent)', $button['style']['desktop']['link.background-color']);
        self::assertSame(['id' => 'aa14', 'type' => 'missing', 'content' => ['widget' => 'eael-adv-accordion']], $missing);

        [$image, $spacer, $divider, $counter] = $right['children'];
        self::assertSame(['media' => 3] + self::HERO + ['alt' => 'Biuro', 'url' => '/uploads/2025/03/hero.jpg'], $image['content']);
        self::assertSame(['img.width' => '80%'], $image['style']['desktop']);
        self::assertSame(['height' => '30px'], $spacer['style']['desktop']);
        self::assertSame(
            ['line.border-top-color' => '#dddddd', 'line.border-top-style' => 'solid', 'line.border-top-width' => '2px'],
            $divider['style']['desktop'],
        );
        self::assertSame([1200, ','], [$counter['content']['end'], $counter['content']['separator']]);
    }

    public function testTextCentredParagraphByParagraphIsCentred(): void
    {
        $text = static fn (string $html): array
            => ['id' => 't', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => ['editor' => $html]];
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => ['_column_size' => 100], 'elements' => [
                $text('<p style="text-align: center;">Raz</p><p style="text-align:center">Dwa</p>'),
                $text('<p style="text-align: center;">Raz</p><p>Dwa</p>'),
            ]],
        ]]]);
        [$centred, $mixed] = $layout['sections'][0]['children'][0]['children'];

        self::assertSame('center', $centred['style']['desktop']['text-align'] ?? null);
        self::assertArrayNotHasKey('text-align', $mixed['style']['desktop'] ?? [], 'Mixed alignments are left as written.');
    }

    public function testASectionWithAMinimumHeightLeftAtItsDefaultIsFourHundredPixelsTall(): void
    {
        $section = static fn (array $settings): array => ['id' => 's', 'elType' => 'section', 'settings' => $settings, 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => ['_column_size' => 100], 'elements' => []],
        ]];
        $default = self::converter()->layout([$section(['height' => 'min-height'])])['sections'][0];
        $tablet = ['custom_height_tablet' => ['unit' => 'px', 'size' => 300]];
        $set = self::converter()->layout([$section(['height' => 'min-height'] + $tablet)])['sections'][0];

        self::assertSame('400px', $default['style']['desktop']['min-height']);
        self::assertSame(['400px', '300px'], [$set['style']['desktop']['min-height'], $set['style']['tablet']['min-height']]);
    }

    public function testContainersComeAcrossAsContainersNestedAsDeep(): void
    {
        $widget = static fn (string $id, string $type, array $settings = []): array
            => ['id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings];
        $container = static fn (string $id, array $settings, array $elements): array
            => ['id' => $id, 'elType' => 'container', 'settings' => $settings, 'elements' => $elements];
        $layout = self::converter()->layout([
            $container('c1', [
                'flex_direction' => 'row', 'flex_direction_mobile' => 'column', 'content_width' => 'full',
                'flex_gap' => ['unit' => 'px', 'column' => '40', 'row' => '20', 'isLinked' => false], 'flex_align_items' => 'center',
            ], [
                $container('c2', ['width' => ['unit' => '%', 'size' => 60], '_flex_size' => 'grow'], [
                    $widget('w1', 'heading', [
                        'title' => 'Lewa', '_element_width' => 'initial', '_element_custom_width' => ['unit' => 'px', 'size' => 300],
                    ]),
                    $container('c3', [], [
                        $widget('w2', 'text-editor', ['editor' => '<p>Środek</p>']),
                        $container('c4', [
                            'container_type' => 'grid', 'grid_columns_grid' => ['unit' => 'fr', 'size' => 4], 'grid_align_items' => 'start',
                        ], [
                            $widget('w3', 'spacer'),
                        ]),
                    ]),
                ]),
                $container('c5', ['content_width' => 'boxed', 'boxed_width' => ['unit' => 'px', 'size' => 800]], [
                    $widget('w4', 'heading', ['title' => 'Prawa']),
                ]),
            ]),
        ]);

        self::assertSame($layout, Layout::clean($layout, null, true, true, self::images(...)));
        $top = $layout['sections'][0];
        self::assertSame(['c1', 'container'], [$top['id'], $top['type']]);
        self::assertSame(
            ['align-items' => 'center', 'flex-direction' => 'row', 'gap' => '20px 40px', 'max-width' => 'none'],
            $top['style']['desktop'],
        );
        self::assertSame(['flex-direction' => 'column'], $top['style']['mobile']);
        [$left, $right] = $top['children'];
        self::assertSame(['flex-grow' => '1', 'width' => '60%'], $left['style']['desktop']);
        self::assertSame(['max-width' => '800px'], $right['style']['desktop']);
        [$heading, $middle] = $left['children'];
        self::assertSame('300px', $heading['style']['desktop']['width']);
        self::assertArrayNotHasKey('style', $middle, 'One inside fills its parent, as layout.css draws it.');
        $grid = $middle['children'][1];
        self::assertSame(['align-items' => 'flex-start', 'grid-template-columns' => 'repeat(4,minmax(0,1fr))'], $grid['style']['desktop']);
        self::assertSame(['w3'], array_column($grid['children'], 'id'));
    }

    public function testAWidgetHiddenOnDesktopShowsElsewhere(): void
    {
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                [
                    'id' => 'w', 'elType' => 'widget', 'widgetType' => 'heading',
                    'settings' => ['title' => 'A', 'hide_desktop' => 'hidden-desktop'],
                ],
            ]],
        ]]]);

        self::assertSame(
            // Hidden on desktop, shown on the rest; coloured as the kit colours headings by default.
            [
                'desktop' => ['display' => 'none', 'title.color' => 'var(--l-c-primary)'],
                'tablet' => ['display' => 'block'],
                'mobile' => ['display' => 'block'],
            ],
            $layout['sections'][0]['children'][0]['children'][0]['style'],
        );
    }

    public function testPopupLinksOpenAndCloseTheirPopup(): void
    {
        $converter = new Elementor(static fn (int $id): ?array => null, [], [], 'https://old.example.com/');
        $button = static fn (string $settings): array => ['id' => 'b', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [
            'text' => 'x', '__dynamic__' => ['link' => '[elementor-tag id="x" name="popup" settings="' . rawurlencode($settings) . '"]'],
        ]];
        $layout = $converter->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $button('{"popup":"2408"}'),
                $button('{"action":"close"}'),
                $button('{"action":"close","do_not_show_again":"yes"}'),
            ]],
        ]]]);

        self::assertSame(
            ['#elementor-popup-2408', '#popup-close', '#popup-never'],
            array_map(static fn (array $block): string => $block['content']['url'], $layout['sections'][0]['children'][0]['children']),
        );
    }

    public function testWhatTheDotifyTrialFoundComesAcross(): void
    {
        $converter = new Elementor(static fn (int $id): ?array => null, ['accent' => '#61CE70'], [], 'https://old.example.com/');
        $tag = '[elementor-tag id="x" name="internal-url" settings="' . rawurlencode('{"type":"post","post_id":"198"}') . '"]';
        $layout = $converter->layout([['id' => 's', 'elType' => 'section', 'settings' => ['content_position' => 'middle'], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'b', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => ['text' => 'Więcej', '__dynamic__' => [
                    'link' => $tag,
                ]]],
                ['id' => 'i', 'elType' => 'widget', 'widgetType' => 'image', 'settings' => [
                    'object-fit' => 'cover', 'image_box_shadow_box_shadow_type' => 'yes',
                    'image_box_shadow_box_shadow' => [
                        'horizontal' => 0, 'vertical' => 10, 'blur' => 30, 'spread' => 0, 'color' => 'rgba(0,0,0,0.2)',
                    ],
                ]],
            ]],
        ]]]);

        $column = $layout['sections'][0]['children'][0];
        self::assertSame(['align-content' => 'center'], $column['style']['desktop'], 'The section centres what its columns hold.');
        [$button, $image] = $column['children'];
        // A dynamic link to an entry, for the import to point here.
        self::assertSame('https://old.example.com/?p=198', $button['content']['url']);
        self::assertSame('#ffffff', $button['style']['desktop']['link.color'], 'Elementor\'s default button text.');
        $expected = ['img.box-shadow' => '0px 10px 30px 0px rgba(0,0,0,0.2)', 'img.object-fit' => 'cover'];
        self::assertSame($expected, $image['style']['desktop']);
    }

    public function testAGradientWhoseSecondColourIsClearedDrawsTheFirstAlone(): void
    {
        $layout = self::converter()->layout([['id' => 'a', 'elType' => 'section', 'settings' => [
            'background_overlay_background' => 'gradient', 'background_overlay_color' => '#000000',
            'background_overlay_color_b' => '', 'background_overlay_gradient_type' => 'radial',
            'background_overlay_opacity' => ['size' => 0.25],
        ], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'e', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [
                    'text' => 'Go', 'background_background' => 'gradient', 'background_color' => '#8A49A1', 'background_color_b' => '',
                ]],
            ]],
        ]]]);

        $overlay = $layout['sections'][0]['style']['desktop']['overlay.background-image'];
        self::assertSame('radial-gradient(at center center, #000000 0%, #000000 100%)', $overlay);
        self::assertStringNotContainsString('#f2295b', $overlay);
        $button = $layout['sections'][0]['children'][0]['children'][0]['style']['desktop']['link.background-image'];
        self::assertSame('linear-gradient(180deg, #8A49A1 0%, #8A49A1 100%)', $button);
    }

    public function testAColumnKeepsTheOverlayOverItsBackground(): void
    {
        $layout = self::converter()->layout([['id' => 'a', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [
                'background_background' => 'classic', 'background_overlay_background' => 'classic',
                'background_overlay_opacity' => ['unit' => 'px', 'size' => 0.63],
                '__globals__' => ['background_overlay_color' => 'globals/colors?id=secondary'],
            ], 'elements' => []],
        ]]]);

        $style = $layout['sections'][0]['children'][0]['style']['desktop'];
        self::assertSame(
            ['var(--l-c-secondary)', '0.63'],
            [$style['overlay.background-color'] ?? null, $style['overlay.opacity'] ?? null],
        );
    }

    public function testAColumnsDividerCanGoOnPhones(): void
    {
        $box = static fn (string $right): array => ['unit' => 'px', 'top' => '0', 'right' => $right, 'bottom' => '0', 'left' => '0'];
        $layout = self::converter()->layout([['id' => 'a', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [
                'border_border' => 'solid', 'border_width' => $box('3'), 'border_width_mobile' => $box('0'),
                'border_radius_tablet' => $box('8'),
            ], 'elements' => []],
        ]]]);

        $style = $layout['sections'][0]['children'][0]['style'];
        self::assertSame(
            ['0px 3px 0px 0px', '0px 0px 0px 0px', '0px 8px 0px 0px'],
            [$style['desktop']['border-width'] ?? null, $style['mobile']['border-width'] ?? null, $style['tablet']['border-radius'] ?? ''],
        );
    }

    public function testAJustifiedButtonFillsItsColumnOnThatDevice(): void
    {
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'b', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [
                    'text' => 'Odezwij się!', 'align' => 'justify', 'align_tablet' => 'center', 'align_mobile' => 'justify',
                ]],
                ['id' => 'p', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => ['text' => 'Plain', 'align' => 'right']],
            ]],
        ]]]);

        [$justified, $plain] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame('100%', $justified['style']['desktop']['link.width']);
        self::assertSame('auto', $justified['style']['tablet']['link.width']);
        self::assertSame('100%', $justified['style']['mobile']['link.width']);
        self::assertArrayNotHasKey('link.width', $plain['style']['desktop']);
    }

    public function testAButtonTakesTheFontSizeOfItsSizeUnlessItsTypographySetsOne(): void
    {
        $size = static function (array $settings): ?string {
            $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
                ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                    ['id' => 'b', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => ['text' => 'Go'] + $settings],
                ]],
            ]]]);

            return $layout['sections'][0]['children'][0]['children'][0]['style']['desktop']['link.font-size'] ?? null;
        };

        self::assertSame('15px', $size([]), 'Small unless set.');
        self::assertSame('13px', $size(['size' => 'xs']));
        self::assertSame('18px', $size(['size' => 'lg']));
        self::assertSame('20px', $size(['size' => 'xl']));
        self::assertSame('22px', $size([
            'size' => 'lg', 'typography_typography' => 'custom', 'typography_font_size' => ['unit' => 'px', 'size' => 22],
        ]));
    }

    public function testAButtonKeepsItsIconWhereverItComesFrom(): void
    {
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'a', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [
                    'text' => 'Odezwij się!',
                    'selected_icon' => ['value' => ['url' => 'https://bvlab.pl/road.svg', 'id' => 9], 'library' => 'svg'],
                ]],
                ['id' => 'b', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [
                    'text' => 'Zadzwoń', 'selected_icon' => ['value' => 'fas fa-phone-alt', 'library' => 'fa-solid'],
                    'icon_align' => 'right', 'icon_indent' => ['unit' => 'px', 'size' => 12],
                ]],
                ['id' => 'n', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => ['text' => 'Bez ikony']],
            ]],
        ]]]);

        [$uploaded, $named, $none] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(['media:4', 'left'], [$uploaded['content']['icon'], $uploaded['content']['position']], 'The imported media file.');
        self::assertArrayNotHasKey('link.gap', $uploaded['style']['desktop']);
        self::assertSame(Icons::fromFontAwesome('fas fa-phone-alt'), $named['content']['icon']);
        self::assertSame('right', $named['content']['position']);
        self::assertSame('12px', $named['style']['desktop']['link.gap']);
        self::assertSame('', $none['content']['icon'], 'No icon is not the default star.');
    }

    public function testASectionCentresItsContentUnlessItsPositionSaysOtherwise(): void
    {
        $position = static function (array $settings): ?string {
            $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => $settings, 'elements' => [
                ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                    ['id' => 'h', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => ['title' => 'Hosting']],
                ]],
            ]]]);

            return $layout['sections'][0]['children'][0]['style']['desktop']['align-content'] ?? null;
        };

        self::assertSame('center', $position([]), 'Elementor\'s default is the middle.');
        self::assertSame('flex-start', $position(['content_position' => 'top']));
        self::assertSame('flex-end', $position(['content_position' => 'bottom']));
    }

    public function testThePostsWidgetCountsByItsSkin(): void
    {
        $posts = static fn (array $settings): array
            => ['id' => 'p', 'elType' => 'widget', 'widgetType' => 'posts', 'settings' => $settings];
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $posts(['_skin' => 'cards', 'cards_posts_per_page' => 4, 'classic_posts_per_page' => 9]),
                $posts(['classic_posts_per_page' => 2]),
                $posts([]),
            ]],
        ]]]);

        $blocks = $layout['sections'][0]['children'][0]['children'];
        $counts = array_map(static fn (array $block): int => $block['content']['count'], $blocks);
        self::assertSame([4, 2, 6], $counts, 'The count of the skin in use, else Elementor\'s 6.');
    }

    public function testPostCardsKeepTheirLookColumnsAndCategory(): void
    {
        $category = static fn (int $id): ?int => [8 => 31, 5 => 32][$id] ?? null;
        $converter = new Elementor(static fn (int $id): ?array => null, category: $category);
        $posts = static fn (string $id, array $settings): array
            => ['id' => $id, 'elType' => 'widget', 'widgetType' => 'posts', 'settings' => $settings];
        $layout = $converter->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                // starawiara.org's news.
                $posts('a', [
                    '_skin' => 'cards', 'cards_columns' => '4', 'cards_posts_per_page' => 4, 'cards_show_excerpt' => '',
                    'cards_meta_data' => [], 'cards_read_more_text' => 'Sprawdź »', 'posts_include' => ['terms'],
                    'posts_include_term_ids' => ['8'], 'cards_alignment' => 'center',
                    // A site's articles without its reviews; a category that did not come in is dropped.
                    'posts_exclude' => ['terms'], 'posts_exclude_term_ids' => ['5', '77'],
                    'cards_card_border_radius' => ['unit' => 'px', 'size' => 5, 'sizes' => []],
                    // dotify.biz's badge.
                    'cards_badge_bg_color' => '#B41618', 'cards_badge_radius' => ['unit' => 'px', 'size' => 15, 'sizes' => []],
                    // Tall cards, square on phones.
                    'cards_item_ratio' => ['unit' => 'px', 'size' => 1.45, 'sizes' => []],
                    'cards_item_ratio_mobile' => ['unit' => 'px', 'size' => 1, 'sizes' => []],
                ]),
                $posts('b', [
                    'classic_show_read_more' => '', 'classic_thumbnail' => 'none', 'posts_include' => ['terms'],
                    'posts_include_term_ids' => ['9'], 'posts_post_type' => 'wydarzenie', 'posts_orderby' => 'rand',
                ]),
            ]],
        ]]]);

        [$cards, $classic] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame([
            'count' => 4, 'category' => 31, 'look' => 'card', 'image' => true, 'date' => false, 'excerpt' => false, 'badge' => true,
            'author' => false, 'format' => 'long', 'more' => 'Sprawdź »', 'tag' => 'h3', 'type' => 'post', 'order' => 'newest',
            'leave' => [32],
        ], $cards['content']);
        $badge = [$cards['style']['desktop']['badge.background-color'] ?? null, $cards['style']['desktop']['badge.border-radius'] ?? null];
        self::assertSame(['#B41618', '15px'], $badge, 'Elementor shows the category badge on cards unless turned off.');
        self::assertSame('repeat(4,minmax(0,1fr))', $cards['style']['desktop']['grid.grid-template-columns']);
        self::assertSame('repeat(2,minmax(0,1fr))', $cards['style']['tablet']['grid.grid-template-columns']);
        self::assertSame('repeat(1,minmax(0,1fr))', $cards['style']['mobile']['grid.grid-template-columns']);
        self::assertSame(['5px', 'center'], [$cards['style']['desktop']['card.border-radius'], $cards['style']['desktop']['text-align']]);
        $shape = [$cards['style']['desktop']['image.aspect-ratio'] ?? null, $cards['style']['mobile']['image.aspect-ratio'] ?? null];
        self::assertSame(['2 / 3', '1 / 1'], $shape, 'An image 1.45 times as tall as it is wide is nearest to 2:3.');
        self::assertSame([null, 'plain', false, true, true, '', false], [
            $classic['content']['category'], $classic['content']['look'], $classic['content']['image'], $classic['content']['date'],
            $classic['content']['excerpt'], $classic['content']['more'], $classic['content']['badge'],
        ], 'A category that did not come in lists all posts.');
        self::assertSame('wydarzenie', $classic['content']['type'], 'Events, as their content type.');
        self::assertSame('random', $classic['content']['order']);
        self::assertSame([], $converter->missing);
    }

    public function testAListOfPostsWritesItsDatesAsTheOldSiteDid(): void
    {
        $format = static function (string $dates): string {
            $layout = (new Elementor(static fn (int $id): ?array => null, dates: $dates))->layout([['id' => 's', 'elType' => 'section',
                'settings' => [], 'elements' => [['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                    ['id' => 'p', 'elType' => 'widget', 'widgetType' => 'posts', 'settings' => []],
                ]]]]]);

            return $layout['sections'][0]['children'][0]['children'][0]['content']['format'];
        };

        self::assertSame(['iso', 'short', 'long', 'long', 'short'], [$format('Y-m-d'), $format('d.m.Y'), $format('j F Y'),
            $format(''), $format('\\F\\r\\o\\m d/m/Y')], 'An escaped letter is written as it is, not as a month.');
    }

    public function testACardsBadgeTakesTheKitsAccentUnlessItSetsItsOwn(): void
    {
        $converter = new Elementor(static fn (int $id): ?array => null, ['accent' => '#093B70']);
        $layout = $converter->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'p', 'elType' => 'widget', 'widgetType' => 'posts', 'settings' => ['_skin' => 'cards']],
            ]],
        ]]]);

        $cards = $layout['sections'][0]['children'][0]['children'][0];
        self::assertSame('var(--l-c-accent)', $cards['style']['desktop']['badge.background-color'] ?? null);
    }

    public function testANavMenuShowsTheOldSitesMenuAndSectionsForSignedInVisitorsStayOut(): void
    {
        $nav = static fn (string $id, string $menu): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => 'nav-menu',
            'settings' => ['menu' => $menu, 'align_items' => 'center', 'dropdown' => 'mobile', 'color_menu_item' => '#222222'],
        ];
        $section = static fn (string $id, array $logic, array $widgets): array => [
            'id' => $id, 'elType' => 'section', 'settings' => $logic,
            'elements' => [['id' => $id . 'c', 'elType' => 'column', 'settings' => [], 'elements' => $widgets]],
        ];
        $layout = self::converter()->layout([
            $section('guests', [
                'eael_cl_enable' => 'yes', 'eael_cl_logics' => [['_id' => 'a', 'login_status_operand' => 'not_logged_in']],
            ], [$nav('n1', 'main')]),
            // Shown to signed-in visitors only, the default logic.
            $section('members', ['eael_cl_enable' => 'yes', 'eael_cl_logics' => [['_id' => 'b']]], [$nav('n2', 'main-logged')]),
            $section('always', ['eael_cl_logics' => [['_id' => 'c']]], [$nav('n3', 'Stopka 2025')]),
        ]);

        self::assertSame(['guests', 'always'], array_column($layout['sections'], 'id'));
        $menu = $layout['sections'][0]['children'][0]['children'][0];
        self::assertSame(['menu' => 'main', 'layout' => 'horizontal', 'toggle' => 'mobile'], $menu['content']);
        self::assertSame('center', $menu['style']['desktop']['list.justify-content']);
        self::assertSame('#222222', $menu['style']['desktop']['link.color']);
        self::assertSame('var(--l-c-accent)', $menu['style']['desktop']['link:hover.color'], 'Elementor\'s default: the accent.');
        $other = $layout['sections'][1]['children'][0]['children'][0];
        self::assertSame('stopka-2025', $other['content']['menu'], 'The key the import gives it.');
    }

    public function testTheSiteLogoKeepsItsSize(): void
    {
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [[
                'id' => 'l', 'elType' => 'widget', 'widgetType' => 'theme-site-logo',
                'settings' => ['align' => 'left', 'width' => ['unit' => 'px', 'size' => 180], 'image' => ['id' => 7]],
            ]]],
        ]]]);

        $logo = $layout['sections'][0]['children'][0]['children'][0];
        self::assertSame(['site-logo', []], [$logo['type'], $logo['content']]);
        self::assertSame(['img.width' => '180px', 'text-align' => 'left'], $logo['style']['desktop']);
    }

    public function testSocialIconsKeepTheirNetworksAndColours(): void
    {
        $icon = static fn (string $icon, string $url, array $more = []): array => [
            'social_icon' => ['value' => $icon, 'library' => 'fa-brands'], 'link' => ['url' => $url, 'is_external' => 'true'],
        ] + $more;
        $own = ['item_icon_color' => 'custom', '__globals__' => ['item_icon_primary_color' => 'globals/colors?id=secondary']];
        $widget = static fn (string $id, array $settings): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => 'social-icons', 'settings' => $settings,
        ];
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('a', ['shape' => 'circle', 'align' => 'left', 'social_icon_list' => [
                    $icon('fab fa-facebook', 'https://www.facebook.com/groups/asatru', $own),
                    $icon('fas fa-link', 'discord.gg/C5fez7nu', $own),
                    $icon('fas fa-star', 'https://youtu.be/abc', $own),
                    $icon('fas fa-envelope', 'javascript:alert(1)', $own),
                ]]),
                $widget('b', [
                    'icon_color' => 'custom', '__globals__' => ['icon_primary_color' => 'globals/colors?id=accent'],
                    'icon_size' => ['unit' => 'px', 'size' => 18], 'social_icon_list' => [
                        $icon('fab fa-x-twitter', 'https://x.com/lumos', $own), $icon('fab fa-instagram', 'https://instagram.com/lumos'),
                    ],
                ]),
                ['id' => 'm', 'elType' => 'widget', 'widgetType' => 'menu-anchor', 'settings' => ['anchor' => 'etyka']],
            ]],
        ]]]);

        [$first, $second, $anchor] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(['social', ['items' => [
            ['network' => 'facebook', 'url' => 'https://www.facebook.com/groups/asatru'],
            ['network' => 'link', 'url' => 'http://discord.gg/C5fez7nu'],
            ['network' => 'youtube', 'url' => 'https://youtu.be/abc'],
            ['network' => 'email', 'url' => ''],
        ], 'site' => false]], [$first['type'], $first['content']], 'Without a scheme, an address on the web, as WordPress printed it.');
        self::assertSame(
            ['icon.background-color' => 'var(--l-c-secondary)', 'icon.border-radius' => '50%', 'list.justify-content' => 'flex-start'],
            $first['style']['desktop'],
            'The colour every icon sets for itself.',
        );
        self::assertSame(['x', 'instagram'], array_column($second['content']['items'], 'network'));
        self::assertSame(
            ['icon.background-color' => 'var(--l-c-accent)', 'icon.font-size' => '18px', 'list.justify-content' => 'center'],
            $second['style']['desktop'],
            'Icons that differ take the widget\'s colour; Elementor centres them.',
        );
        self::assertSame(['anchor', ['anchor' => 'etyka']], [$anchor['type'], $anchor['content']]);
        self::assertSame($layout, Layout::clean($layout, null, true, true, self::images(...)));
    }

    public function testIconsAndBoxesKeepTheirLook(): void
    {
        $widget = static fn (string $id, string $type, array $settings): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings,
        ];
        $converter = self::converter();
        $layout = $converter->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('i', 'icon', [
                    'selected_icon' => ['value' => 'fas fa-phone-alt', 'library' => 'fa-solid'], 'view' => 'stacked',
                    'shape' => 'square', 'primary_color' => '#112233', 'size' => ['unit' => 'px', 'size' => 40],
                    'link' => ['url' => '/kontakt'], 'align' => 'left',
                ]),
                $widget('b', 'icon-box', [
                    'selected_icon' => ['value' => ['id' => 9, 'url' => 'https://bvlab.pl/road.svg'], 'library' => 'svg'],
                    'position' => 'inline-start', 'content_vertical_alignment' => 'middle', 'icon_space' => ['unit' => 'px', 'size' => 20],
                    'title_text' => 'Badania', 'description_text' => "Linia 1\nLinia 2", 'title_size' => 'h4',
                    'link' => ['url' => 'https://bvlab.pl/x'],
                ]),
                $widget('w', 'icon-box', [
                    'selected_icon' => ['value' => 'fab fa-whatsapp', 'library' => 'fa-brands'], 'title_text' => 'Napisz',
                ]),
                $widget('m', 'image-box', [
                    'image' => ['id' => 7], 'title_text' => 'Zespół', 'position' => 'right', 'image_size' => ['unit' => '%', 'size' => 40],
                ]),
            ]],
        ]]]);

        [$icon, $box, $unknown, $image] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(['icon', ['icon' => 'phone-solid', 'url' => '/kontakt']], [$icon['type'], $icon['content']]);
        self::assertSame(
            [
                'icon.background-color' => '#112233', 'icon.color' => '#ffffff', 'icon.font-size' => '40px', 'icon.padding' => '0.5em',
                'text-align' => 'left',
            ],
            $icon['style']['desktop'],
            'Stacked: on the primary colour, padded, square as its shape says.',
        );
        self::assertSame(
            [
                'icon' => 'media:4', 'url' => 'https://bvlab.pl/x', 'title' => 'Badania', 'text' => 'Linia 1<br>Linia 2', 'tag' => 'h4',
                'position' => 'left',
            ],
            $box['content'],
            'An uploaded SVG; Elementor\'s logical inline-start is the left.',
        );
        self::assertSame('center', $box['style']['desktop']['box.align-items']);
        self::assertSame('20px', $box['style']['desktop']['box.gap']);
        self::assertSame('var(--l-c-primary)', $box['style']['desktop']['icon.color'], 'The kit\'s primary colour.');
        self::assertSame(Icons::FALLBACK, $unknown['content']['icon']);
        self::assertSame(1, $converter->missing['icon-box: fab fa-whatsapp'], 'Reported with the widgets.');
        self::assertSame(
            ['media' => 3] + self::HERO
                + ['alt' => 'Biuro', 'url' => '', 'title' => 'Zespół', 'text' => '', 'tag' => 'h3', 'position' => 'right'],
            $image['content'],
        );
        self::assertSame('40%', $image['style']['desktop']['media.width']);
        self::assertSame($layout, Layout::clean($layout, null, true, true, self::images(...)));
    }

    public function testValuesLumosCannotDrawAreLeftOut(): void
    {
        $layout = self::converter()->layout([[
            'id' => 's', 'elType' => 'section',
            'settings' => ['background_background' => 'classic', 'background_color' => 'red;}body{display:none'],
            'elements' => [['id' => 'c', 'elType' => 'column', 'settings' => ['_column_size' => 100], 'elements' => [
                [
                    'id' => 'w', 'elType' => 'widget', 'widgetType' => 'heading',
                    'settings' => ['title' => 'A', 'title_color' => 'url(javascript:alert(1))'],
                ],
            ]]],
        ]]);

        self::assertSame($layout, Layout::clean($layout, null, true, true, self::images(...)));
        self::assertArrayNotHasKey('style', $layout['sections'][0]);
        self::assertArrayNotHasKey('style', $layout['sections'][0]['children'][0]['children'][0]);
    }

    /** @return array<string, mixed> a section as Elementor stores one: two columns of the widgets Lumos has, and one it lacks, twice */
    private static function section(): array
    {
        $widget = static fn (string $id, string $type, array $settings = []): array
            => ['id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings];
        $px = static fn (int $size): array => ['unit' => 'px', 'size' => $size];
        $sides = static fn (string $top, string $right, string $bottom, string $left): array
            => ['unit' => 'px', 'top' => $top, 'right' => $right, 'bottom' => $bottom, 'left' => $left];

        return [
            'id' => '4a1b2c3', 'elType' => 'section',
            'settings' => [
                'gap' => 'wide', 'height' => 'min-height', 'custom_height' => ['unit' => 'vh', 'size' => 60], 'column_position' => 'middle',
                'padding' => $sides('80', '0', '80', '0'), 'padding_mobile' => $sides('40', '', '40', ''),
                'background_background' => 'classic', '__globals__' => ['background_color' => 'globals/colors?id=secondary'],
                'background_image' => ['id' => 7, 'url' => 'https://old.example.com/hero.jpg'], 'background_size' => 'cover',
                'hide_mobile' => 'hidden-mobile',
            ],
            'elements' => [
                [
                    'id' => '5d6e7f8', 'elType' => 'column',
                    'settings' => ['_column_size' => 50, '_inline_size' => 58.333, '_inline_size_tablet' => 100],
                    'elements' => [
                        $widget('aa11', 'heading', [
                            'title' => 'Kim <em>jesteśmy</em>', 'header_size' => 'h1', 'align' => 'center',
                            'link' => ['url' => 'https://old.example.com/o-nas/'],
                            'typography_typography' => 'custom',
                            'typography_font_size' => $px(48), 'typography_font_size_mobile' => $px(28),
                            'typography_line_height' => ['unit' => '', 'size' => 1.2],
                            '__globals__' => ['title_color' => 'globals/colors?id=primary'],
                        ]),
                        $widget('aa12', 'text-editor', [
                            'editor' => '<p>Robimy <strong>IT</strong>.</p>', 'text_color' => '#333333',
                            '__globals__' => ['typography_typography' => 'globals/typography?id=text'],
                        ]),
                        $widget('aa13', 'button', [
                            'text' => 'Napisz', 'link' => ['url' => '/kontakt/'], 'size' => 'md',
                            'border_radius' => $sides('30', '30', '30', '30'),
                        ]),
                        $widget('aa14', 'eael-adv-accordion'),
                        $widget('aa15', 'eael-adv-accordion'),
                    ],
                ],
                ['id' => '9a8b7c6', 'elType' => 'column', 'settings' => ['_column_size' => 50], 'elements' => [
                    $widget('bb21', 'image', [
                        'image' => ['id' => 7, 'url' => 'https://old.example.com/hero.jpg'], 'link_to' => 'file',
                        'width' => ['unit' => '%', 'size' => 80],
                    ]),
                    $widget('bb22', 'spacer', ['space' => $px(30)]),
                    $widget('bb23', 'divider', ['weight' => $px(2), 'color' => '#dddddd']),
                    $widget('bb24', 'counter', [
                        'starting_number' => 0, 'ending_number' => 1200, 'suffix' => '+', 'thousand_separator' => 'yes',
                        'title' => 'zgłoszeń',
                        'number_color' => '#b4610e',
                    ]),
                ]],
            ],
        ];
    }

    public function testAnIconListKeepsItsItemsAndColoursTheWholeItemOnHover(): void
    {
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'l', 'elType' => 'widget', 'widgetType' => 'icon-list', 'settings' => [
                    'icon_list' => [
                        [
                            'text' => 'Artykuły', 'selected_icon' => ['value' => 'fas fa-greater-than', 'library' => 'fa-solid'],
                            'link' => ['url' => '/artykuly'],
                        ],
                        ['text' => 'Bez ikony', 'selected_icon' => ['value' => '', 'library' => '']],
                    ],
                    'space_between' => ['unit' => 'px', 'size' => 9, 'sizes' => []],
                    'icon_color' => '#B41618', 'icon_color_hover' => '#211F60',
                    '__globals__' => ['icon_color_hover' => 'globals/colors?id=accent', 'icon_color' => ''],
                ]],
                ['id' => 'm', 'elType' => 'widget', 'widgetType' => 'icon-list', 'settings' => [
                    'view' => 'inline', 'icon_align' => 'center', 'text_indent' => ['unit' => 'px', 'size' => 12],
                ]],
            ]],
        ]]]);

        [$list, $across] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(['icon-list', ['items' => [
            ['icon' => 'chevron-right-solid', 'text' => 'Artykuły', 'url' => '/artykuly'],
            ['icon' => '', 'text' => 'Bez ikony', 'url' => ''],
        ], 'layout' => 'vertical']], [$list['type'], $list['content']]);
        self::assertSame(
            [
                'icon.color' => '#B41618', 'icon:hover.color' => 'var(--l-c-accent)', 'list.gap' => '9px',
                'text.color' => 'var(--l-c-secondary)',
                'text.font-family' => '"Roboto"', 'text.font-weight' => '400',
            ],
            $list['style']['desktop'],
            'The kit\'s accent on hover; the text in the kit\'s secondary colour and text style, as Elementor draws it.',
        );
        self::assertSame(['items' => [], 'layout' => 'horizontal'], $across['content']);
        self::assertSame('center', $across['style']['desktop']['list.justify-content']);
        self::assertSame('12px', $across['style']['desktop']['item.gap']);
        self::assertSame('var(--l-c-primary)', $across['style']['desktop']['icon.color'], 'The kit\'s primary colour.');
    }

    public function testPostInfoKeepsItsFactsAndTheirIcons(): void
    {
        $converter = self::converter();
        $layout = $converter->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'i', 'elType' => 'widget', 'widgetType' => 'post-info', 'settings' => [
                    'icon_list' => [
                        ['type' => 'author', 'selected_icon' => ['value' => 'far fa-user-circle', 'library' => 'fa-regular']],
                        ['selected_icon' => ['value' => 'fas fa-star', 'library' => 'fa-solid'], 'text_prefix' => 'Dnia'],
                        ['type' => 'comments'],
                        ['type' => 'terms', 'taxonomy' => 'post_tag', 'show_icon' => 'none'],
                        [
                            'type' => 'custom', 'show_icon' => 'custom', 'selected_icon' => ['value' => 'fas fa-star'],
                            'custom_text' => 'Hej',
                        ],
                        ['type' => 'custom', '__dynamic__' => ['custom_text' => '[elementor-tag id="" name="post-custom-field" '
                            . 'settings="%7B%22key%22%3A%22ppma_authors_name%22%7D"]']],
                    ],
                    'view' => 'traditional',
                    '__globals__' => ['icon_color' => 'globals/colors?id=accent'],
                ]],
            ]],
        ]]]);

        $info = $layout['sections'][0]['children'][0]['children'][0];
        self::assertSame(['post-info', ['items' => [
            ['type' => 'author', 'icon' => 'user-circle', 'before' => '', 'taxonomy' => 'category', 'text' => ''],
            ['type' => 'date', 'icon' => 'calendar-solid', 'before' => 'Dnia', 'taxonomy' => 'category', 'text' => ''],
            ['type' => 'terms', 'icon' => '', 'before' => '', 'taxonomy' => 'tag', 'text' => ''],
            ['type' => 'custom', 'icon' => 'star-solid', 'before' => '', 'taxonomy' => 'category', 'text' => 'Hej'],
            ['type' => 'author', 'icon' => 'user-circle', 'before' => '', 'taxonomy' => 'category', 'text' => ''],
        ], 'layout' => 'vertical']], [$info['type'], $info['content']], 'Each fact with its kind\'s icon unless it chose another.');
        self::assertSame('var(--l-c-accent)', $info['style']['desktop']['icon.color']);
        self::assertSame('var(--l-c-secondary)', $info['style']['desktop']['text.color'], 'Styled as an icon list.');
        self::assertSame(1, $converter->missing['post-info: comments'], 'Comments have no place in Lumos.');
    }

    public function testPostNavigationKeepsItsLabelsAndStaysInTheCategory(): void
    {
        $widget = static fn (string $id, array $settings): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => 'post-navigation', 'settings' => $settings,
        ];
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('n', [
                    'prev_label' => 'Poprzedni artykuł', 'next_label' => 'Następny artykuł', 'in_same_term' => ['post'],
                    'post_taxonomy' => 'category', 'arrow_size' => ['unit' => 'px', 'size' => 24],
                    '__globals__' => ['arrow_hover_color' => 'globals/colors?id=accent'],
                ]),
                $widget('o', ['show_label' => '', 'show_arrow' => '', 'show_borders' => '', 'in_same_term' => ['page']]),
            ]],
        ]]]);

        [$labelled, $plain] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(['post-navigation', [
            'previous' => 'Poprzedni artykuł', 'next' => 'Następny artykuł', 'titles' => true, 'arrows' => true, 'category' => true,
        ]], [$labelled['type'], $labelled['content']]);
        self::assertSame(
            [
                'arrow.font-size' => '24px', 'arrow:hover.color' => 'var(--l-c-accent)', 'label.color' => 'var(--l-c-primary)',
                'title.color' => 'var(--l-c-secondary)',
            ],
            $labelled['style']['desktop'],
            'The label in the kit\'s primary colour, the title in its secondary colour.',
        );
        self::assertSame(['previous' => '', 'next' => '', 'titles' => true, 'arrows' => false, 'category' => false], $plain['content']);
        self::assertSame('none', $plain['style']['desktop']['separator.display'], 'No line between them.');
    }

    public function testImageCarouselsKeepTheirImagesSlidesAndNavigation(): void
    {
        $widget = static fn (string $id, array $settings): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => 'image-carousel', 'settings' => $settings,
        ];
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('a', [
                    'carousel' => [['id' => 7], ['id' => 99], ['id' => 9]], 'slides_to_show' => '4', 'navigation' => 'arrows',
                    'autoplay_speed' => 3000, 'infinite' => '', 'image_spacing' => 'custom',
                    'image_spacing_custom' => ['unit' => 'px', 'size' => 30], 'arrows_color' => '#ffffff',
                ]),
                $widget('b', ['carousel' => [['id' => 9]], 'autoplay' => '', 'navigation' => 'dots']),
            ]],
        ]]]);

        [$first, $second] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(['carousel', [
            'images' => [['media' => 3, 'alt' => 'Biuro'], ['media' => 4, 'alt' => '']], 'arrows' => true, 'dots' => false,
            'autoplay' => true, 'delay' => 3000, 'loop' => false,
        ]], [$first['type'], $first['content']], 'An image gone from the library is left out.');
        self::assertSame(
            ['arrow.color' => '#ffffff', 'slide.padding' => '0 15px', 'slide.width' => '25%', 'track.margin' => '0 -15px'],
            $first['style']['desktop'],
        );
        self::assertSame(
            ['50%', '100%'],
            [$first['style']['tablet']['slide.width'], $first['style']['mobile']['slide.width']],
            'Elementor\'s two and one.',
        );
        self::assertSame([false, true, false], [$second['content']['arrows'], $second['content']['dots'], $second['content']['autoplay']]);
        self::assertArrayNotHasKey('style', $second, 'Three to a row, as the base style draws it.');
    }

    public function testEssentialAddonsPostGridsComeAcrossAsPosts(): void
    {
        $widget = static fn (string $id, array $settings): array
            => ['id' => $id, 'elType' => 'widget', 'widgetType' => 'eael-post-grid', 'settings' => $settings];
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('a', [
                    'post_type' => 'wydarzenie', 'posts_per_page' => '8', 'eael_post_grid_columns' => 'eael-col-4',
                    'eael_post_grid_columns_tablet' => '3', 'eael_show_image' => '', 'eael_show_excerpt' => '',
                    'read_more_button_text' => 'Czytaj', 'title_tag' => 'h4', 'orderby' => 'date', 'order' => 'asc',
                ]),
                $widget('b', ['eael_show_meta' => '', 'eael_show_read_more_button' => '']),
            ]],
        ]]]);

        [$first, $second] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame([
            'count' => 8, 'category' => null, 'look' => 'card', 'image' => false, 'date' => true, 'excerpt' => false, 'badge' => false,
            'author' => true, 'format' => 'long', 'more' => 'Czytaj', 'tag' => 'h4', 'type' => 'wydarzenie', 'order' => 'oldest',
        ], $first['content']);
        self::assertSame(
            ['repeat(4,minmax(0,1fr))', 'repeat(3,minmax(0,1fr))', 'repeat(1,minmax(0,1fr))'],
            array_map(
                static fn (string $device): string => $first['style'][$device]['grid.grid-template-columns'],
                ['desktop', 'tablet', 'mobile'],
            ),
        );
        self::assertSame(
            [4, false, false, false, ''],
            array_values(array_intersect_key($second['content'], array_flip(['count', 'date', 'author', 'badge', 'more']))),
        );
        self::assertSame('repeat(2,minmax(0,1fr))', $second['style']['tablet']['grid.grid-template-columns'], 'Two on a tablet.');
    }

    public function testTablesOfContentsKeepTheirTitleLevelsAndMarkers(): void
    {
        $widget = static fn (string $id, array $settings): array
            => ['id' => $id, 'elType' => 'widget', 'widgetType' => 'table-of-contents', 'settings' => $settings];
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('a', ['title' => 'Spis treści', 'headings_by_tags' => ['h3', 'h2', 'h9'],
                    'marker_view' => 'bullets', 'container' => '.article-body']),
                $widget('b', []),
            ]],
        ]]]);

        [$first, $second] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(
            ['toc', ['title' => 'Spis treści', 'levels' => [2, 3], 'numbers' => false, 'scope' => 'content']],
            [$first['type'], $first['content']],
        );
        self::assertSame(
            ['title' => 'Table of Contents', 'levels' => [2, 3, 4, 5, 6], 'numbers' => true, 'scope' => ''],
            $second['content'],
            'Elementor\'s own title, h2 to h6 and numbers.',
        );
    }

    public function testASitemapKeepsItsListsTheirOrderAndColumns(): void
    {
        $widget = static fn (string $id, array $settings): array
            => ['id' => $id, 'elType' => 'widget', 'widgetType' => 'sitemap', 'settings' => $settings];
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('a', ['sitemap_columns' => '2', 'sitemap_title_tag' => 'h3', 'sitemap_items' => [
                    [
                        'sitemap_title' => 'Wpisy', 'sitemap_source_post_type' => 'post', 'sitemap_orderby_post_type' => 'post_title',
                        'sitemap_order' => 'asc',
                    ],
                    [
                        'sitemap_type' => 'taxonomy', 'sitemap_source_taxonomy' => 'post_tag', 'sitemap_hide_empty' => '',
                        'sitemap_order' => 'asc',
                    ],
                    ['sitemap_source_post_type' => 'product', 'sitemap_title' => 'Sklep'],
                ]]),
                $widget('b', []),
            ]],
        ]]]);

        [$first, $second] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(['sitemap', [
            'sections' => [
                ['source' => 'post', 'title' => 'Wpisy', 'order' => 'az', 'empty' => false],
                ['source' => 'tag', 'title' => '', 'order' => 'az', 'empty' => true],
            ],
            'columns' => 2,
            'tag' => 'h3',
        ]], [$first['type'], $first['content']], 'A list of a type Lumos lacks is left out.');
        self::assertSame([
            'sections' => [
                ['source' => 'page', 'title' => 'Pages', 'order' => 'newest', 'empty' => false],
                ['source' => 'category', 'title' => 'Categories', 'order' => 'za', 'empty' => false],
            ],
            'columns' => 4,
            'tag' => 'h2',
        ], $second['content'], 'Elementor\'s two lists, newest pages and categories Z to A, in four columns.');
    }

    public function testPostCommentsAndTheAuthorBoxComeAcrossAsLumossOwn(): void
    {
        $widget = static fn (string $id, string $type): array
            => ['id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => []];
        $converter = self::converter();
        $layout = $converter->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('a', 'post-comments'), $widget('b', 'author-box'),
            ]],
        ]]]);

        $blocks = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(['post-comments', 'post-author'], array_column($blocks, 'type'));
        self::assertSame([], $converter->missing);
    }

    public function testMediaCarouselsComeAcrossAsCarouselsWithoutVideoSlides(): void
    {
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'm', 'elType' => 'widget', 'widgetType' => 'media-carousel', 'settings' => [
                    'slides' => [
                        ['type' => 'image', 'image' => ['id' => 7], 'image_link_to_type' => 'custom',
                            'image_link_to' => ['url' => '/oferta']],
                        ['type' => 'video', 'image' => ['id' => 9]],
                        ['type' => 'image', 'image' => ['id' => 99]],
                        ['type' => 'image', 'image' => ['id' => 9]],
                    ],
                    'slides_per_view' => '2', 'show_arrows' => '', 'autoplay_speed' => 4000, 'loop' => '',
                    'space_between' => ['unit' => 'px', 'size' => 20],
                ]],
            ]],
        ]]]);

        $block = $layout['sections'][0]['children'][0]['children'][0];
        self::assertSame(['carousel', [
            'images' => [['media' => 3, 'alt' => 'Biuro', 'url' => '/oferta'], ['media' => 4, 'alt' => '']], 'arrows' => false,
            'dots' => true, 'autoplay' => true, 'delay' => 4000, 'loop' => false,
        ]], [$block['type'], $block['content']]);
        self::assertSame(['slide.padding' => '0 10px', 'slide.width' => '50%', 'track.margin' => '0 -10px'], $block['style']['desktop']);
    }

    public function testEntranceAnimationsComeAcrossAsTheNearestOfLumoss(): void
    {
        $layout = self::converter()->layout([[
            'id' => 's', 'elType' => 'section', 'settings' => ['animation' => 'zoomInLeft', 'animation_duration' => 'slow'], 'elements' => [
                ['id' => 'c', 'elType' => 'column', 'settings' => ['animation' => 'pulse'], 'elements' => [
                    ['id' => 'h', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [
                        'title' => 'Witaj', '_animation' => 'fadeInUp', '_animation_mobile' => 'none', '_animation_delay' => 300,
                    ]],
                ]],
            ],
        ]]);

        $section = $layout['sections'][0];
        $desktop = $section['style']['desktop'];
        self::assertSame(['l-zoom-in', '2s'], [$desktop['animation-name'], $desktop['animation-duration']]);
        self::assertArrayNotHasKey('animation-name', $section['children'][0]['style']['desktop'], 'Attention seekers are left out.');
        $heading = $section['children'][0]['children'][0]['style'];
        self::assertSame(['l-fade-in-up', '300ms'], [$heading['desktop']['animation-name'], $heading['desktop']['animation-delay']]);
        self::assertSame('none', $heading['mobile']['animation-name']);
    }

    public function testGalleriesKeepTheirImagesColumnsAndLightbox(): void
    {
        $widget = static fn (string $id, string $type, array $settings): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings,
        ];
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('p', 'gallery', [
                    'gallery' => [['id' => 7, 'url' => 'https://starawiara.org/a.jpg'], ['id' => 99], ['id' => 9]],
                    'columns' => '3', 'gap' => ['unit' => 'px', 'size' => 4], 'columns_mobile' => '2',
                ]),
                $widget('m', 'gallery', [
                    'gallery_type' => 'multiple', 'gallery_layout' => 'masonry', 'link_to' => 'none',
                    'galleries' => [['multiple_gallery' => [['id' => 9]]], ['multiple_gallery' => [['id' => 7]]]],
                ]),
                $widget('b', 'image-gallery', ['wp_gallery' => [['id' => 7]], 'open_lightbox' => 'no']),
            ]],
        ]]]);

        [$pro, $masonry, $basic] = $layout['sections'][0]['children'][0]['children'];
        $office = ['media' => 3, 'alt' => 'Biuro'];
        $road = ['media' => 4, 'alt' => ''];
        $kept = ['gallery', ['images' => [$office, $road], 'lightbox' => true]];
        self::assertSame($kept, [$pro['type'], $pro['content']], 'An image gone from the library is left out.');
        self::assertSame(['grid.gap' => '4px', 'grid.grid-template-columns' => 'repeat(3,minmax(0,1fr))'], $pro['style']['desktop']);
        self::assertSame('repeat(2,minmax(0,1fr))', $pro['style']['tablet']['grid.grid-template-columns'], 'Elementor\'s two.');
        self::assertSame('repeat(2,minmax(0,1fr))', $pro['style']['mobile']['grid.grid-template-columns']);
        self::assertSame(['images' => [$road, $office], 'lightbox' => false], $masonry['content'], 'One gallery, no links.');
        self::assertSame(['img.aspect-ratio' => 'auto'], $masonry['style']['desktop'], 'Uncropped.');
        self::assertSame(['images' => [$office], 'lightbox' => false], $basic['content']);
        self::assertSame(['img.aspect-ratio' => '1 / 1'], $basic['style']['desktop'], 'Square, as WordPress\'s thumbnails.');
    }

    public function testAccordionsAndTogglesKeepTheirItemsAndIcons(): void
    {
        $widget = static fn (string $id, string $type, array $settings): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => $type, 'settings' => $settings,
        ];
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('a', 'accordion', ['tabs' => [
                    ['tab_title' => 'Jak dołączyć do Asatru?', 'tab_content' => '<p>W zakładce <strong>DOŁĄCZ</strong>.</p>'],
                ]]),
                $widget('t', 'toggle', [
                    'tabs' => [['tab_title' => 'Pytanie']], 'icon_align' => 'right', 'title_html_tag' => 'h3',
                    'selected_active_icon' => ['value' => '', 'library' => ''], 'space_between' => ['unit' => 'px', 'size' => 10],
                    'border_width' => ['unit' => 'px', 'size' => 2], 'border_color' => '#cccccc',
                ]),
            ]],
        ]]]);

        [$accordion, $toggle] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(['accordion', [
            'items' => [['title' => 'Jak dołączyć do Asatru?', 'text' => '<p>W zakładce <strong>DOŁĄCZ</strong>.</p>']],
            'single' => true, 'open' => true, 'icon' => 'plus-solid', 'active' => 'minus-solid', 'position' => 'start', 'tag' => 'span',
        ]], [$accordion['type'], $accordion['content']]);
        self::assertSame(
            [
                'icon.color' => 'var(--l-c-primary)', 'text.font-family' => '"Roboto"', 'text.font-weight' => '400',
                'title.color' => 'var(--l-c-primary)',
            ],
            $accordion['style']['desktop'],
            'Titles and icons in the kit\'s primary colour, the text in its text style.',
        );
        self::assertSame(
            ['single' => false, 'open' => false, 'icon' => 'chevron-right-solid', 'active' => '', 'position' => 'end', 'tag' => 'h3'],
            array_diff_key($toggle['content'], ['items' => true]),
            'All closed, any number open; no icon when open, as it chose.',
        );
        self::assertSame(
            ['2px', '#cccccc', '2px', '#cccccc', '10px'],
            [
                $toggle['style']['desktop']['item.border-width'], $toggle['style']['desktop']['item.border-color'],
                $toggle['style']['desktop']['text.border-top-width'], $toggle['style']['desktop']['text.border-top-color'],
                $toggle['style']['desktop']['list.gap'],
            ],
        );
    }

    public function testTabsKeepTheirTitlesLayoutAndColours(): void
    {
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 't', 'elType' => 'widget', 'widgetType' => 'tabs', 'settings' => [
                    'tabs' => [['tab_title' => 'Jeden', 'tab_content' => '<p>Raz.</p>'], ['tab_title' => 'Dwa']],
                    'type' => 'vertical', 'navigation_width' => ['unit' => '%', 'size' => 30],
                    'border_color' => '#cccccc', 'background_color' => '#fafafa',
                ]],
            ]],
        ]]]);

        $tabs = $layout['sections'][0]['children'][0]['children'][0];
        self::assertSame(['tabs', [
            'items' => [['title' => 'Jeden', 'text' => '<p>Raz.</p>'], ['title' => 'Dwa', 'text' => '']], 'layout' => 'vertical',
        ]], [$tabs['type'], $tabs['content']]);
        self::assertSame(
            [
                'bar.width' => '30%', 'box.border-color' => '#cccccc', 'current.background-color' => '#fafafa',
                'current.color' => 'var(--l-c-accent)',
                'panel.background-color' => '#fafafa', 'panel.font-family' => '"Roboto"', 'panel.font-weight' => '400',
                'title.color' => 'var(--l-c-primary)',
            ],
            array_diff_key($tabs['style']['desktop'], ['bar.font-family' => true, 'bar.font-weight' => true, 'panel.color' => true]),
            'Titles in the kit\'s primary colour, the chosen one in its accent, one background for it and the text.',
        );
    }

    public function testAnimatedHeadlinesKeepTheirWordsEffectAndColours(): void
    {
        $converter = self::converter();
        $widget = static fn (string $id, array $settings): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => 'animated-headline', 'settings' => $settings,
        ];
        $layout = $converter->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('a', [
                    'headline_style' => 'rotate', 'marker' => 'curly', 'before_text' => 'Jesteśmy', 'highlighted_text' => 'Dotify',
                    'rotating_text' => "kompetentni.\nzaangażowani.\notwarci.", 'rotate_iteration_delay' => 1250, 'tag' => 'h2',
                    '__globals__' => ['words_color' => 'globals/colors?id=primary', 'title_color' => 'globals/colors?id=primary'],
                ]),
                $widget('b', [
                    'before_text' => 'Strona jest', 'highlighted_text' => 'świetna', 'animation_type' => 'flip', 'alignment' => 'left',
                ]),
            ]],
        ]]]);

        [$rotate, $highlight] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame([
            'before' => 'Jesteśmy', 'words' => ['kompetentni.', 'zaangażowani.', 'otwarci.'], 'after' => '', 'tag' => 'h2',
            'effect' => 'typing', 'delay' => 1250,
        ], $rotate['content']);
        self::assertSame('var(--l-c-primary)', $rotate['style']['desktop']['words.color']);
        self::assertSame('var(--l-c-primary)', $rotate['style']['desktop']['title.color']);
        self::assertSame(['świetna'], $highlight['content']['words']);
        self::assertSame(['h3', 'fade'], [$highlight['content']['tag'], $highlight['content']['effect']]);
        self::assertSame(
            ['center', 'left'],
            [$rotate['style']['desktop']['text-align'], $highlight['style']['desktop']['text-align']],
            'Centred unless set.',
        );
        self::assertSame([], $converter->missing);
    }

    public function testPricingTablesKeepTheirPlanFeaturesButtonAndRibbon(): void
    {
        $converter = self::converter();
        $widget = static fn (string $id, array $settings): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => 'eael-pricing-table', 'settings' => $settings,
        ];
        $layout = $converter->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('a', [
                    'eael_pricing_table_title' => 'Bronze', 'eael_pricing_table_price' => '35', 'eael_pricing_table_price_cur' => ' zł',
                    'eael_pricing_table_price_cur_placement' => 'right', 'eael_pricing_table_price_period' => 'miesiąc',
                    'eael_pricing_table_items' => [
                        ['eael_pricing_table_item' => 'cPanel'],
                        ['eael_pricing_table_item' => 'Dedykowane wsparcie', 'eael_pricing_table_icon_mood' => 'no'],
                    ],
                    'eael_pricing_table_btn' => 'Chcę go!', 'eael_pricing_table_btn_link' => ['url' => 'mailto:hi@example.com'],
                    'eael_pricing_table_featured' => 'yes', 'eael_pricing_table_featured_styles' => 'ribbon-2',
                    'eael_pricing_table_featured_tag_text' => 'Hobby',
                    'eael_pricing_table_btn_border_radius' => ['unit' => 'px', 'size' => 15],
                    'eael_pricing_table_pricing_color' => '#222222',
                    '__globals__' => ['eael_pricing_table_btn_normal_bg_color' => 'globals/colors?id=primary'],
                ]),
                $widget('b', [
                    'eael_pricing_table_onsale' => 'yes', 'eael_pricing_table_button_show' => '', 'eael_pricing_table_featured' => 'yes',
                ]),
            ]],
        ]]]);

        [$bronze, $plain] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame([
            'title' => 'Bronze', 'tag' => 'h2', 'price' => '35', 'sale' => '', 'currency' => ' zł', 'after' => true, 'period' => '/miesiąc',
            'features' => [['text' => 'cPanel', 'off' => false], ['text' => 'Dedykowane wsparcie', 'off' => true]],
            'button' => 'Chcę go!', 'url' => 'mailto:hi@example.com', 'ribbon' => 'Hobby',
        ], $bronze['content']);
        self::assertSame([
            'button.background-color' => 'var(--l-c-primary)', 'button.border-radius' => '15px', 'price.color' => '#222222',
        ], $bronze['style']['desktop']);
        self::assertSame(['99', '89', '$', '', ''], [
            $plain['content']['price'], $plain['content']['sale'], $plain['content']['currency'], $plain['content']['button'],
            $plain['content']['ribbon'],
        ], 'Essential Addons\' defaults; a plain featured bar is no ribbon.');
        self::assertSame([], $converter->missing);
        self::assertSame('var(--l-c-primary)', $plain['style']['desktop']['price.color'], 'The kit\'s primary colour, as EA draws it.');

        $bare = new Elementor(static fn (int $id): ?array => null, [], []);
        $layout = $bare->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [$widget('p', ['eael_pricing_table_price' => '9'])]],
        ]]]);
        $price = $layout['sections'][0]['children'][0]['children'][0];
        self::assertArrayNotHasKey('price.color', $price['style']['desktop'] ?? [], 'No kit, the block\'s own.');
    }

    public function testEventCalendarsKeepTheirManualEventsWithReadableDates(): void
    {
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'a', 'elType' => 'widget', 'widgetType' => 'eael-event-calendar', 'settings' => ['eael_event_items' => [
                    [
                        'eael_event_title' => 'Zlot', 'eael_event_start_date' => '2099-05-04 18:30',
                        'eael_event_end_date' => '2099-05-04 20:00',
                        'eael_event_description' => '<p>Na <b>rynku</b></p>',
                        'eael_event_link' => ['url' => 'https://example.com/zlot'],
                    ],
                    ['eael_event_title' => 'Święto', 'eael_event_all_day' => 'yes', 'eael_event_start_date' => '2099-06-01 00:00'],
                    ['eael_event_title' => 'Bad day', 'eael_event_start_date' => '2099-02-31 10:00'],
                    ['eael_event_title' => '', 'eael_event_start_date' => '2099-03-01'],
                    'not an event',
                ]]],
                ['id' => 'b', 'elType' => 'widget', 'widgetType' => 'eael-event-calendar',
                    'settings' => ['eael_event_calendar_type' => 'google']],
            ]],
        ]]]);

        [$manual, $google] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame('calendar', $manual['type']);
        self::assertSame([
            [
                'title' => 'Zlot', 'start' => '2099-05-04T18:30', 'end' => '2099-05-04T20:00', 'all' => false,
                'url' => 'https://example.com/zlot', 'text' => 'Na rynku',
            ],
            ['title' => 'Święto', 'start' => '2099-06-01', 'end' => '', 'all' => true, 'url' => '', 'text' => ''],
        ], $manual['content']['events']);
        self::assertSame([], $google['content']['events'], 'A feed has no events to carry.');
    }

    public function testShareButtonsAndMapsKeepTheirNetworksLookAndPlace(): void
    {
        $converter = self::converter();
        $layout = $converter->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'a', 'elType' => 'widget', 'widgetType' => 'share-buttons', 'settings' => [
                    'share_buttons' => [['_id' => '1'], ['button' => 'twitter'], ['button' => 'whatsapp'], ['button' => 'print']],
                    'view' => 'icon', 'shape' => 'circle', 'alignment' => 'center', 'color_source' => 'custom',
                    '__globals__' => ['primary_color' => 'globals/colors?id=secondary'],
                ]],
                ['id' => 'b', 'elType' => 'widget', 'widgetType' => 'google_maps', 'settings' => [
                    'address' => 'Chorzów', 'zoom' => ['unit' => 'px', 'size' => 12], 'height' => ['unit' => 'px', 'size' => 400],
                ]],
            ]],
        ]]]);

        [$share, $map] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(['networks' => ['facebook', 'x', 'print'], 'labels' => false], $share['content']);
        self::assertSame([
            'item.background-color' => 'var(--l-c-secondary)', 'item.border-radius' => '50%', 'list.justify-content' => 'center',
        ], $share['style']['desktop']);
        self::assertSame(['share-buttons: whatsapp' => 1], $converter->missing);
        self::assertSame(['address' => 'Chorzów', 'zoom' => 12], $map['content']);
        self::assertSame(['frame.height' => '400px'], $map['style']['desktop']);
    }

    public function testVideosKeepTheirYouTubeVideoStartShapeAndCover(): void
    {
        $asked = [];
        $converter = new Elementor(
            static fn (int $id): ?array => $id === 7 ? ['id' => 3, 'alt' => 'Biuro'] + self::HERO : null,
            poster: static function (string $video) use (&$asked): array {
                $asked[] = $video;

                return ['id' => 5, 'alt' => '', 'src' => '/uploads/2026/12/' . $video . '.jpg', 'width' => 480, 'height' => 360];
            },
        );
        $widget = static fn (string $id, array $settings): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => 'video', 'settings' => $settings,
        ];
        $layout = $converter->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('a', ['youtube_url' => 'https://youtu.be/O4n1idqdHyY', 'start' => 15, 'aspect_ratio' => '43']),
                $widget('b', [
                    'youtube_url' => 'https://www.youtube.com/watch?v=Pbzn79TSRO0', 'show_image_overlay' => 'yes',
                    'image_overlay' => ['url' => 'https://example.com/a.jpg', 'id' => 7],
                ]),
                $widget('d', ['video_type' => 'vimeo', 'vimeo_url' => 'https://vimeo.com/235215203']),
            ]],
        ]]]);

        [$first, $second, $vimeo] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(['youtube' => 'O4n1idqdHyY', 'start' => 15, 'media' => 5, 'alt' => ''], $first['content']);
        self::assertSame(['frame.aspect-ratio' => '4 / 3'], $first['style']['desktop']);
        self::assertSame(['youtube' => 'Pbzn79TSRO0', 'start' => 0, 'media' => 3, 'alt' => 'Biuro'], $second['content']);
        self::assertSame(['O4n1idqdHyY'], $asked, 'YouTube\'s picture only where no cover is set.');
        self::assertSame('missing', $vimeo['type']);
        self::assertSame(['video' => 1], $converter->missing, 'Reported as not converted.');
    }

    public function testYouTubeBackgroundsKeepTheirVideoStartAndPoster(): void
    {
        $section = static fn (string $id, array $settings): array => [
            'id' => $id, 'elType' => 'section', 'settings' => ['background_background' => 'video'] + $settings, 'elements' => [
                ['id' => $id . 'c', 'elType' => 'column', 'settings' => [], 'elements' => []],
            ],
        ];
        $converter = new Elementor(
            static fn (int $id): ?array => $id === 7 ? ['id' => 3, 'alt' => 'Biuro'] + self::HERO : null,
            poster: static fn (string $video): array
                => ['id' => 5, 'alt' => '', 'src' => '/uploads/2026/12/' . $video . '.jpg', 'width' => 1280, 'height' => 720],
        );
        $layout = $converter->layout([
            $section('a', [
                'background_video_link' => 'https://www.youtube.com/watch?v=Pbzn79TSRO0', 'background_video_start' => 20,
                'background_video_fallback' => ['url' => 'https://example.com/hero.jpg', 'id' => 7],
            ]),
            $section('b', ['background_video_link' => 'https://youtu.be/UBLicRS6uoY?t=3']),
            $section('d', ['background_video_link' => 'https://vimeo.com/76979871']),
        ]);

        self::assertSame(['youtube' => 'Pbzn79TSRO0', 'start' => 20], $layout['sections'][0]['video']);
        self::assertSame([
            'background-image' => 'url(/uploads/2025/03/hero.jpg)', 'background-position' => 'center center', 'background-size' => 'cover',
        ], $layout['sections'][0]['style']['desktop'], 'The fallback image is the poster.');
        self::assertSame(['youtube' => 'UBLicRS6uoY', 'start' => 0], $layout['sections'][1]['video']);
        self::assertSame(
            'url(/uploads/2026/12/UBLicRS6uoY.jpg)',
            $layout['sections'][1]['style']['desktop']['background-image'] ?? null,
            'With no image of its own, YouTube\'s picture.'
        );
        self::assertArrayNotHasKey('video', $layout['sections'][2]);
        self::assertSame(1, $converter->missing['background video']);
    }

    public function testASlideshowBackgroundKeepsItsFirstImageAndReportsTheOtherSlides(): void
    {
        $section = static fn (string $id, array $gallery): array => [
            'id' => $id, 'elType' => 'section', 'settings' => [
                'background_background' => 'slideshow', 'background_slideshow_gallery' => $gallery,
                'background_overlay_background' => 'classic', 'background_overlay_color' => '#000000',
            ], 'elements' => [['id' => $id . 'c', 'elType' => 'column', 'settings' => [], 'elements' => []]],
        ];
        $converter = self::converter();
        $layout = $converter->layout([
            $section('a', [['id' => 7, 'url' => 'https://example.com/hero.jpg']]),
            $section('b', [
                ['id' => 7, 'url' => 'https://example.com/hero.jpg'], ['id' => 9, 'url' => 'https://example.com/road.svg'],
                ['id' => 8, 'url' => 'https://example.com/other.jpg'],
            ]),
        ]);

        foreach ([0, 1] as $index) {
            $style = $layout['sections'][$index]['style']['desktop'];
            self::assertSame(
                ['url(/uploads/2025/03/hero.jpg)', 'center center', 'cover', '#000000'],
                [
                    $style['background-image'] ?? null, $style['background-position'] ?? null, $style['background-size'] ?? null,
                    $style['overlay.background-color'] ?? null,
                ],
            );
        }
        self::assertSame(1, $converter->missing['background slideshow'], 'Only the section with more than one slide is reported.');
    }

    public function testGradientsAndOverlaysKeepTheirColoursStopsAndOpacity(): void
    {
        $layout = self::converter()->layout([
            ['id' => 'a', 'elType' => 'section', 'settings' => [
                'background_overlay_background' => 'gradient', 'background_overlay_color' => '#FFFFFF',
                'background_overlay_color_b' => '#00000000', 'background_overlay_gradient_type' => 'radial',
                'background_overlay_opacity' => ['unit' => 'px', 'size' => 0.63],
            ], 'elements' => [
                ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                    ['id' => 'e', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => [
                        'text' => 'Go', 'background_background' => 'gradient', 'background_color' => '#8A49A1',
                        'background_color_b' => '#E56969', 'background_gradient_type' => 'radial',
                        'background_gradient_position' => 'bottom left',
                    ]],
                ]],
            ]],
            ['id' => 'b', 'elType' => 'section', 'settings' => [
                'background_background' => 'gradient', 'background_color' => '#000000',
                'background_gradient_angle' => ['unit' => 'deg', 'size' => 90],
                'background_color_b_stop' => ['unit' => '%', 'size' => 56],
                'background_overlay_background' => 'classic', 'background_overlay_color' => '#000000',
                '__globals__' => ['background_color_b' => 'globals/colors?id=secondary'],
            ], 'elements' => [['id' => 'x', 'elType' => 'column', 'settings' => [], 'elements' => []]]],
            ['id' => 'd', 'elType' => 'section', 'settings' => ['background_overlay_background' => 'gradient'], 'elements' => [
                ['id' => 'y', 'elType' => 'column', 'settings' => [], 'elements' => []],
            ]],
        ]);

        self::assertSame([
            'overlay.background-image' => 'radial-gradient(at center center, #FFFFFF 0%, #00000000 100%)',
            'overlay.opacity' => '0.63',
        ], $layout['sections'][0]['style']['desktop']);
        self::assertSame(
            'radial-gradient(at bottom left, #8A49A1 0%, #E56969 100%)',
            $layout['sections'][0]['children'][0]['children'][0]['style']['desktop']['link.background-image'],
        );
        self::assertSame([
            'background-color' => 'transparent', 'background-image' => 'linear-gradient(90deg, #000000 0%, var(--l-c-secondary) 56%)',
            'overlay.background-color' => '#000000', 'overlay.opacity' => '0.5',
        ], $layout['sections'][1]['style']['desktop'], 'Half as opaque unless set, as in Elementor.');
        self::assertArrayNotHasKey('style', $layout['sections'][2], 'No first colour, nothing drawn.');
    }

    public function testStickySectionsAndWidgetsStayAtTheWindowsEdge(): void
    {
        $layout = self::converter()->layout([
            ['id' => 'h', 'elType' => 'section', 'settings' => ['sticky' => 'top'], 'elements' => [
                ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                    ['id' => 'e', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => [
                        'title' => 'Hi', 'sticky' => 'bottom', 'sticky_on' => ['desktop'], 'sticky_offset' => 20,
                        'sticky_offset_tablet' => 10, '_z_index' => 5,
                    ]],
                ]],
            ]],
            ['id' => 'f', 'elType' => 'section', 'settings' => ['sticky' => '', 'sticky_offset' => 30], 'elements' => []],
        ]);

        $section = $layout['sections'][0];
        self::assertSame(['position' => 'sticky', 'top' => '0', 'z-index' => '99'], array_intersect_key(
            $section['style']['desktop'],
            ['position' => 1, 'top' => 1, 'z-index' => 1],
        ));
        self::assertArrayNotHasKey('position', $section['style']['tablet'] ?? []);

        $widget = $section['children'][0]['children'][0];
        self::assertSame(['bottom' => '20px', 'position' => 'sticky', 'z-index' => '5'], array_intersect_key(
            $widget['style']['desktop'],
            ['position' => 1, 'bottom' => 1, 'z-index' => 1],
        ));
        self::assertSame(['bottom' => '10px', 'position' => 'static'], $widget['style']['tablet']);
        self::assertArrayNotHasKey('position', $layout['sections'][1]['style']['desktop'] ?? []);
    }

    public function testAPostExcerptIsStyledAsText(): void
    {
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'e', 'elType' => 'widget', 'widgetType' => 'theme-post-excerpt', 'settings' => [
                    'align' => 'justify', 'text_color' => '#333333',
                ]],
            ]],
        ]]]);

        $excerpt = $layout['sections'][0]['children'][0]['children'][0];
        self::assertSame(['post-excerpt', []], [$excerpt['type'], $excerpt['content']]);
        self::assertSame(
            ['color' => '#333333', 'font-family' => '"Roboto"', 'font-weight' => '400', 'text-align' => 'justify'],
            $excerpt['style']['desktop'],
            'The kit\'s text style, as Elementor draws it.',
        );
    }

    public function testCallsToActionKeepTheirCardsRibbonsAndCovers(): void
    {
        $widget = static fn (string $id, array $settings): array => [
            'id' => $id, 'elType' => 'widget', 'widgetType' => 'call-to-action', 'settings' => $settings,
        ];
        $layout = self::converter()->layout([['id' => 's', 'elType' => 'section', 'settings' => [], 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                $widget('p', [
                    'bg_image' => ['id' => 7, 'url' => 'https://dotify.biz/okami.png'], 'title' => 'Tesla Gaming',
                    'description' => "Strona\ni branding", 'button' => '', 'link' => ['url' => 'https://teslagaming.pl'],
                    'link_click' => 'box',
                    'ribbon_title' => 'Teraz OkamiCon', 'ribbon_distance' => ['unit' => 'px', 'size' => 49],
                    'image_min_height' => ['unit' => 'vh', 'size' => 35],
                    '__globals__' => ['content_bg_color' => 'globals/colors?id=accent', 'ribbon_bg_color' => 'globals/colors?id=secondary'],
                    '_border_radius' => [
                        'unit' => 'px', 'top' => '15', 'right' => '15', 'bottom' => '15', 'left' => '15', 'isLinked' => true,
                    ],
                ]),
                $widget('v', [
                    'skin' => 'cover', 'title' => 'Dołącz', 'layout' => 'left', 'title_tag' => 'h3', 'transformation' => 'zoom-out',
                    'overlay_color' => 'rgba(0,0,0,0.3)',
                ]),
                $widget('d', [
                    'skin' => 'cover', 'title' => 'Karta', 'bg_filters_css_filter' => 'custom',
                    'bg_filters_brightness' => ['unit' => 'px', 'size' => 70],
                ]),
            ]],
        ]]]);

        [$card, $cover, $dimmed] = $layout['sections'][0]['children'][0]['children'];
        self::assertSame(
            ['rgba(0,0,0,0.3)', 'rgba(0,0,0,0.51)'],
            [$dimmed['style']['desktop']['overlay.background-color'], $dimmed['style']['desktop']['overlay:hover.background-color']],
            'An image dimmed to 70% is as dark under a 30% shade, and darker again under the pointer.',
        );
        self::assertSame('rgba(0,0,0,0.3)', $cover['style']['desktop']['overlay:hover.background-color'], 'Elementor\'s own hover shade.');
        self::assertSame(['media' => 3] + self::HERO + [
            'alt' => 'Biuro', 'url' => 'https://teslagaming.pl', 'title' => 'Tesla Gaming', 'text' => 'Strona<br>i branding', 'tag' => 'h2',
            'position' => 'top', 'button' => '', 'link' => 'box', 'skin' => 'classic', 'ribbon' => 'Teraz OkamiCon', 'zoom' => true,
        ], $card['content']);
        self::assertSame(
            [
                'border-radius' => '15px 15px 15px 15px', 'content.background-color' => 'var(--l-c-accent)', 'media.min-height' => '35vh',
                'ribbon.background-color' => 'var(--l-c-secondary)', 'ribbon.margin' => '49px 0 0 49px', 'text.font-family' => '"Roboto"',
                'text.font-weight' => '400',
            ],
            $card['style']['desktop'],
            'The ribbon in from the corner as far as it was; the text in the kit\'s text style.',
        );
        self::assertSame(
            ['cover', 'top', 'h3', false, 'rgba(0,0,0,0.3)'],
            [$cover['content']['skin'], $cover['content']['position'], $cover['content']['tag'], $cover['content']['zoom'],
                $cover['style']['desktop']['overlay.background-color']],
            'A cover has no side; only zoom-in grows the image.',
        );
    }

    public function testAFormLooksAsElementorDrewItWhereItSetsNothing(): void
    {
        $form = static fn (array $settings): array => self::converter()->layout([['id' => 's', 'elType' => 'section', 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'f', 'elType' => 'widget', 'widgetType' => 'form', 'settings' => $settings + [
                    'form_fields' => [['custom_id' => 'email', 'field_type' => 'email', 'field_label' => 'Email']],
                ]],
            ]],
        ]]])['sections'][0]['children'][0]['children'][0]['style']['desktop'];

        $plain = $form([]);
        self::assertSame(
            ['var(--l-c-accent)', '#ffffff', '100%', '40px', '3px', '0px'],
            [$plain['button.background-color'], $plain['button.color'], $plain['button.width'], $plain['button.min-height'],
                $plain['button.border-radius'], $plain['button.border-width']],
            'A full-width button in the kit\'s accent.',
        );
        self::assertSame(
            ['#69727d', '1px', '3px', '40px', '15px'],
            [$plain['input.border-color'], $plain['input.border-width'], $plain['input.border-radius'], $plain['input.min-height'],
                $plain['input.font-size']],
            'Elementor\'s small fields.',
        );

        $own = $form([
            'button_width' => '50', 'button_background_color' => '#BE0000',
            'field_border_radius' => ['unit' => 'px', 'top' => '0', 'right' => '0', 'bottom' => '0', 'left' => '0'],
        ]);
        self::assertSame(['50%', '#BE0000', '0px 0px 0px 0px'], [$own['button.width'], $own['button.background-color'],
            $own['input.border-radius']], 'What the form sets wins.');

        $content = self::converter()->layout([['id' => 's', 'elType' => 'section', 'elements' => [
            ['id' => 'c', 'elType' => 'column', 'settings' => [], 'elements' => [
                ['id' => 'f', 'elType' => 'widget', 'widgetType' => 'form', 'settings' => [
                    'form_fields' => [['custom_id' => 'm', 'field_type' => 'textarea', 'field_label' => 'Wiadomość', 'required' => 'true']],
                ]],
            ]],
        ]]])['sections'][0]['children'][0]['children'][0]['content'];
        self::assertSame([false, 4], [$content['mark'], $content['fields'][0]['rows']], 'Unmarked, with four rows, unless it says so.');
    }

    public function testASectionTakesThePostsImageAsItsBackgroundKeepingItsLook(): void
    {
        $tag = '[elementor-tag id="a1" name="post-featured-image" settings="%7B%7D"]';
        $converter = self::converter();
        $layout = $converter->layout([['id' => 's', 'elType' => 'section', 'settings' => [
            'background_background' => 'classic', 'background_color' => '#112233', 'background_position' => 'center center',
            'background_repeat' => 'no-repeat', 'background_size' => 'cover', 'background_overlay_background' => 'classic',
            'background_overlay_color' => '#000000', '__dynamic__' => ['background_image' => $tag],
        ], 'elements' => [['id' => 'c', 'elType' => 'column', 'settings' => ['_column_size' => 100], 'elements' => []]]]]);
        $layout = Layout::clean($layout, null, true, true, self::images(...));

        $style = $layout['sections'][0]['style']['desktop'];
        self::assertSame(
            ['#112233', 'post-image', 'center center', 'no-repeat', 'cover'],
            [$style['background-color'], $style['background-image'], $style['background-position'], $style['background-repeat'],
                $style['background-size']],
        );
        self::assertArrayHasKey('overlay.background-color', $style);
    }

    public function testATextFilledFromTheEntryKeepsItsSource(): void
    {
        $tag = static fn (string $name, array $options = []): string
            => '[elementor-tag id="a1" name="' . $name . '" settings="' . rawurlencode((string) json_encode($options)) . '"]';
        $widget = static fn (string $type, string $key, string $tag): array => [
            'id' => 'w', 'elType' => 'widget', 'widgetType' => $type,
            'settings' => [$key => 'Dodaj tu swój tekst nagłówka', '__dynamic__' => [$key => $tag]],
        ];
        $converter = self::converter();
        $source = static function (array $widget) use ($converter): array {
            $layout = $converter->layout([['id' => 's', 'elType' => 'section', 'elements' => [
                ['id' => 'c', 'elType' => 'column', 'settings' => ['_column_size' => 100], 'elements' => [$widget]],
            ]]]);
            $layout = Layout::clean($layout, null, true, true, self::images(...));

            return $layout['sections'][0]['children'][0]['children'][0]['content'];
        };

        $heading = $source($widget('heading', 'title', $tag('acf-text', ['key' => 'group_1:article-subtitle'])));
        self::assertSame('Dodaj tu swój tekst nagłówka', $heading['html'], 'The static text stays as the fallback.');
        self::assertSame('field:article_subtitle', $heading['source'], 'A name is keyed as the import keys a field.');

        self::assertSame('field:subtitle', $source($widget('heading', 'title', $tag('acf-text', ['key' => 'field_5:subtitle'])))['source']);
        self::assertSame('field:subtitle', $source($widget('heading', 'title', $tag('acf-text', ['key' => 'subtitle'])))['source']);
        self::assertSame('title', $source($widget('heading', 'title', $tag('post-title')))['source']);
        self::assertSame('excerpt', $source($widget('text-editor', 'editor', $tag('post-excerpt')))['source']);
        self::assertSame('site:name', $source($widget('heading', 'title', $tag('site-title')))['source']);
        self::assertSame('site:tagline', $source($widget('heading', 'title', $tag('site-tagline')))['source']);

        self::assertSame('field:cena', $source($widget('heading', 'title', $tag('post-custom-field', ['key' => 'Cena'])))['source']);
        $typed = $tag('post-custom-field', ['custom_key' => 'autor-zdjecia']);
        self::assertSame('field:autor_zdjecia', $source($widget('heading', 'title', $typed))['source'], 'A key typed in by hand.');

        $converter->layout([['id' => 's', 'elType' => 'section', 'elements' => [['id' => 'c', 'elType' => 'column', 'elements' => [
            $widget('heading', 'title', $tag('post-custom-field', ['key' => '_edit_lock'])),
        ]]]]]);
        self::assertArrayHasKey('heading: post-custom-field', $converter->missing, 'A field WordPress keeps for itself is reported.');
    }

    public function testATextTakesItsWordsFromTheEntryWhenItHasThem(): void
    {
        $entry = new Entry(
            id: 1,
            type: 'post',
            locale: 'pl',
            translationGroup: null,
            parentId: null,
            slug: 'a',
            path: '/a',
            title: 'Tytuł',
            body: [],
            status: 'published',
            authorId: null,
            publishedAt: null,
            createdAt: '',
            updatedAt: '',
            excerpt: ' Skrót <b> ',
            fields: ['subtitle' => 'Podtytuł'],
        );
        $read = static fn (string $source, mixed $entry): string => Blocks::sourceText(['source' => $source], $entry);

        self::assertSame('Tytuł', $read('title', $entry));
        self::assertSame('Skrót <b>', $read('excerpt', $entry));
        self::assertSame('Podtytuł', $read('field:subtitle', $entry));
        self::assertSame('', $read('field:other', $entry), 'A field the entry lacks leaves the static text.');
        self::assertSame('', $read('title', null), 'And so does no entry.');
        self::assertSame('', $read('site:tagline', $entry), 'A site source with no settings leaves the static text.');
        $kept = static function (string $source): array {
            $heading = ['id' => 'h', 'type' => 'heading', 'content' => ['html' => 'x', 'source' => $source]];
            $layout = ['v' => 1, 'sections' => [['id' => 's', 'type' => 'section', 'children' => [
                ['id' => 'c', 'type' => 'column', 'children' => [$heading]],
            ]]]];

            return Layout::clean($layout, null, true, true, self::images(...))['sections'][0]['children'][0]['children'][0]['content'];
        };
        self::assertSame('field:a_b', $kept('field:a_b')['source']);
        self::assertArrayNotHasKey('source', $kept('field:A b; drop'), 'A source that names no field is dropped.');
    }

    private static function converter(): Elementor
    {
        $kit = Elementor::kit([
            'system_colors' => [
                ['_id' => 'primary', 'color' => '#6EC1E4'], ['_id' => 'secondary', 'color' => '#54595F'],
                ['_id' => 'accent', 'color' => '#61CE70'],
            ],
            'system_typography' => [
                [
                    '_id' => 'text', 'typography_typography' => 'custom',
                    'typography_font_family' => 'Roboto', 'typography_font_weight' => '400',
                ],
            ],
        ]);

        return new Elementor(
            static fn (int $id): ?array => match ($id) {
                7 => ['id' => 3, 'alt' => 'Biuro'] + self::HERO,
                9 => ['id' => 4, 'alt' => '', 'src' => '/uploads/2025/03/road.svg', 'width' => 24, 'height' => 24],
                default => null,
            },
            $kit['colors'],
            $kit['fonts'],
        );
    }

    /** @return array{src: string, width: int|null, height: int|null}|null */
    private static function images(int $id): ?array
    {
        return match ($id) {
            3 => self::HERO,
            4 => ['src' => '/uploads/2025/03/road.svg', 'width' => 24, 'height' => 24],
            default => null,
        };
    }
}
