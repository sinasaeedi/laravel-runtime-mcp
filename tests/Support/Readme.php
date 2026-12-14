<?php

declare(strict_types=1);

namespace SinaSaeedi\RuntimeMcp\Tests\Support;

use FilesystemIterator;
use PHPUnit\Framework\Assert;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SinaSaeedi\RuntimeMcp\Plugins\PluginRegistry;
use SinaSaeedi\RuntimeMcp\Prompts\Contracts\RuntimePrompt;
use SinaSaeedi\RuntimeMcp\Tools\Contracts\RuntimeTool;
use SplFileInfo;
use Symfony\Component\Yaml\Yaml;

/**
 * 01-31: reads the package's own Markdown files (README.md, docs/) for the docs tests in tests/Feature/Docs/. Every path
 * is relative to the package root, never to the Testbench app. 01-32 reuses FORBIDDEN, the block and table readers and
 * the links reader for docs/, and adds docs(), resolve(), headings() and configKeys().
 */
final class Readme
{
    /**
     * Rule 17: phrasings that promise what the package cannot prove. Matched in lower case, with every run of white
     * space as one space, so a line break inside a phrase does not hide it.
     */
    public const FORBIDDEN = [
        'never leaves your servers',
        'never leaves your infrastructure',
        'never leaves your server',
        '100% secure',
        'cannot leak',
        'blocks all writes',
        'all writes are blocked',
        'redacts secrets',
        'redacts all secrets',
        'redacts every secret',
    ];

    /**
     * Links of README.md and docs/ to files that later work writes, relative to the package root. A link to any other
     * missing file fails. 01-33 wrote SECURITY.md and CHANGELOG.md and added the recorded GIF, so nothing waits now.
     * The tests read it through pending(), whose type stays list<string> while the list is empty.
     */
    public const PENDING = [];

    /**
     * PENDING as a list of paths.
     *
     * @return list<string>
     */
    public static function pending(): array
    {
        return self::PENDING;
    }

    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    public static function read(string $path = 'README.md'): string
    {
        $text = file_get_contents(self::root().'/'.$path);

        if ($text === false) {
            throw new RuntimeException("Cannot read [{$path}].");
        }

        return $text;
    }

