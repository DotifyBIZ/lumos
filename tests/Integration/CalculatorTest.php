<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Integration;

use Dotify\Lumos\App;
use Dotify\Lumos\Auth\Permissions;
use Dotify\Lumos\Auth\Roles;
use Dotify\Lumos\Calculator\Calculators;
use Dotify\Lumos\Calculator\Formula;
use Dotify\Lumos\Content\Layout;
use Dotify\Lumos\Database\Migrator;
use Dotify\Lumos\Http\Request;
use Dotify\Lumos\Http\Response;
use Dotify\Lumos\Security\Csrf;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/** The calculator module: built in the admin, placed in a page, worked out as the visitor sees it. */
#[RunTestsInSeparateProcesses]
final class CalculatorTest extends DatabaseTestCase
{
    private const FORMAT = ['currency' => 'zł', 'after' => true, 'decimals' => 2, 'point' => ',', 'thousands' => ''];

    private App $app;

    /** @var array<string, string> the session cookie once signed in */
    private array $cookies = [];

    protected function setUp(): void
    {
        (new Migrator(self::$db))->migrate(['' => LUMOS_ROOT . '/database/migrations']);
        $app = new App(LUMOS_ROOT, self::config());
        (new Roles(self::$db))->seedDefaults(Permissions::keys($app->events));
        $app->settings()->set('site.locale', 'pl');
        $app->settings()->set('content.locales', ['pl']);
        $app->modules()->enable('calculator');
        $this->app = new App(LUMOS_ROOT, self::config());
    }

    public function testTheFormulaAndTheTotalAreWorkedOutAsTheVisitorSeesThem(): void
    {
        $this->get('/');
        self::assertSame(1820.0, Formula::evaluate('(basic + extra) * size', ['basic' => 830.0, 'extra' => 80.0, 'size' => 2.0]));
        self::assertSame(-8.0, Formula::evaluate('-2 * (3 + 1)', []));
        self::assertSame(3.0, Formula::evaluate('1,5 * 2', []));
        self::assertSame(0.0, Formula::evaluate('10 / (a - a)', ['a' => 4.0]), 'Dividing by zero gives zero.');

        self::assertNull(Formula::problem('(a + b) * 2', ['a', 'b']));
        self::assertSame('The formula has a bracket that is not closed.', Formula::problem('(a + b', ['a', 'b']));
        self::assertSame('The formula names a field that is not here.', Formula::problem('a + c', ['a']));
        self::assertSame('The formula has a bracket or sign too many.', Formula::problem('a b', ['a', 'b']));
        self::assertSame('The formula has a bracket or sign too many.', Formula::problem('a +', ['a']));
        self::assertNotNull(Formula::problem('a ^ 2', ['a']));
        self::assertSame('Write the formula.', Formula::problem(' ', []));

        self::assertSame('1820,00 zł', Calculators::money(1820, self::FORMAT));
        self::assertSame('1 820,00 zł', Calculators::money(1820, ['thousands' => ' '] + self::FORMAT));
        self::assertSame('zł 1820', Calculators::money(1820, ['after' => false, 'decimals' => 0] + self::FORMAT));
    }

