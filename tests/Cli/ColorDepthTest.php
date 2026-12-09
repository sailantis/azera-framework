<?php

namespace Azera\Tests\Cli;

require_once __DIR__ . '/../../vendor/autoload.php';

use Azera\Cli\Console;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Colour depth detection and truecolor down-conversion.
 *
 * A truecolor sequence sent to a terminal that only knows the 256-colour
 * palette is not just ignored: the terminal reads \033[38;2;44;196;235m as
 * the SGR codes 38, 2 and 44;196;235 — "2" turns on dim and "44" paints a blue
 * background. That is why hex-styled labels grew a blue background on XShell
 * over SSH, where TERM is a plain "xterm" and COLORTERM is unset.
 */
final class ColorDepthTest extends TestCase
{
    /** @var array<string,string|false> */
    private array $savedEnv = [];

    private const ENV = [
        'TERM', 'COLORTERM', 'TERM_PROGRAM', 'AZERA_COLOR_DEPTH',
        'WT_SESSION', 'PUTTY', 'MobaXterm', 'WSL_DISTRO_NAME', 'XDG_SESSION_TYPE',
    ];

    protected function setUp(): void
    {
        foreach (self::ENV as $name) {
            $this->savedEnv[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
    }

    /** Build a console whose colours are forced on, so detection only decides depth. */
    private function console(?int $depth = null): Console
    {
        $console = new Console('azera');
        $console->enableColors(true);

        if ($depth !== null) {
            $console->setColorDepth($depth);
        }

        return $console;
    }

    /** @return array<string,array{0:array<string,string>,1:string}> */
    public static function depthProvider(): array
    {
        return [
            'xshell over ssh: plain xterm, no COLORTERM' => [['TERM' => 'xterm'], '4'],
            'explicit truecolor in COLORTERM'            => [['TERM' => 'xterm', 'COLORTERM' => 'truecolor'], '24'],
            '24bit alias'                                => [['COLORTERM' => '24BIT'], '24'],
            '256-colour TERM'                            => [['TERM' => 'xterm-256color'], '8'],
            'truecolor TERM'                             => [['TERM' => 'xterm-truecolor'], '24'],
            'PuTTY reports 256 colours'                  => [['TERM' => 'xterm', 'PUTTY' => '1'], '8'],
            'iTerm2'                                     => [['TERM' => 'xterm', 'TERM_PROGRAM' => 'iTerm.app'], '24'],
            'TERM=dumb'                                  => [['TERM' => 'dumb'], '4'],
            'TERM=dumb is not upgraded by COLORTERM'     => [['TERM' => 'dumb', 'COLORTERM' => 'truecolor'], '4'],
        ];
    }

    /** @param array<string,string> $env */
    #[DataProvider('depthProvider')]
    public function testDetectedDepth(array $env, string $expected): void
    {
        foreach ($env as $name => $value) {
            putenv("$name=$value");
        }

        self::assertSame((int) $expected, $this->console()->colorDepth());
    }

    public function testTruecolorKeepsTheRgbSequence(): void
    {
        putenv('COLORTERM=truecolor');

        self::assertSame("\033[38;2;44;196;235m", $this->console()->color('#2cc4eb'));
    }

    public function testLimitedTerminalNeverEmitsAnRgbSequence(): void
    {
        putenv('TERM=xterm');
        $console = $this->console();

        // The exact XShell symptom: the old code emitted 38;2;44;196;235, whose
        // 44 was read as a blue background.
        $code = $console->color('#2cc4eb');

        self::assertStringNotContainsString(';2;', $code);
        self::assertMatchesRegularExpression('/^\033\[(?:38;5;\d+|3[0-7]|9[0-7])m$/', $code);
    }

    public function testHexStyleIsSkippedBelowThe256Palette(): void
    {
        putenv('TERM=xterm');
        $console = $this->console();

        // Console::actionStyles = ['bcyan', 'bold', '#2cc4eb'] — on a 16-colour
        // terminal only the named styles may survive.
        $styled = $console->style('views:list', 'bcyan', 'bold', '#2cc4eb');

        self::assertStringNotContainsString('38;', $styled);
        self::assertSame("\033[96m\033[1mviews:list\033[0m", $styled);
    }

    public function testHexStyleIsDownConvertedOnA256ColourTerminal(): void
    {
        putenv('TERM=xterm-256color');
        $console = $this->console();

        $styled = $console->style('views:list', 'bcyan', '#2cc4eb');

        self::assertStringNotContainsString(';2;', $styled);
        self::assertMatchesRegularExpression('/\033\[38;5;\d+m/', $styled);
    }

    public function testPaletteMappingKeepsTheHue(): void
    {
        putenv('COLORTERM=truecolor');
        $truecolor = $this->console();

        putenv('COLORTERM');
        putenv('TERM=xterm-256color');
        $palette = $this->console();

        // #2cc4eb is cyan-blue: the 256-colour cube index must keep a low red
        // step against high green/blue ones, instead of collapsing to a
        // neighbouring primary.
        preg_match('/38;5;(\d+)m/', $palette->color('#2cc4eb'), $m);
        $index = (int) $m[1];

        self::assertGreaterThanOrEqual(16, $index);
        self::assertLessThanOrEqual(231, $index);

        $cube = $index - 16;
        self::assertLessThanOrEqual(1, intdiv($cube, 36), 'red must stay at the darkest cube steps');
        self::assertSame(4, intdiv($cube % 36, 6), 'green must land on a bright cube step');
        self::assertGreaterThanOrEqual(4, $cube % 6, 'blue must land on a bright cube step');

        self::assertNotSame("\033[38;2;44;196;235m", $palette->color('#2cc4eb'));
        self::assertSame("\033[38;2;44;196;235m", $truecolor->color('#2cc4eb'));
    }

    public function testBackgroundColourDownConvertsToo(): void
    {
        putenv('TERM=xterm');
        $console = $this->console();

        self::assertMatchesRegularExpression('/^\033\[(?:4[0-7]|10[0-7])m$/', $console->color('#00ff00', null, null, true));
    }

    public function testExplicitDepthOverrideWinsOverTerm(): void
    {
        // XShell renders truecolor but reports nothing: the user can opt in.
        putenv('TERM=xterm');
        putenv('AZERA_COLOR_DEPTH=24');

        self::assertSame(24, $this->console()->colorDepth());

        putenv('AZERA_COLOR_DEPTH');
        self::assertSame(4, $this->console()->colorDepth());
    }

    public function testSetColorDepthClampsToAKnownDepth(): void
    {
        putenv('TERM=xterm');
        $console = $this->console(24);

        self::assertSame(24, $console->colorDepth());
        self::assertSame("\033[38;2;44;196;235m", $console->color('#2cc4eb'));

        $console->setColorDepth(8);
        self::assertSame(8, $console->colorDepth());

        $console->setColorDepth(1);
        self::assertSame(4, $console->colorDepth());
    }
}
