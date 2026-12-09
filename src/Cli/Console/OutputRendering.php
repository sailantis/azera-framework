<?php

namespace Azera\Cli\Console;

/**
 * ANSI color/styling and convenience output methods.
 */
trait OutputRendering
{
    protected const ANSI = [
        'reset' => "\033[0m",
        // basic styles
        'bold'    => "\033[1m",
        'dim'     => "\033[2m",
        'red'     => "\033[31m",
        'green'   => "\033[32m",
        'yellow'  => "\033[33m",
        'blue'    => "\033[34m",
        'magenta' => "\033[35m",
        'cyan'    => "\033[36m",
        'white'   => "\033[37m",
        // Bright variants (prefix with 'b')
        'gray'     => "\033[90m",
        'bred'     => "\033[91m",
        'bgreen'   => "\033[92m",
        'byellow'  => "\033[93m",
        'bblue'    => "\033[94m",
        'bmagenta' => "\033[95m",
        'bcyan'    => "\033[96m",
        // Background colors (prefix with 'bg-')
        'bg-black'   => "\033[40m",
        'bg-red'     => "\033[41m",
        'bg-green'   => "\033[42m",
        'bg-yellow'  => "\033[43m",
        'bg-blue'    => "\033[44m",
        'bg-magenta' => "\033[45m",
        'bg-cyan'    => "\033[46m",
        'bg-white'   => "\033[47m",
    ];

    public const STYLE_ERROR = ['bg-red', 'white', 'bold'];
    public const STYLE_WARN = ['byellow'];
    public const STYLE_INFO = ['bcyan'];
    public const STYLE_SUCCESS = ['bgreen'];
    public const STYLE_MUTED = ['gray'];

    protected bool $useColors = false;

    /**
     * Detected ANSI color depth: 24 (truecolor), 8 (256-color palette)
     * or 4 (basic 16 colors). Sequences above the detected depth are never
     * emitted, because a terminal that does not understand them splits them
     * into unrelated SGR codes.
     */
    protected int $colorDepth = 4;

    /**
     * Detect terminal color support and palette depth, and initialise the
     * trait's properties. Call once from the host class constructor.
     */
    protected function initColors(): void
    {
        $this->colorDepth = $this->detectColorDepth();
        $this->useColors  = $this->detectColorSupport();
    }

    // -------------------------------------------------------------------------
    //  Capability detection
    // -------------------------------------------------------------------------

    protected function detectColorSupport(): bool
    {
        // NO_COLOR is the cross-tool opt-out; TERM=dumb means no escape codes.
        if (getenv('NO_COLOR') !== false || strtolower(getenv('TERM') ?: '') === 'dumb') {
            return false;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            return function_exists('sapi_windows_vt100_support')
                && @sapi_windows_vt100_support(STDOUT);
        }
        return function_exists('stream_isatty') && stream_isatty(STDOUT);
    }

