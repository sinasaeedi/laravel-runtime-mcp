<?php

declare(strict_types=1);

use SinaSaeedi\RuntimeMcp\Audit\Events\AuthFailed;
use SinaSaeedi\RuntimeMcp\Audit\Events\BootValidationFailed;
use SinaSaeedi\RuntimeMcp\Audit\Events\ToolCalled;
use SinaSaeedi\RuntimeMcp\Audit\Events\ToolDenied;
use SinaSaeedi\RuntimeMcp\Audit\Events\ToolFailed;
use SinaSaeedi\RuntimeMcp\Console\DoctorCommand;
use SinaSaeedi\RuntimeMcp\Console\InstallCommand;
use SinaSaeedi\RuntimeMcp\Console\KeyCommand;
use SinaSaeedi\RuntimeMcp\Console\MakeToolCommand;
use SinaSaeedi\RuntimeMcp\Console\TokenCommand;
use SinaSaeedi\RuntimeMcp\Principal;
use SinaSaeedi\RuntimeMcp\Prompts\Contracts\RuntimePrompt;
use SinaSaeedi\RuntimeMcp\Testing\RuntimeMcp;
use SinaSaeedi\RuntimeMcp\Tests\Support\Readme;
use SinaSaeedi\RuntimeMcp\Tools\Contracts\RuntimeTool;
use SinaSaeedi\RuntimeMcp\Tools\ResultEnvelope;
use SinaSaeedi\RuntimeMcp\Tools\Status;
use SinaSaeedi\RuntimeMcp\Tools\Tier;
use SinaSaeedi\RuntimeMcp\Tools\ToolInput;
use SinaSaeedi\RuntimeMcp\Tools\ToolResult;

/*
 * 01-33, spec 9.3, 10.1, 14 and rule 17: the security policy, the changelog, the release checklist and the fresh-app
 * check stay true of the code. The changelog's public API names every tool, ability, prompt, config key, envelope field
 * and public class the code has; the checklist has one row per spec 14 item; the script cuts install's output by
 * install's own markers. At the 1.0.0 entry, the beta lines and every pending row must be gone.
 */

/** The public files of the release, beside README.md and docs/ (01-31, 01-32). */
const RELEASE_FILES = ['SECURITY.md', 'CHANGELOG.md', 'release/v1.0.0-checklist.md'];

const RELEASE_SCRIPT = 'scripts/fresh-app-check.sh';

/** Spec 9.3 and Sina's response time (2026-12-02): sentences that must stay, matched as Readme::flat() text. */
const SECURITY_REQUIRED = [
    'private form' => '[the private report form](https://github.com/sinasaeedi/laravel-runtime-mcp/security/advisories/new)',
    'no public issue' => 'Do not open a public issue, discussion or pull request for a vulnerability',
    'no real secret' => 'Never send a real API key, token, password or customer data.',
    'supported' => 'The latest `1.x` minor release',
    'scope' => 'Anything that breaks the package\'s main promise, that the server enforces the limits, not the agent.',
    'out of scope' => 'The limits that the [threat model](docs/threat-model.md) documents',
    'acknowledge' => 'We acknowledge reports within 7 days.',
    'credit' => 'We credit reporters by name in the advisory, unless you ask us not to.',
];

/** Spec 14, in its order: the first column of the checklist. */
const SPEC_14 = [
    'All tools work on PostgreSQL and MySQL',
    'Every security requirement is built and tested',
    'The guard pipeline runs on every tool call (a test proves it)',
    'The Host and Origin checks work, and every rejected request is audited',
    'Every result and every audit entry names its environment; an unknown environment gets the strict rules',
    '`install`, `key`, `token` and `doctor` work on a fresh Laravel app; `doctor` catches a role with write rights and a sensitive column added after install',
    'Both auth drivers work; a Sanctum token with only `*` is refused',
    'The built-in prompts show in Claude Code as slash commands, and each one hides when one of its tools is denied',
    'Every tool declares the envelope as its `outputSchema`, and every result matches it (a test proves it)',
    'The guard pipeline runs on every wrapped tool and on every inner `execute_tools` call (a test proves it)',
    'A team can test a custom tool with the test kit, and `make-tool` writes that test',
    'No tool returns an empty result when it could not look (a test proves it)',
    'CI passes on the full matrix',
    'No outbound network calls from the package code (a test proves it)',
    'No rule is broken',
    'README, `docs/`, the threat model, `SECURITY.md` and `CHANGELOG.md` are complete',
    'A new user can install, configure and connect Claude Code in under 10 minutes',
    'The fresh-app check connects with a 2026-07-28 client and with a legacy client',
];

