<?php

declare(strict_types=1);

use SinaSaeedi\RuntimeMcp\Console\DoctorCommand;
use SinaSaeedi\RuntimeMcp\Console\InstallCommand;
use SinaSaeedi\RuntimeMcp\Console\KeyCommand;
use SinaSaeedi\RuntimeMcp\Console\TokenCommand;
use SinaSaeedi\RuntimeMcp\Tests\Support\Readme;

/*
 * 01-31, spec 9.1 and rule 17: README.md says what the package protects and what it does not, and it cannot drift from
 * the code. The tools and prompts tables come from the plugin registry, the requirements from CI's own files. In
 * tests/Feature/ (not tests/Docs/): phpunit.xml, tests/Pest.php and CI run only Unit, Feature, Integration and Arch.
 */

/** Spec 9.1 and the extra limits (01-10, 01-14, 01-15, 01-16, 01-27, 01-29): sentences that must stay, matched as Readme::flat() text. */
const README_REQUIRED = [
    'main message' => 'Today, your agent is safe on your servers only if it behaves. With this package, the server enforces the limits.',
    'position' => 'Boost knows your code. Runtime MCP knows your running app.',
    'LLM vendor' => "Every tool result goes to your agent's LLM vendor.",
    'masked columns, scoped' => 'Columns in `masked_columns` never reach the vendor through the database tools',
    'other tools' => 'Use a separate agent profile without outbound tools for production sessions.',
    'custom tools' => 'Custom tools that call external systems.',
    'app code, scoped' => 'so an accidental write from an observer, an accessor or your own tool fails, on the default connection and on each connection you list in `read_only_transactions.connections`.',
    'covered connections' => 'blocks database writes on the default connection and on each connection you list in `read_only_transactions.connections`',
    'not blocked' => 'It does not block queue pushes to Redis, cache writes to Redis, file writes, or outbound HTTP or SOAP calls from app code.',
    'accidental writes' => 'The transaction stops accidental writes: app code that turns read-only off, reconnects, or opens its own database connection can still write.',
    'relaxed fallback' => 'in a relaxed environment (`local` and `testing` by default), an unset `database.connection`, or one that names the default connection, is only a warning, and the tools that read the database then use the default connection, so the column grants and `masked_columns` do not apply there.',
    'key per server' => 'so a key made for staging does not work on production, unless you add its hash there too.',
    'key revoke' => 'To revoke it, remove its pair from `.env` and redeploy (run `php artisan config:cache` again if you cache your config).',
    'row width' => "A single huge value in one row is bounded by the database and PHP's `memory_limit`.",
    'SELECT-style' => 'On MySQL and MariaDB, `db_query` runs SELECT-style queries only.',
    'MariaDB order' => 'On MariaDB, put a `LIMIT` inside an ordered query.',
    'install line' => "```bash\ncomposer require sinasaeedi/laravel-runtime-mcp\n```",
    'beta line' => 'Before v1.0.0: `composer require sinasaeedi/laravel-runtime-mcp:^1.0@beta`.',
    'GIF' => '](docs/assets/failed-jobs.gif)',
    'inventory' => '[security test inventory](tests/Security/README.md)',
];

/** The README's `## ` sections, in this order: "What this does not protect against" directly after "Why is this safe?". */
const README_SECTIONS = [
    'Why is this safe?',
    'What this does not protect against',
    'Quick start',
    'Tools',
    'Many environments',
    'Prompts',
    'Auth',
    'Already use `laravel/mcp`?',
    'How it compares',
    'Requirements',
    'Roadmap',
    'Links',
];

/** The first cell of each comparison row (spec 9.1, and both packages named laravel-telescope-mcp, Sina 2026-11-25). */
const README_COMPARED = [
    '**Runtime MCP** (this package)',
    '[`laravel/mcp`](https://laravel.com/docs/13.x/mcp)',
    '[Laravel Nightwatch MCP](https://nightwatch.laravel.com/docs/mcp-server)',
    '[Laravel Boost](https://laravel.com/docs/13.x/boost)',
    '[`lucianotonet/laravel-telescope-mcp`](https://github.com/lucianotonet/laravel-telescope-mcp)',
    '[`skylence/laravel-telescope-mcp`](https://github.com/skylence-org/laravel-telescope-mcp)',
];

/** The public Markdown files of this story: README.md and the GIF recording script. */
const README_FILES = ['README.md', 'docs/assets/README.md'];

it('RC1 holds no phrase that promises what the package cannot prove', function (string $phrase) {
    foreach (README_FILES as $file) {
        expect(Readme::flat(Readme::read($file)))->not->toContain($phrase);
    }
})->with(Readme::FORBIDDEN);

it('RC2 keeps each sentence of spec 9.1 and each honest limit', function (string $sentence) {
    $text = Readme::read();

    expect(str_contains($sentence, "\n") ? $text : Readme::flat($text))
        ->toContain(str_contains($sentence, "\n") ? $sentence : Readme::flat($sentence));
})->with(README_REQUIRED);

it('RC3 has its sections in order, with "What this does not protect against" directly after "Why is this safe?"', function () {
    expect(Readme::sections(Readme::read()))->toBe(README_SECTIONS);
});

