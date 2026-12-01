<?php

declare(strict_types=1);

use SinaSaeedi\RuntimeMcp\Audit\Reason;
use SinaSaeedi\RuntimeMcp\Console\DoctorCommand;
use SinaSaeedi\RuntimeMcp\Console\InstallCommand;
use SinaSaeedi\RuntimeMcp\Console\KeyCommand;
use SinaSaeedi\RuntimeMcp\Console\MakeToolCommand;
use SinaSaeedi\RuntimeMcp\Console\TokenCommand;
use SinaSaeedi\RuntimeMcp\Security\BootValidator;
use SinaSaeedi\RuntimeMcp\Security\Redaction\Redactor;
use SinaSaeedi\RuntimeMcp\Tests\Support\Readme;

/*
 * 01-32, spec 9.2 and rule 17: docs/ cannot silently fall behind the code. Each list below comes from the code (the
 * config file, the plugin registry, the Reason enum, the redaction engine, the boot rules, the command names), so a new
 * key, tool, reason, marker, prompt, rule or command fails here until its page names it.
 */

/** The text that a list item must appear as: in backticks, so `path` does not match inside `allowed_hosts_path`. */
function docsCode(string $text): string
{
    return '`'.$text.'`';
}

it('DC1 names every key of config/runtime-mcp.php in docs/config.md', function () {
    $page = Readme::read('docs/config.md');
    $keys = Readme::configKeys();

    expect($keys)->toContain('auth.driver', 'database.masked_columns', 'rate_limits.per_tool', 'plugins.core', 'tools', 'catalog.enabled')
        ->and(array_values(array_filter($keys, fn (string $key): bool => ! str_contains($page, docsCode($key)))))->toBe([]);
});

it('DC2 lists every tool of every plugin in docs/tools.md, in registry order, with its tier, ability and release, and gives each its own section', function () {
    $page = Readme::read('docs/tools.md');
    $block = Readme::block($page, 'tools');

    expect(Readme::header($block))->toBe(['Tool', 'Plugin', 'Tier', 'Ability', 'Since']);

    $rows = Readme::rows($block);
    $want = array_map(fn (array $tool): array => ["`{$tool[0]}`", $tool[1], "`{$tool[2]}`", "`{$tool[3]}`", 'v1.0.0'], Readme::tools());

    expect($rows)->toBe($want);

    $sections = Readme::sections($page);

    foreach (Readme::tools() as $tool) {
        expect($sections)->toContain(docsCode($tool[0]));
    }
});

it('DC3 explains every audit reason code in docs/audit.md', function () {
    $page = Readme::read('docs/audit.md');
    $missing = array_values(array_filter(
        array_map(fn (Reason $reason): string => $reason->value, Reason::cases()),
        fn (string $code): bool => ! str_contains($page, docsCode($code)),
    ));

    expect(Reason::cases())->not->toBe([])
        ->and($missing)->toBe([]);
});

it('DC4 shows every redaction marker in docs/redaction.md', function () {
    $page = Readme::read('docs/redaction.md');
    $redactor = app(Redactor::class);
    $types = [...$redactor->markerTypes(), ...$redactor->extraMarkerTypes()];

    expect($types)->toContain('jwt', 'payload')
        ->and(array_values(array_filter($types, fn (string $type): bool => ! str_contains($page, docsCode("[redacted:{$type}]")))))->toBe([]);
});

it('DC5 gives every built-in prompt its own section in docs/prompts.md', function () {
    $sections = Readme::sections(Readme::read('docs/prompts.md'));

    expect(Readme::prompts())->not->toBe([]);

    foreach (Readme::prompts() as $prompt) {
        expect($sections)->toContain(docsCode($prompt[0]));
    }
});

it('DC6 names every boot rule by its id in docs/doctor.md', function () {
    $page = Readme::read('docs/doctor.md');
    $ids = array_map(fn (string $rule): string => $rule::ID, BootValidator::RULES);

    expect($ids)->toContain('api_keys.present', 'tools.reserved', 'prompts.tools')
        ->and(array_values(array_filter($ids, fn (string $id): bool => ! str_contains($page, docsCode($id)))))->toBe([]);
});

it('DC7 shows each command by its real name', function () {
    $docs = implode("\n", array_map(fn (string $file): string => Readme::read($file), Readme::docs()));

    foreach ([InstallCommand::NAME, KeyCommand::NAME, TokenCommand::NAME, DoctorCommand::NAME, MakeToolCommand::NAME] as $command) {
        expect($docs)->toContain("php artisan {$command}");
    }
});