/** The pairs of the fresh-app check: both Laravel majors (spec 3.1) on each database CI runs. */
const FRESH_APP_PAIRS = [['12', 'PostgreSQL'], ['12', 'MySQL'], ['12', 'MariaDB'], ['13', 'PostgreSQL'], ['13', 'MySQL'], ['13', 'MariaDB']];

/** Every export-ignore line of .gitattributes: the dev files of 01-01, the GIF of 01-31, the release files here. */
const EXPORT_IGNORED = ['/.github', '/tests', '/.gitattributes', '/.gitignore', '/docker-compose.yml', '/phpstan.neon', '/phpunit.xml', '/pint.json', '/docs/assets', '/release', '/scripts'];

/** The PHP classes a team's code uses (spec 4.3, 5.3, 5.7, 5.11, 5.14, 7.4, 7.5): stable from 1.0.0 (spec 10.1, 11.1). */
const PUBLIC_CLASSES = [
    RuntimeTool::class, Tier::class, ToolInput::class, ToolResult::class, RuntimePrompt::class, Principal::class,
    ToolCalled::class, ToolDenied::class, ToolFailed::class, AuthFailed::class, BootValidationFailed::class,
    RuntimeMcp::class,
];

/** The beta install line of the README and docs/install.md (01-31 Q2): gone at the 1.0.0 entry. */
const BETA_LINE = 'Before v1.0.0: `composer require sinasaeedi/laravel-runtime-mcp:^1.0@beta`.';

/**
 * The newest entry of the changelog: from its first `## ` heading to the next one. An `[Unreleased]` entry with no
 * `### ` part is skipped: each tag puts an empty one on top, and the tagged entry below it is then the newest.
 */
function releaseNewestEntry(string $text): string
{
    $parts = preg_split('/^## /m', $text);
    $entries = array_slice($parts === false ? [] : $parts, 1);
    expect($entries)->not->toBe([], 'The changelog has no entry.');

    foreach ($entries as $entry) {
        if (! str_starts_with($entry, '[Unreleased]') || str_contains($entry, "\n### ")) {
            return '## '.$entry;
        }
    }

    return '';
}

/** The `### $name` part of a changelog entry, up to the next `### `. */
function releaseEntryPart(string $entry, string $name): string
{
    $at = strpos($entry, "### {$name}\n");
    expect($at)->not->toBeFalse("The newest changelog entry has no ### {$name} part.");
    $rest = substr($entry, (int) $at + strlen("### {$name}\n"));
    $next = strpos($rest, "\n### ");

    return $next === false ? $rest : substr($rest, 0, $next);
}

function releaseHasStableEntry(): bool
{
    return preg_match('/^## \[1\.0\.0\] - /m', Readme::read('CHANGELOG.md')) === 1;
}

it('RF1 has the security policy and the changelog, and no longer waits for them', function () {
    foreach ([...RELEASE_FILES, RELEASE_SCRIPT] as $file) {
        expect(file_exists(Readme::root().'/'.$file))->toBeTrue("{$file} does not exist.");
    }

    expect(Readme::pending())->not->toContain('SECURITY.md')
        ->and(Readme::pending())->not->toContain('CHANGELOG.md');
});

it('RF2 holds no phrase that promises too much, no internal story, no private folder, no key and no key hash', function () {
    foreach ([...RELEASE_FILES, RELEASE_SCRIPT] as $file) {
        $text = Readme::read($file);
        $flat = Readme::flat($text);

        foreach (Readme::FORBIDDEN as $phrase) {
            expect(str_contains($flat, $phrase))->toBeFalse("{$file} says [{$phrase}].");
        }

        expect($text)->not->toMatch('/(?<![\w.-])0\d-\d{2}(?![\w-])/')
            ->and($text)->not->toContain('user-stories')
            ->and($text)->not->toMatch('#(?<![\w.-])specs/#')
            ->and($text)->not->toMatch('/rmcp_[A-Za-z0-9_-]{16,}/')
            ->and($text)->not->toMatch('/\b[0-9a-f]{64}\b/');
    }
});

