<?php

declare(strict_types=1);

use SinaSaeedi\RuntimeMcp\Tests\Support\Readme;

/*
 * 01-32, spec 9.2 and rule 17: every link of docs/ leads somewhere, so a reviewer can follow each control of the threat
 * model to its code and its tests. README.md stays with ReadmeClaimsTest RC8.
 */

it('DL1 links only to files that exist, or that later work writes, and to anchors that exist', function () {
    $broken = [];

    foreach (Readme::docs() as $file) {
        $text = Readme::read($file);

        // Readme::links() leaves out a link to the same page (RC8 shares it), so its anchor is checked here.
        preg_match_all('/\]\(#([^)\s]+)\)/', $text, $local);

        foreach ($local[1] as $anchor) {
            if (! in_array($anchor, Readme::anchors($text), true)) {
                $broken[] = "{$file}: [#{$anchor}] has no heading on this page";
            }
        }

        foreach (Readme::links($text) as $target) {
            $parts = explode('#', $target, 2);
            $anchor = $parts[1] ?? null;
            $path = Readme::resolve($file, $parts[0]);

            if ($path === null) {
                $broken[] = "{$file}: [{$target}] leaves the package";

                continue;
            }

            if (in_array($path, Readme::pending(), true)) {
                continue;
            }

            if (! file_exists(Readme::root().'/'.$path)) {
                $broken[] = "{$file}: [{$target}] does not exist";

                continue;
            }

            if ($anchor !== null && ! in_array($anchor, Readme::anchors(Readme::read($path)), true)) {
                $broken[] = "{$file}: [{$target}] has no heading for #{$anchor}";
            }
        }
    }

    expect(Readme::docs())->toContain('docs/README.md', 'docs/threat-model.md')
        ->and($broken)->toBe([]);
});

it('DL2 links to no line of a file, because line numbers drift', function () {
    $lines = [];

    foreach (Readme::docs() as $file) {
        foreach (Readme::links(Readme::read($file)) as $target) {
            if (preg_match('/#L\d/', $target) === 1) {
                $lines[] = "{$file}: [{$target}]";
            }
        }
    }

    expect($lines)->toBe([]);
});

it('DL3 has an index that links every page of docs/', function () {
    $links = Readme::links(Readme::read('docs/README.md'));
    $pages = array_values(array_filter(
        Readme::docs(),
        fn (string $file): bool => dirname($file) === 'docs' && $file !== 'docs/README.md',
    ));

    $missing = array_values(array_filter(
        $pages,
        fn (string $page): bool => ! in_array(basename($page), array_map(fn (string $link): string => explode('#', $link, 2)[0], $links), true),
    ));

    expect($pages)->not->toBe([])
        ->and($missing)->toBe([]);
});