    /**
     * Detect how many colors the terminal actually renders.
     *
     * Returns 24 for 24-bit truecolor, 8 for the 256-color palette and 4 for
     * the basic 16 ANSI colors. Only truecolor may emit the
     * \033[38;2;R;G;Bm sequence: a terminal limited to the 256-color palette
     * parses it as the separate SGR codes 38, 2 and R;G;B — the color is lost
     * and "2" turns on dim. A run of digits such as 44 in that sequence is read
     * as a blue background. XShell over SSH is exactly this case: TERM is a
     * plain "xterm" and COLORTERM is unset, so nothing advertises truecolor.
     */
    protected function detectColorDepth(): int
    {
        // Explicit override for terminals that render colors correctly but do
        // not advertise it (e.g. XShell with TERM=xterm): AZERA_COLOR_DEPTH=24.
        $override = getenv('AZERA_COLOR_DEPTH');
        if ($override !== false && is_numeric($override)) {
            return (int) $override >= 24 ? 24 : ((int) $override >= 8 ? 8 : 4);
        }

        // TERM=dumb: the terminal cannot render styling at all.
        if (strtolower(getenv('TERM') ?: '') === 'dumb') {
            return 4;
        }

        // ---------------------------------------------------------------------
        // 1) Explicit truecolor advertisements, valid on every platform
        //    (XShell, Git Bash, VS Code, iTerm2, MobaXterm, WSL, tmux, …)
        // ---------------------------------------------------------------------
        $colorterm = strtolower(getenv('COLORTERM') ?: '');
        if ($colorterm === 'truecolor' || $colorterm === '24bit') {
            return 24;
        }

        $term = strtolower(getenv('TERM') ?: '');
        if (str_contains($term, 'truecolor') || str_contains($term, '24bit')) {
            return 24;
        }

        $termProgram = getenv('TERM_PROGRAM') ?: '';
        if ($termProgram === 'iTerm.app' || $termProgram === 'vscode' || str_contains($termProgram, 'mintty')) {
            return 24;
        }

        if (getenv('WT_SESSION') || getenv('MobaXterm') || getenv('WSL_DISTRO_NAME')) {
            return 24;
        }

        // XShell -> Truecolor only if TERM is set correctly
        if (getenv('XDG_SESSION_TYPE') === 'x11' && str_contains($term, '256color')) {
            return 24;
        }

        // ---------------------------------------------------------------------
        // 2) 256-color advertisements. A TERM that names the palette makes no
        //    promise about truecolor, but its palette sequences are usable.
        // ---------------------------------------------------------------------
        if (str_contains($term, '256color')) {
            return 8;
        }

        // PuTTY: 256 colors at best — it never advertises truecolor
        if (getenv('PUTTY')) {
            return 8;
        }

        // ---------------------------------------------------------------------
        // 3) Windows console: VT100 support is the only remaining truecolor hint
        // ---------------------------------------------------------------------
        if (PHP_OS_FAMILY === 'Windows') {
            if (
                function_exists('sapi_windows_vt100_support') &&
                    @sapi_windows_vt100_support(STDOUT)
            ) {
                return 24;
            }

            // Classic console (conhost.exe) -> unreliable
            return 4;
        }

        // ---------------------------------------------------------------------
        // 4) Anything else (plain "xterm", "screen", "vt100", …) is 16 colors
        // ---------------------------------------------------------------------
        return 4;
    }

    // -------------------------------------------------------------------------
    //  Public configuration
    // -------------------------------------------------------------------------

    /** Enable or disable ANSI color output explicitly. */
    public function enableColors(bool $colors): void
    {
        $this->useColors = $colors;
    }

    /**
     * Force the terminal's color depth, e.g. to test down-conversion or to
     * correct a wrong auto-detection. Accepts 4 (16 colors), 8 (256 colors)
     * or 24 (truecolor).
     */
    public function setColorDepth(int $depth): void
    {
        $this->colorDepth = $depth >= 24 ? 24 : ($depth >= 8 ? 8 : 4);
    }

    /** Check whether ANSI color output is enabled. */
    public function hasColors(): bool
    {
        return $this->useColors;
    }

    /**
     * Number of colors the current terminal can render: 24 (truecolor),
     * 8 (256-color palette) or 4 (basic 16 colors). Useful for diagnostics
     * in tasks such as `about`.
     */
    public function colorDepth(): int
    {
        return $this->colorDepth;
    }

    // -------------------------------------------------------------------------
    //  Low-level ANSI helpers
    // -------------------------------------------------------------------------