it('RF3 links only to files and anchors that exist', function () {
    $broken = [];

    foreach (RELEASE_FILES as $file) {
        foreach (Readme::links(Readme::read($file)) as $target) {
            $parts = explode('#', $target, 2);
            $path = Readme::resolve($file, $parts[0]);

            if ($path === null || ! file_exists(Readme::root().'/'.$path)) {
                $broken[] = "{$file}: [{$target}]";

                continue;
            }

            if (isset($parts[1]) && ! in_array($parts[1], Readme::anchors(Readme::read($path)), true)) {
                $broken[] = "{$file}: [{$target}] has no such heading";
            }
        }
    }

    expect($broken)->toBe([]);
});

it('RF4 keeps the private report path, the promise and the scope of the security policy', function (string $sentence) {
    expect(Readme::flat(Readme::read('SECURITY.md')))->toContain(Readme::flat($sentence));
})->with(SECURITY_REQUIRED);

it('RF5 keeps the changelog in Keep a Changelog form, newest first, each version linked', function () {
    $text = Readme::read('CHANGELOG.md');
    $sections = Readme::sections($text);
    $versions = [];

    expect(str_starts_with($text, "# Changelog\n"))->toBeTrue('CHANGELOG.md starts with "# Changelog".')
        ->and($sections)->not->toBe([]);

    foreach ($sections as $i => $heading) {
        if ($heading === '[Unreleased]') {
            expect($i)->toBe(0, '[Unreleased] is the first entry.');
            $versions[] = 'Unreleased';

            continue;
        }

        expect($heading)->toMatch('/^\[\d+\.\d+\.\d+(?:-beta\.\d+)?\] - \d{4}-\d{2}-\d{2}$/');
        $versions[] = substr($heading, 1, (int) strpos($heading, ']') - 1);
    }

    $released = array_values(array_filter($versions, fn (string $v): bool => $v !== 'Unreleased'));
    $sorted = $released;
    usort($sorted, fn (string $a, string $b): int => version_compare($b, $a));
    expect($released)->toBe($sorted);

    foreach ($versions as $version) {
        expect($text)->toMatch('#^\['.preg_quote($version, '#').'\]: https://github\.com/sinasaeedi/laravel-runtime-mcp/\S+$#m');
    }
});

it('RF6 names the whole public API in the newest changelog entry', function () {
    $api = releaseEntryPart(releaseNewestEntry(Readme::read('CHANGELOG.md')), 'Public API');
    $config = require Readme::root().'/config/runtime-mcp.php';
    expect($config)->toBeArray();
    $envelope = ResultEnvelope::fromResult(ToolResult::ok([]), 'testing')->toArray();
    $names = [
        ...array_keys((array) $config),
        ...array_keys($envelope),
        ...array_map(fn (Status $status): string => $status->value, Status::cases()),
        ...array_map(fn (Tier $tier): string => $tier->value, Tier::cases()),
        ...PUBLIC_CLASSES,
    ];

    foreach (Readme::tools() as [$tool, $plugin, , $ability]) {
        $names = [...$names, $tool, $plugin, $ability];
    }

    foreach (Readme::prompts() as [$prompt]) {
        $names[] = $prompt;
    }

    $missing = array_values(array_filter(array_unique($names), fn (string $name): bool => ! str_contains($api, "`{$name}`")));

    expect($missing)->toBe([]);
});

it('RF7 names every command and the supported versions as CI proves them, in the newest changelog entry', function () {
    $entry = releaseNewestEntry(Readme::read('CHANGELOG.md'));

    foreach ([InstallCommand::NAME, KeyCommand::NAME, TokenCommand::NAME, DoctorCommand::NAME, MakeToolCommand::NAME] as $command) {
        expect($entry)->toContain("`{$command}`");
    }

    expect(Readme::block($entry, 'requirements'))->toBe(Readme::requirements());
});

it('RF8 keeps the dev and release files out of the Composer package, and ships the rest', function () {
    preg_match_all('#^(\S+)\s+export-ignore$#m', Readme::read('.gitattributes'), $matches);

    expect($matches[1])->toBe(EXPORT_IGNORED);

    foreach (EXPORT_IGNORED as $path) {
        expect(file_exists(Readme::root().$path))->toBeTrue("{$path} is export-ignored but does not exist.");
    }
});