    /** Lower case, every run of white space as one space: the form FORBIDDEN and the required sentences are matched in. */
    public static function flat(string $text): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', ' ', $text));
    }

    /** The text between `<!-- $name:start -->` and `<!-- $name:end -->`, trimmed. Fails when the pair is not there once. */
    public static function block(string $text, string $name): string
    {
        $start = "<!-- {$name}:start -->";
        $end = "<!-- {$name}:end -->";
        Assert::assertSame(1, substr_count($text, $start), "The text must hold {$start} once.");
        Assert::assertSame(1, substr_count($text, $end), "The text must hold {$end} once.");
        $from = (int) strpos($text, $start) + strlen($start);

        return trim(substr($text, $from, (int) strpos($text, $end) - $from));
    }

    /**
     * The rows of the one Markdown table in $block, without its header and separator rows: each row is its cells,
     * trimmed. A cell holds no `|`.
     *
     * @return list<list<string>>
     */
    public static function rows(string $block): array
    {
        $rows = [];

        foreach (explode("\n", $block) as $line) {
            if (! str_starts_with($line, '|')) {
                continue;
            }

            $rows[] = array_map(trim(...), explode('|', trim(trim($line), '|')));
        }

        Assert::assertGreaterThanOrEqual(2, count($rows), 'The table has no header and separator rows.');

        return array_slice($rows, 2);
    }

    /**
     * The header cells of the one Markdown table in $block.
     *
     * @return list<string>
     */
    public static function header(string $block): array
    {
        foreach (explode("\n", $block) as $line) {
            if (str_starts_with($line, '|')) {
                return array_map(trim(...), explode('|', trim(trim($line), '|')));
            }
        }

        Assert::fail('The block holds no table.');
    }

    /**
     * The `## ` headings, in order, outside fenced code blocks.
     *
     * @return list<string>
     */
    public static function sections(string $text): array
    {
        $sections = [];
        $fenced = false;

        foreach (explode("\n", $text) as $line) {
            if (str_starts_with(ltrim($line), '```')) {
                $fenced = ! $fenced;

                continue;
            }

            if (! $fenced && str_starts_with($line, '## ')) {
                $sections[] = substr($line, 3);
            }
        }

        return $sections;
    }

    /**
     * GitHub's anchor of a heading: lower case, punctuation dropped (except `-` and `_`), each space a `-`.
     */
    public static function anchor(string $heading): string
    {
        $text = mb_strtolower(trim($heading));
        $text = (string) preg_replace('/[^\p{L}\p{N}\s_-]/u', '', $text);

        return str_replace(' ', '-', $text);
    }

    /**
     * Every heading anchor of a Markdown file (any level), outside fenced code blocks.
     *
     * @return list<string>
     */
    public static function anchors(string $text): array
    {
        $anchors = [];
        $fenced = false;

        foreach (explode("\n", $text) as $line) {
            if (str_starts_with(ltrim($line), '```')) {
                $fenced = ! $fenced;

                continue;
            }

            if (! $fenced && preg_match('/^#{1,6} (.+)$/', $line, $match) === 1) {
                $anchors[] = self::anchor($match[1]);
            }
        }

        return $anchors;
    }

    /**
     * The relative link targets of a Markdown text (`[text](target)` and `![alt](target)`): no scheme, no `#` alone,
     * no `mailto:`.
     *
     * @return list<string>
     */
    public static function links(string $text): array
    {
        preg_match_all('/\]\(([^)\s]+)\)/', $text, $matches);

        return array_values(array_filter(
            $matches[1],
            fn (string $target): bool => preg_match('#^[a-z][a-z0-9+.-]*:#i', $target) !== 1 && ! str_starts_with($target, '#'),
        ));
    }

    /**
     * 01-32: every Markdown file under docs/ (also docs/assets/), relative to the package root, sorted.
     *
     * @return list<string>
     */
    public static function docs(): array
    {
        $files = [];
        $root = self::root();
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/docs', FilesystemIterator::SKIP_DOTS));

        foreach ($items as $item) {
            if ($item instanceof SplFileInfo && $item->isFile() && $item->getExtension() === 'md') {
                $files[] = substr($item->getPathname(), strlen($root) + 1);
            }
        }

        sort($files);

        return $files;
    }

    /**
     * 01-32: the path of a relative link target, from the file that holds it, relative to the package root: `.` and
     * `..` resolved, a trailing `/` dropped. "docs/install.md" + "../SECURITY.md" is "SECURITY.md". Null when the target
     * leaves the package root.
     */
    public static function resolve(string $file, string $target): ?string
    {
        $parts = [];
        $dir = dirname($file);

        foreach (explode('/', ($dir === '.' ? '' : $dir.'/').$target) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                if ($parts === []) {
                    return null;
                }

                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        return implode('/', $parts);
    }

    /**
     * 01-32: every heading of a Markdown text, outside fenced code blocks: [level, text], in order.
     *
     * @return list<array{int, string}>
     */
    public static function headings(string $text): array
    {
        $headings = [];
        $fenced = false;

        foreach (explode("\n", $text) as $line) {
            if (str_starts_with(ltrim($line), '```')) {
                $fenced = ! $fenced;

                continue;
            }

            if (! $fenced && preg_match('/^(#{1,6}) (.+)$/', $line, $match) === 1) {
                $headings[] = [strlen($match[1]), $match[2]];
            }
        }

        return $headings;
    }

    /**
     * 01-32: every leaf key of config/runtime-mcp.php as a dotted path, in file order. The walk goes into an array with
     * string keys (`auth`, `database`, `plugins`); a list, an empty array and a scalar are leaves, and so is
     * `rate_limits.per_tool`, whose keys are tool names.
     *
     * @return list<string>
     */
    public static function configKeys(): array
    {
        $config = require self::root().'/config/runtime-mcp.php';
        Assert::assertIsArray($config, 'config/runtime-mcp.php returns no array.');

        return self::leaves($config, '');
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return list<string>
     */
    private static function leaves(array $value, string $prefix): array
    {
        $keys = [];

        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                continue;
            }

            $path = $prefix.$key;

            if (is_array($item) && $item !== [] && ! array_is_list($item) && $path !== 'rate_limits.per_tool') {
                $keys = [...$keys, ...self::leaves($item, $path.'.')];

                continue;
            }

            $keys[] = $path;
        }

        return $keys;
    }

    /**
     * Every tool of every plugin, on or off, in registry order: [name, plugin, tier, ability].
     *
     * @return list<array{string, string, string, string}>
     */
    public static function tools(): array
    {
        $tools = [];

        foreach (app(PluginRegistry::class)->all() as $plugin) {
            foreach ($plugin->tools() as $class) {
                $tool = app($class);
                Assert::assertInstanceOf(RuntimeTool::class, $tool);
                $tools[] = [$tool->name(), $plugin->name(), $tool->tier()->value, $tool->ability()];
            }
        }

        return $tools;
    }

    /**
     * Every built-in prompt of every plugin, on or off, in registry order: [name, plugin, tools it needs].
     *
     * @return list<array{string, string, list<string>}>
     */
    public static function prompts(): array
    {
        $prompts = [];

        foreach (app(PluginRegistry::class)->all() as $plugin) {
            foreach ($plugin->prompts() as $class) {
                $prompt = app($class);
                Assert::assertInstanceOf(RuntimePrompt::class, $prompt);
                $prompts[] = [$prompt->name(), $plugin->name(), $prompt->tools()];
            }
        }

        return $prompts;
    }

    /**
     * The requirements block as CI proves it: the PHP versions of the `tests` job matrix (with the lowest PHP of each
     * Laravel major that the matrix excludes for a lower one), the Laravel floors of composer.json, and the database
     * images of docker-compose.yml.
     */
    public static function requirements(): string
    {
        $matrix = self::yaml('.github/workflows/tests.yml', 'jobs.tests.strategy.matrix');
        $php = self::strings($matrix['php'] ?? null, 'matrix.php');
        $laravel = self::strings($matrix['laravel'] ?? null, 'matrix.laravel');
        $exclude = is_array($matrix['exclude'] ?? null) ? $matrix['exclude'] : [];
        usort($php, fn (string $a, string $b): int => version_compare($a, $b));

        $needs = [];

        foreach ($laravel as $line) {
            $major = rtrim($line, '.*');
            $excluded = [];

            foreach ($exclude as $rule) {
                if (is_array($rule) && ($rule['laravel'] ?? null) === $line && is_string($rule['php'] ?? null)) {
                    $excluded[] = $rule['php'];
                }
            }

            $allowed = array_values(array_diff($php, $excluded));

            if ($allowed !== [] && $allowed[0] !== $php[0]) {
                $needs[] = "Laravel {$major} needs PHP {$allowed[0]} or later";
            }
        }

        $phpLine = '- PHP '.self::join($php).($needs === [] ? '' : ' ('.implode('; ', $needs).')');

        $composer = json_decode(self::read('composer.json'), true);
        $constraint = is_array($composer) && is_array($composer['require'] ?? null) ? ($composer['require']['illuminate/support'] ?? null) : null;
        Assert::assertIsString($constraint, 'composer.json requires illuminate/support.');
        $floors = [];

        foreach (explode('|', $constraint) as $part) {
            Assert::assertMatchesRegularExpression('/^\^(\d+)\.\d+\.\d+$/', $part, "A floor of illuminate/support is not ^M.m.p: [{$part}].");
            $floors[] = explode('.', substr($part, 1))[0].' (from '.substr($part, 1).')';
        }

        Assert::assertSame(array_map(fn (string $line): string => rtrim($line, '.*'), $laravel), array_map(fn (string $floor): string => explode(' ', $floor)[0], $floors), 'The CI matrix and composer.json name other Laravel majors.');
        $laravelLine = '- Laravel '.self::join($floors);

        $services = self::yaml('docker-compose.yml', 'services');
        $names = ['postgres' => 'PostgreSQL', 'mysql' => 'MySQL', 'mariadb' => 'MariaDB'];
        $versions = [];

        foreach ($services as $service) {
            $image = is_array($service) ? ($service['image'] ?? null) : null;
            Assert::assertIsString($image, 'Every docker-compose.yml service has an image.');
            [$name, $version] = explode(':', $image) + [1 => ''];
            Assert::assertArrayHasKey($name, $names, "Unknown database image [{$image}].");
            $versions[$names[$name]][] = $version;
        }

        $databases = [];

        foreach ($names as $label) {
            if (isset($versions[$label])) {
                usort($versions[$label], fn (string $a, string $b): int => version_compare($a, $b));
                $databases[] = $label.' '.self::join($versions[$label]);
            }
        }

        return $phpLine."\n".$laravelLine."\n".'- '.implode(', ', $databases);
    }

    /**
     * "a", "a and b", "a, b and c".
     *
     * @param  list<string>  $items
     */
    private static function join(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items).' and '.$last;
    }

    /** @return array<array-key, mixed> */
    private static function yaml(string $path, string $key): array
    {
        $value = data_get(Yaml::parseFile(self::root().'/'.$path), $key);
        Assert::assertIsArray($value, "[{$path}] has no [{$key}].");

        return $value;
    }

    /** @return list<string> */
    private static function strings(mixed $value, string $name): array
    {
        Assert::assertIsArray($value, "[{$name}] is not a list.");
        $strings = [];

        foreach ($value as $item) {
            Assert::assertIsString($item, "[{$name}] holds a value that is not a string.");
            $strings[] = $item;
        }

        return $strings;
    }
}