    /**
     * Generate an ANSI escape code for a custom RGB color.
     *
     * @param string|int $r Either a hex color code (e.g. "#ff0000" or "bg:#00ff00" or "bg #00ff00") or the red component (0-255).
     * @param int|null $g The green component (0-255), required if $r is not a hex code.
     * @param int|null $b The blue component (0-255), required if $r is not a hex code.
     * @param bool $background Whether this color is for background (true) or foreground (false).
     * @return string The ANSI escape code for the specified color, or an empty string if colors are disabled or input is invalid.
     */
    public function color(string|int $r, ?int $g = null, ?int $b = null, bool $background = false): string
    {
        if (!$this->useColors) {
            return '';
        }

        $code = $background ? 48 : 38;

        // Hex-Mode?
        if ($g === null && $b === null) {
            $hex = (string) $r;

            if (str_starts_with($hex, 'bg')) {
                // Set Background explicitly
                $code = 48;
                $hex  = ltrim(substr($hex, 2), ' :;-');
            } elseif (str_starts_with($hex, 'fg')) {
                // Set Foreground explicitly
                $code = 38;
                $hex  = ltrim(substr($hex, 2), ' :;-');
            } elseif (str_starts_with($hex, "\033")) {
                // Already an ANSI code
                return $hex;
            }

            // Remove '#' character
            $hex = ltrim($hex, '#');

            // Short form #abc → #aabbcc
            if (strlen($hex) === 3) {
                $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
            }

            if (strlen($hex) !== 6) {
                return '';
            }

            $r = hexdec(substr($hex, 0, 2));
            $g = hexdec(substr($hex, 2, 2));
            $b = hexdec(substr($hex, 4, 2));
        }

        if ($this->colorDepth < 24) {
            return $this->paletteColor((int) $r, (int) $g, (int) $b, $code === 48);
        }

        return "\033[{$code};2;{$r};{$g};{$b}m";
    }

    /**
     * Map an RGB triple onto the 256- or 16-color palette of the terminal.
     *
     * Emitting a \033[38;2;R;G;Bm sequence to a terminal that only knows the
     * 256-color palette is not merely lossy: the terminal reads the
     * parameters as separate SGR codes — 2 becomes dim and a 44 among them
     * becomes a blue background. Down-converting keeps the intended hue.
     */
    protected function paletteColor(int $r, int $g, int $b, bool $background): string
    {
        $r = max(0, min(255, $r));
        $g = max(0, min(255, $g));
        $b = max(0, min(255, $b));
        $code = $background ? 48 : 38;

        if ($this->colorDepth >= 8) {
            // 6x6x6 color cube, plus the 24-step grey ramp on top of it.
            $to6   = static fn(int $v): int => (int) round($v / 255 * 5);
            $index = 16 + 36 * $to6($r) + 6 * $to6($g) + $to6($b);
            $grey  = (int) round(($r + $g + $b) / 3);

            if (abs($r - $g) < 12 && abs($g - $b) < 12) {
                $index = 232 + intdiv(max(0, min(255, $grey - 8)), 10);
                $index = min(255, $index);
            }

            return "\033[{$code};5;{$index}m";
        }

        // Basic 16 colors: nearest entry of the ANSI palette.
        static $palette = [
            [0, 0, 0], [128, 0, 0], [0, 128, 0], [128, 128, 0],
            [0, 0, 128], [128, 0, 128], [0, 128, 128], [192, 192, 192],
            [128, 128, 128], [255, 0, 0], [0, 255, 0], [255, 255, 0],
            [0, 0, 255], [255, 0, 255], [0, 255, 255], [255, 255, 255],
        ];

        $best     = 0;
        $bestDist = PHP_INT_MAX;
        foreach ($palette as $i => [$pr, $pg, $pb]) {
            $dist = ($r - $pr) ** 2 + ($g - $pg) ** 2 + ($b - $pb) ** 2;
            if ($dist < $bestDist) {
                $bestDist = $dist;
                $best     = $i;
            }
        }

        $sgr = $best < 8
            ? ($background ? 40 : 30) + $best
            : ($background ? 100 : 90) + $best - 8;

        return "\033[{$sgr}m";
    }

    /**
     * Apply one or more named ANSI styles or a custom color to a string.
     * Style names: bold, dim, red, green, yellow, blue, magenta, cyan, white, gray, bred, bgreen, byellow, bcyan, bg-red, bg-green, bg-yellow, bg-blue, bg-magenta, bg-cyan, bg-white
     * Custom colors can be specified via hex code (e.g. "#ff0000" or "bg:#00ff00" or "bg #00ff00").
     *
     * When color support is disabled, the text is returned unchanged.
     */
    public function style(string $text, string ...$styles): string
    {
        if (!$this->useColors || empty($styles)) {
            return $text;
        }
        $open = '';
        foreach ($styles as $s) {
            // Named ANSI codes are always safe. Hex/RGB styles are only worth
            // emitting when the terminal has at least the 256-color palette to
            // map them onto — otherwise the named style stays the fallback, which
            // is exactly what the style lists in Console are written for.
            if (isset(self::ANSI[$s])) {
                $open .= self::ANSI[$s];
            } elseif ($this->colorDepth >= 8) {
                $open .= $this->color($s);
            }
        }
        return $open . $text . self::ANSI['reset'];
    }