    public function testACalculatorBuiltInTheAdminIsPlacedInAPageAndGoesWithTheModule(): void
    {
        $this->signIn();
        $created = $this->post('/admin/calculators', ['name' => 'Cennik']);
        self::assertSame(302, $created->status);
        $id = (int) basename((string) $created->header('Location'));

        $input = [
            'name' => 'Cennik',
            'fields' => [
                [
                    'label' => 'Usługi podstawowe', 'kind' => 'checkboxes', 'name' => 'basic',
                    'choices' => "Sieć = 390 | Sieć i łącza\nStanowiska = 440",
                ],
                ['label' => 'Usługi dodatkowe', 'kind' => 'checkboxes', 'name' => 'extra', 'choices' => 'Raportowanie ticketów = 80'],
                ['label' => 'Rozmiar firmy', 'kind' => 'choice', 'name' => 'size', 'choices' => "1-20 = 1\n21-50 = 2\n51-75 = 4"],
                ['label' => 'Powyżej 200 osób: napisz na hi@dotify.biz.', 'kind' => 'note', 'name' => '', 'choices' => ''],
                ['label' => '', 'kind' => 'checkboxes', 'name' => '', 'choices' => ''],
            ],
            'formula' => '(basic + extra) * size',
            'total' => 'Całkowita wartość',
            'currency' => 'zł', 'after' => '1', 'decimals' => '2', 'point' => ',', 'thousands' => '',
        ];
        $wrong = $this->post('/admin/calculators/' . $id, ['formula' => '(basic + extra) * size +'] + $input);
        self::assertSame(422, $wrong->status);
        self::assertStringContainsString('We wzorze jest o jeden nawias lub znak za dużo.', $wrong->body, 'The module speaks Polish.');
        self::assertSame(302, $this->post('/admin/calculators/' . $id, $input)->status);

        $calculator = (new Calculators(self::$db))->find($id) ?? self::fail();
        self::assertCount(4, $calculator['definition']['fields'], 'The empty row is dropped.');
        self::assertSame(
            [['label' => 'Sieć', 'value' => 390.0, 'hint' => 'Sieć i łącza'], ['label' => 'Stanowiska', 'value' => 440.0, 'hint' => '']],
            $calculator['definition']['fields'][0]['choices'],
        );
        self::assertSame(self::FORMAT, $calculator['definition']['format']);
        self::assertStringContainsString('Stanowiska = 440', $this->get('/admin/calculators/' . $id)->body, 'Shown as written.');

        $page = $this->app->entries()->create('page', 'pl', ['title' => 'Cennik', 'status' => 'published', 'body' => Layout::clean(
            ['v' => 1, 'sections' => [['id' => 's1', 'type' => 'section', 'children' => [['id' => 'c1', 'type' => 'column', 'children' => [
                ['id' => 'b1', 'type' => 'module', 'content' => ['module' => 'calculator', 'item' => (string) $id]],
            ]]]]]],
            null,
            true,
            true,
            static fn (int $image): ?array => null,
        )], null);
        self::assertStringContainsString('"module":"calculator"', $this->get('/admin/pages/' . $page->id)->body, 'The editor offers it.');
        $site = $this->get('/cennik')->body;
        self::assertStringContainsString('data-formula="(basic + extra) * size"', $site);
        self::assertStringContainsString('<a href="mailto:hi@dotify.biz">hi@dotify.biz</a>', $site);
        self::assertMatchesRegularExpression('/value="1"\s+data-name="size" checked/', $site, 'The first size is picked.');
        self::assertStringContainsString('0,00 zł</output>', $site, 'Nothing ticked yet.');
        self::assertStringContainsString('modules/calculator/assets/calculator.js', $site);

        $this->app->modules()->disable('calculator');
        $this->app = new App(LUMOS_ROOT, self::config());
        self::assertStringNotContainsString('data-calc', $this->get('/cennik')->body, 'Turned off, it draws nothing.');
        self::assertSame(404, $this->get('/admin/calculators')->status);
    }

    private function signIn(): void
    {
        $owner = (int) (new Roles(self::$db))->idOf(Roles::OWNER);
        $id = $this->app->users()->create('owner@example.com', 'Owner', $owner, 'correct horse battery staple');
        $this->get('/admin/login');
        $this->app->auth()->login($this->app->users()->find($id) ?? self::fail(), 'password');
        $this->cookies = [$this->app->session()->cookieName() => $this->app->session()->id()];
    }

    private function get(string $path): Response
    {
        return $this->app->handle(new Request('GET', $path, '', cookies: $this->cookies));
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): Response
    {
        return $this->app->handle(new Request('POST', $path, '', body: [Csrf::FIELD => $this->app->csrf()->token()] + $body));
    }
}