it('RF9 has one checklist row per spec 14 item, each with evidence whose test files exist, and every fresh-app pair', function () {
    $text = Readme::read('release/v1.0.0-checklist.md');
    $rows = Readme::rows(Readme::block($text, 'checklist'));

    expect(array_column($rows, 0))->toBe(SPEC_14);

    foreach ($rows as $row) {
        expect(trim($row[1] ?? ''))->not->toBe('', "[{$row[0]}] has no evidence.");
        preg_match_all('#`(tests/[^`]+\.php)`#', $row[1] ?? '', $files);

        foreach ($files[1] as $file) {
            expect(file_exists(Readme::root().'/'.$file))->toBeTrue("[{$row[0]}] names {$file}, which does not exist.");
        }
    }

    $fresh = Readme::rows(Readme::block($text, 'fresh-app'));
    expect(array_map(fn (array $row): array => [$row[0], $row[1] ?? ''], $fresh))->toBe(FRESH_APP_PAIRS);

    foreach ($fresh as $row) {
        expect($row[2] ?? '')->toStartWith('Passed');
    }
});

it('RF10 runs the fresh-app check in a strict environment, with install\'s own markers and the real command names', function () {
    $script = Readme::read(RELEASE_SCRIPT);
    $config = require Readme::root().'/config/runtime-mcp.php';
    expect($config)->toBeArray();
    $relaxed = data_get($config, 'environments.relaxed');
    expect($relaxed)->toBeArray();

    expect(str_starts_with($script, "#!/usr/bin/env bash\n"))->toBeTrue()
        ->and($script)->toContain("\nset -euo pipefail\n")
        ->and(fileperms(Readme::root().'/'.RELEASE_SCRIPT) & 0o111)->not->toBe(0, 'The script is not executable.')
        ->and($script)->toContain('set_env APP_ENV staging')
        ->and((array) $relaxed)->not->toContain('staging');

    $markers = [
        'SQL_BEGIN' => InstallCommand::SQL_BEGIN, 'SQL_END' => InstallCommand::SQL_END,
        'CONNECTION_BEGIN' => InstallCommand::CONNECTION_BEGIN, 'CONNECTION_END' => InstallCommand::CONNECTION_END,
        'ENV_BEGIN' => InstallCommand::ENV_BEGIN, 'ENV_END' => InstallCommand::ENV_END,
    ];

    foreach ($markers as $name => $marker) {
        expect($script)->toContain("\n{$name}='{$marker}'\n");
    }

    foreach ([InstallCommand::NAME, DoctorCommand::NAME, TokenCommand::NAME, MakeToolCommand::NAME] as $command) {
        expect($script)->toContain("artisan {$command}");
    }
});

it('RF11 drops the beta lines and every pending row at the 1.0.0 entry, and keeps them before it', function () {
    $checklist = Readme::read('release/v1.0.0-checklist.md');

    foreach (['README.md', 'docs/install.md'] as $file) {
        $hasBetaLine = str_contains(Readme::flat(Readme::read($file)), Readme::flat(BETA_LINE));
        expect($hasBetaLine)->toBe(! releaseHasStableEntry(), $hasBetaLine ? "{$file} still has the beta line." : "{$file} lost the beta line before 1.0.0.");
    }

    if (releaseHasStableEntry()) {
        expect(str_contains($checklist, 'Pending'))->toBeFalse('The checklist has a pending row at 1.0.0.');
    }
});

it('RF12 reads the tagged entry as the newest when an empty [Unreleased] is on top, and a started [Unreleased] when it has parts', function () {
    $entry = releaseNewestEntry(Readme::read('CHANGELOG.md'));
    $body = substr($entry, (int) strpos($entry, "\n"));
    $tagged = "# Changelog\n\n## [Unreleased]\n\n## [9.9.9] - 2099-01-01{$body}";
    $started = "# Changelog\n\n## [Unreleased]\n\n### Added\n\n- A tool.\n\n## [9.9.9] - 2099-01-01{$body}";

    expect(releaseNewestEntry($tagged))->toBe("## [9.9.9] - 2099-01-01{$body}")
        ->and(releaseEntryPart(releaseNewestEntry($tagged), 'Public API'))->toBe(releaseEntryPart($entry, 'Public API'))
        ->and(releaseNewestEntry($started))->toStartWith("## [Unreleased]\n\n### Added\n\n- A tool.\n");
});