it('RC4 lists every tool of every plugin, in registry order, with its plugin, tier, ability and release', function () {
    $block = Readme::block(Readme::read(), 'tools');

    expect(Readme::header($block))->toBe(['Tool', 'Plugin', 'Tier', 'Ability', 'What it returns', 'Since']);

    $rows = Readme::rows($block);
    $want = array_map(fn (array $tool): array => ["`{$tool[0]}`", $tool[1], "`{$tool[2]}`", "`{$tool[3]}`"], Readme::tools());

    expect(array_map(fn (array $row): array => array_slice($row, 0, 4), $rows))->toBe($want);

    foreach ($rows as $row) {
        expect($row)->toHaveCount(6)
            ->and($row[4])->not->toBe('')
            ->and($row[5])->toBe('v1.0.0');
    }
});

it('RC5 lists every built-in prompt, in registry order, with its plugin and the tools it needs', function () {
    $block = Readme::block(Readme::read(), 'prompts');

    expect(Readme::header($block))->toBe(['Prompt', 'Plugin', 'Tools it needs'])
        ->and(Readme::rows($block))->toBe(array_map(
            fn (array $prompt): array => ["`{$prompt[0]}`", $prompt[1], implode(', ', array_map(fn (string $tool): string => "`{$tool}`", $prompt[2]))],
            Readme::prompts(),
        ));
});

it('RC6 names exactly the PHP versions of the CI matrix, the Laravel floors of composer.json and the databases CI runs', function () {
    expect(Readme::block(Readme::read(), 'requirements'))->toBe(Readme::requirements());
});

it('RC7 names no internal story, no private folder, no real key and no key hash', function () {
    foreach (README_FILES as $file) {
        $text = Readme::read($file);

        expect($text)->not->toMatch('/(?<![\w.-])0\d-\d{2}(?![\w-])/')
            ->and($text)->not->toContain('user-stories')
            ->and($text)->not->toMatch('#(?<![\w.-])specs/#')
            ->and($text)->not->toMatch('/rmcp_[A-Za-z0-9_-]{16,}/')
            ->and($text)->not->toMatch('/\b[0-9a-f]{64}\b/');
    }
});

it('RC8 links only to files that exist, or that later work writes, and to anchors that exist', function () {
    foreach (README_FILES as $file) {
        $dir = dirname($file);

        foreach (Readme::links(Readme::read($file)) as $target) {
            $parts = explode('#', $target, 2);
            $path = $parts[0];
            $anchor = $parts[1] ?? null;
            $relative = $dir === '.' ? $path : $dir.'/'.$path;

            if (in_array($relative, Readme::pending(), true)) {
                continue;
            }

            expect(file_exists(Readme::root().'/'.$relative))->toBeTrue("{$file} links to [{$target}], which does not exist.");

            if ($anchor !== null) {
                expect(Readme::anchors(Readme::read($relative)))->toContain($anchor);
            }
        }
    }

    expect(array_filter(Readme::pending(), fn (string $path): bool => ! str_contains(Readme::read(), "]({$path}")))->toBe([]);
});

it('RC9 compares the five products of spec 9.1 (both telescope packages), with no empty cell and a dated list of sources', function () {
    $text = Readme::read();
    $rows = Readme::rows(Readme::block($text, 'comparison'));

    expect(array_column($rows, 0))->toBe(README_COMPARED);

    foreach ($rows as $row) {
        expect($row)->toHaveCount(7)
            ->and(array_filter($row, fn (string $cell): bool => $cell === ''))->toBe([]);
    }

    $after = substr($text, (int) strpos($text, '<!-- comparison:end -->'));
    $sources = (string) strstr($after, '## Requirements', true);

    expect($sources)->toMatch('/^As of \d{4}-\d{2}-\d{2}\. /m');

    foreach (README_COMPARED as $cell) {
        if (preg_match('/\]\((https:[^)]+)\)/', $cell, $match) === 1) {
            expect($sources)->toContain("]({$match[1]})");
        }
    }
});

it('RC10 keeps the recorded GIF out of the Composer package', function () {
    expect(Readme::read('.gitattributes'))->toMatch('#^/docs/assets\s+export-ignore$#m');
});

it('RC11 has a recording script that follows the three tools of the GIF, in order', function () {
    $script = Readme::read('docs/assets/README.md');
    $prompts = (string) strstr($script, '## The three prompts');
    $at = array_map(fn (string $tool): int|false => strpos($prompts, "`{$tool}`"), ['queue_failed_jobs_summary', 'queue_failed_job_show', 'logs_search']);

    expect($at)->not->toContain(false)
        ->and($at)->toBe(array_values(collect($at)->sort()->all()))
        ->and($script)->toContain('docs/assets/failed-jobs.gif');
});

it('RC12 names the commands by their real names', function () {
    $text = Readme::read();

    foreach ([InstallCommand::NAME, DoctorCommand::NAME, KeyCommand::NAME, TokenCommand::NAME] as $command) {
        expect($text)->toContain("php artisan {$command}");
    }
});
