<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Translator;
use PHPUnit\Framework\TestCase;

final class TranslatorTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/lumos-lang-' . bin2hex(random_bytes(4));
        mkdir($this->directory);
        file_put_contents($this->directory . '/de.php', <<<'PHP'
            <?php
            return [
                '@name' => 'Deutsch',
                'Save' => 'Speichern',
                'Hello, %s' => 'Hallo, %s',
                '%d page' => ['%d Seite', '%d Seiten'],
            ];
            PHP);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public function testTranslatesAndFallsBackToEnglish(): void
    {
        $translator = new Translator('de', [$this->directory]);

        self::assertSame('Speichern', $translator->t('Save'));
        self::assertSame('Hallo, Ola', $translator->t('Hello, %s', 'Ola'));
        self::assertSame('Cancel', $translator->t('Cancel'));
    }

    public function testDefaultPluralRuleForAFileWithoutOne(): void
    {
        $translator = new Translator('de', [$this->directory]);

        self::assertSame('1 Seite', $translator->plural('%d page', '%d pages', 1));
        self::assertSame('3 Seiten', $translator->plural('%d page', '%d pages', 3));
    }

    public function testPolishPluralForms(): void
    {
        $translator = new Translator('pl', [LUMOS_ROOT . '/lang', $this->directory]);
        $rule = require LUMOS_ROOT . '/lang/pl.php';
        self::assertIsArray($rule);
        $plural = $rule['@plural'];
        self::assertInstanceOf(\Closure::class, $plural);

        // 1 strona, 2-4 strony, 5-21 stron, 22-24 strony, 112 stron
        self::assertSame([0, 1, 1, 2, 2, 1, 2, 2], array_map($plural, [1, 2, 4, 5, 12, 22, 25, 112]));
        self::assertSame('pl', $translator->locale());
    }

    public function testEnglishNeedsNoFile(): void
    {
        $translator = new Translator('en', [$this->directory]);

        self::assertSame('2 pages', $translator->plural('%d page', '%d pages', 2));
    }

    public function testListsLanguagesFoundInFolders(): void
    {
        $languages = Translator::available([$this->directory, LUMOS_ROOT . '/lang']);

        self::assertSame(['de' => 'Deutsch', 'en' => 'English', 'pl' => 'Polski'], $languages);
    }

    public function testIgnoresUnsafeLocaleCodes(): void
    {
        self::assertFalse(Translator::isLocaleCode('../etc'));
        self::assertTrue(Translator::isLocaleCode('pt-BR'));
        self::assertSame('Save', (new Translator('../de', [$this->directory]))->t('Save'));
    }
}