    // -------------------------------------------------------------------------
    //  Raw output primitives
    // -------------------------------------------------------------------------

    /** Write text to stdout. */
    public function write(string $text = ''): void
    {
        echo $text;
    }

    /** Write a line to stdout (newline appended). */
    public function writeln(string $text = ''): void
    {
        echo $text . PHP_EOL;
    }

    /** Write text to stderr. */
    public function stderr(string $text): void
    {
        fwrite(STDERR, $text);
    }

    /** Write a line to stderr (newline appended). */
    public function stderrln(string $text): void
    {
        fwrite(STDERR, $text . PHP_EOL);
    }

    /** Write text to stdout. */
    public function stdout(string $text): void
    {
        fwrite(STDOUT, $text);
    }

    /** Write a line to stdout (newline appended). */
    public function stdoutln(string $text): void
    {
        fwrite(STDOUT, $text . PHP_EOL);
    }

    // -------------------------------------------------------------------------
    //  Styled convenience helpers
    // -------------------------------------------------------------------------

    /** Plain informational line. */
    public function line(string $text): void
    {
        $this->writeln($text);
    }

    /**
     * Write an informational message (cyan). Newline is appended automatically.
     */
    public function info(string $text): void
    {
        $this->writeln($this->style($text, ...static::STYLE_INFO));
    }

    /**
     * Write a success message (green). Newline is appended automatically.
     */
    public function success(string $text): void
    {
        $this->writeln($this->style($text, ...static::STYLE_SUCCESS));
    }

    /**
     * Write a warning message (yellow). Newline is appended automatically.
     */
    public function warn(string $text): void
    {
        $this->writeln($this->style($text, ...static::STYLE_WARN));
    }

    /**
     * Write an error message (white on red) to STDERR. Newline is appended automatically.
     */
    public function error(string $text): void
    {
        $this->stderrln($this->style($text, ...static::STYLE_ERROR));
    }

    /**
     * Write a muted / dimmed message. Newline is appended automatically.
     */
    public function muted(string $text): void
    {
        $this->writeln($this->style($text, ...static::STYLE_MUTED));
    }

    /**
     * Print a simple table with unicode-aware column width calculation.
     * @param array $headers The table headers as a numeric array.
     * @param array $rows The table rows as numeric arrays.
     */
    public function printTable(array $headers, array $rows): void
    {
        $cols   = count($headers);
        $widths = array_fill(0, $cols, 0);

        $visibleLen = static function (string $s): int {
            return mb_strwidth(preg_replace('/\e\[[0-9;]*m/', '', $s) ?? '');
        };

        for ($i = 0; $i < $cols; $i++) {
            $widths[$i] = $visibleLen($headers[$i]);
        }
        foreach ($rows as $row) {
            for ($i = 0; $i < $cols; $i++) {
                $len = $visibleLen($row[$i] ?? '');
                if ($len > $widths[$i]) {
                    $widths[$i] = $len;
                }
            }
        }

        $pad = static function (string $s, int $w) use ($visibleLen): string {
            $p = $w - $visibleLen($s);
            return $p > 0 ? $s . str_repeat(' ', $p) : $s;
        };

        $printRow = function (array $cells) use ($cols, $pad, $widths): void {
            $line = '';
            for ($i = 0; $i < $cols; $i++) {
                $line .= '  ' . $pad($cells[$i] ?? '', $widths[$i]);
            }
            $this->line(rtrim($line));
        };

        $printRow($headers);
        $this->line('  ' . str_repeat('-', array_sum($widths) + 2 * $cols));
        foreach ($rows as $row) {
            $printRow($row);
        }
    }
}