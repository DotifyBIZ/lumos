<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Entra\Entra;
use Dotify\Lumos\Entra\EntraException;
use PHPUnit\Framework\TestCase;

final class EntraTest extends TestCase
{
    private FakeEntra $fake;

    protected function setUp(): void
    {
        $this->fake = new FakeEntra();
    }

    public function testTheFirstMappedGroupGivesTheRole(): void
    {
        $this->fake->next = FakeEntra::claims('n1', [FakeEntra::EDITORS, strtoupper(FakeEntra::ADMINS)]);

        self::assertSame(
            ['email' => 'ada@example.com', 'name' => 'Ada Entra', 'role' => 'admin', 'tid' => FakeEntra::TENANT, 'oid' => FakeEntra::ADA],
            $this->fake->entra()->signIn('the-code', 'https://example.com/cb', 'verifier', 'n1', time())
        );
    }

    public function testTheSignInStartsWithPkce(): void
    {
        $url = $this->fake->entra()->authorizeUrl('https://example.com/cb', 'st', 'n1', 'verifier');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        self::assertStringStartsWith('https://login.microsoftonline.com/' . FakeEntra::TENANT . '/oauth2/v2.0/authorize?', $url);
        self::assertSame(Entra::base64url(hash('sha256', 'verifier', true)), $query['code_challenge']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame(['st', 'n1', FakeEntra::CLIENT], [$query['state'], $query['nonce'], $query['client_id']]);
    }

    /** @return array<string, array{\Closure(array<string, mixed>): array<string, mixed>, string}> */
    public static function refusals(): array
    {
        $could = 'The sign-in from Microsoft could not be checked. Try again.';

        return [
            'another nonce' => [static fn (array $c): array => ['nonce' => 'n2'] + $c, $could],
            'another app' => [static fn (array $c): array => ['aud' => FakeEntra::TENANT] + $c, $could],
            'another tenant' => [static fn (array $c): array => ['tid' => FakeEntra::CLIENT] + $c, $could],
            'no object id' => [static fn (array $c): array => ['oid' => null] + $c, $could],
            'expired' => [static fn (array $c): array => ['exp' => time() - 600] + $c, $could],
            'no group' => [static fn (array $c): array => ['groups' => ['12345678-1234-1234-1234-123456789012']] + $c,
                'Your Microsoft account is in no group that may use this admin.'],
            'too many groups' => [static fn (array $c): array => ['_claim_names' => ['groups' => 'src1']] + $c,
                'You are in too many groups for Microsoft to send them. Ask an administrator.'],
            'no email' => [
                static fn (array $c): array => ['preferred_username' => 'ada'] + $c,
                'Your Microsoft account has no email address.',
            ],
        ];
    }

    /** @param \Closure(array<string, mixed>): array<string, mixed> $change */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testAnUntrustedSignInIsRefused(\Closure $change, string $message): void
    {
        $this->fake->next = $change(FakeEntra::claims('n1'));

        $this->expectExceptionObject(new EntraException($message));
        $this->fake->entra()->signIn('the-code', 'https://example.com/cb', 'verifier', 'n1', time());
    }

    public function testATokenSignedWithAnotherKeyIsRefused(): void
    {
        $forger = new FakeEntra();
        $entra = new Entra(
            fn (string $url, ?array $form): ?string => str_ends_with($url, '/token')
                ? (string) json_encode(['id_token' => $forger->token(FakeEntra::claims('n1'))])
                : ($this->fake->http())($url, $form),
            FakeEntra::TENANT,
            FakeEntra::CLIENT,
            'shh',
            [[FakeEntra::EDITORS, 'editor']],
        );

        $this->expectExceptionObject(new EntraException('The sign-in from Microsoft could not be checked. Try again.'));
        $entra->signIn('the-code', 'https://example.com/cb', 'verifier', 'n1', time());
    }

    public function testTheMapIsGroupIdsAndRoles(): void
    {
        $text = "\n" . strtoupper(FakeEntra::EDITORS) . " = editor\n  " . FakeEntra::ADMINS . '=admin  ';

        self::assertSame([[FakeEntra::EDITORS, 'editor'], [FakeEntra::ADMINS, 'admin']], Entra::parseMap($text, ['admin', 'editor']));
        self::assertSame(2, Entra::parseMap(FakeEntra::EDITORS . " = editor\n" . FakeEntra::ADMINS . ' = owner', ['admin', 'editor']));
        self::assertSame(1, Entra::parseMap('Editors = editor', ['editor']));
    }
}
