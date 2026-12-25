<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Content\Entries;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;

/**
 * Every admin screen in the menu, the editors and the default theme's pages, as the server draws them, meet the
 * parts of WCAG 2.2 AA that markup decides: each control has a label (1.3.1, 4.1.2), each button and link a name
 * (2.4.4), each image an alt (1.1.1), one main and one h1 with no skipped heading level (1.3.1, 2.4.1), and no id
 * twice, so every label points at one control.
 */
final class AccessibleMarkupTest extends DatabaseTestCase
{
    private App $app;

    private \DOMXPath $xpath;

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $this->app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($this->app->events));
    }

    public function testEveryAdminScreenIsLabelledAndOrdered(): void
    {
        $owner = (int) (new Roles(self::$db))->idOf('owner');
        $id = $this->app->users()->create('owner@example.com', 'Owner', $owner, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');

        preg_match_all('/class="sidebar__link" href="([^"]+)"/', $this->get('/admin')->body, $menu);
        $screens = [...$menu[1], '/admin/posts/new', '/admin/pages/new', '/admin/users/new', '/admin/users/' . $id,
            '/admin/account', '/admin/account/two-factor', '/admin/terms', '/admin/find'];
        self::assertGreaterThan(25, count($screens));

        foreach ($screens as $path) {
            $page = $this->get($path);
            self::assertSame(200, $page->status, $path);
            self::assertSame([], $this->problems($page->body), $path);
        }
    }

    public function testTheDefaultThemeIsLabelledAndOrdered(): void
    {
        $post = $this->app->entries()->create('post', 'en', ['title' => 'Coffee', 'status' => Entries::PUBLISHED], null);
        foreach ([['/', []], ['/no-such-page', []], [$post->path, []], ['/', ['s' => 'coffee']]] as [$path, $query]) {
            $page = $this->app->handle(new Request('GET', $path, '', $query));
            self::assertSame([], $this->problems($page->body), $path);
            if ($query !== []) {
                self::assertStringContainsString('<h2 class="l-posts__title">', $page->body, 'A found post is a heading below the h1.');
            }
            self::assertStringContainsString('<a class="skip-link" href="#content">', $page->body, $path);
            self::assertStringContainsString('id="content"', $page->body, $path);
        }
    }

    /** @return list<string> what fails, one line each */
    private function problems(string $html): array
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $this->xpath = new \DOMXPath($document);
        $show = static fn (\DOMElement $element): string
            => substr((string) preg_replace('/\s+/', ' ', (string) $document->saveHTML($element)), 0, 160);
        $problems = [];

        $ids = [];
        foreach ($this->elements('//*[@id]') as $element) {
            $ids[$element->getAttribute('id')] = ($ids[$element->getAttribute('id')] ?? 0) + 1;
        }
        foreach ($ids as $id => $count) {
            if ($count > 1) {
                $problems[] = 'Two elements are #' . $id;
            }
        }
        $for = [];
        foreach ($this->elements('//label[@for]') as $label) {
            $for[$label->getAttribute('for')] = true;
        }

        // A hidden field, such as the user name a password manager reads, is left out of what is read aloud.
        $controls = '//input[not(@type="hidden" or @type="submit" or @type="button" or @type="reset" or @type="image")]'
            . ' | //select | //textarea';
        foreach ($this->elements($controls) as $control) {
            $id = $control->getAttribute('id');
            $labelled = ($id !== '' && isset($for[$id])) || $this->elements('ancestor::label', $control) !== [];
            if (!$labelled && !$this->named($control, $ids) && $this->elements('ancestor-or-self::*[@hidden]', $control) === []) {
                $problems[] = 'No label: ' . $show($control);
            }
        }
        foreach ($this->elements('//button | //a[@href] | //summary') as $control) {
            if (!$this->named($control, $ids) && $this->text($control) === '') {
                $problems[] = 'No name: ' . $show($control);
            }
        }
        foreach ($this->elements('//img[not(@alt)]') as $image) {
            $problems[] = 'No alt: ' . $show($image);
        }

        $mains = count($this->elements('//main'));
        if ($mains !== 1) {
            $problems[] = $mains . ' main landmarks';
        }
        $h1 = count($this->elements('//h1'));
        if ($h1 !== 1) {
            $problems[] = $h1 . ' h1 headings';
        }
        $last = 1;
        foreach ($this->elements('//h1 | //h2 | //h3 | //h4 | //h5 | //h6') as $heading) {
            $level = (int) $heading->nodeName[1];
            if ($level > $last + 1) {
                $problems[] = 'h' . $last . ' to h' . $level . ': ' . $show($heading);
            }
            $last = $level;
        }

        return $problems;
    }

    /** @return list<\DOMElement> */
    private function elements(string $query, ?\DOMNode $in = null): array
    {
        $found = [];
        foreach ($this->xpath->query($query, $in) ?: [] as $node) {
            if ($node instanceof \DOMElement) {
                $found[] = $node;
            }
        }

        return $found;
    }

    /** @param array<string, int> $ids */
    private function named(\DOMElement $element, array $ids): bool
    {
        if (trim($element->getAttribute('aria-label')) !== '' || trim($element->getAttribute('title')) !== '') {
            return true;
        }
        $by = array_filter(explode(' ', $element->getAttribute('aria-labelledby')));

        return $by !== [] && array_diff($by, array_keys($ids)) === [];
    }

    /** The text a screen reader reads: without what is hidden from it, with the alt of images. */
    private function text(\DOMElement $element): string
    {
        $text = '';
        foreach ($this->xpath->query('.//text()[not(ancestor::*[@aria-hidden="true"])] | .//img/@alt', $element) ?: [] as $node) {
            $text .= $node->nodeValue;
        }

        return trim($text);
    }

    private function get(string $path): \Dotify\Lumos\Http\Response
    {
        return $this->app->handle(new Request('GET', $path, ''));
    }
}
