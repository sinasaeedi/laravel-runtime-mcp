<?php

declare(strict_types=1);

use SinaSaeedi\RuntimeMcp\Tests\Support\Readme;

/*
 * 01-32, rule 17: docs/ claims no protection that the package cannot prove, names no private story, and holds no key;
 * the threat model has one section per threat of spec 9.2, each with its three parts.
 */

/** Spec 9.2's nine threats, in its words and order, and the tenth of 01-32 (Decisions) after unauthorized access. */
const THREATS = [
    'Data leak',
    'Data change through app code',
    'Prompt injection',
    'Resource abuse',
    'Unauthorized access, including DNS rebinding',
    'A second path for app data',
    "Exfiltration through the agent's other tools",
    'Data that goes to the LLM vendor',
    'Self-approval of writes',
    'Confusion between environments',
];

/** The three parts of each threat section (spec 9.2: the controls, and what stays outside the package's control). */
const THREAT_PARTS = ['Threat', 'Controls', "Outside this package's control"];

it('DK1 holds no phrase that promises what the package cannot prove', function () {
    $found = [];

    foreach (Readme::docs() as $file) {
        $text = Readme::flat(Readme::read($file));

        foreach (Readme::FORBIDDEN as $phrase) {
            if (str_contains($text, $phrase)) {
                $found[] = "{$file}: {$phrase}";
            }
        }
    }

    expect($found)->toBe([]);
});

it('DK2 names no internal story, no private folder, no real key and no key hash', function () {
    foreach (Readme::docs() as $file) {
        $text = Readme::read($file);

        expect($text)->not->toMatch('/(?<![\w.-])0\d-\d{2}(?![\w-])/', $file)
            ->and(str_contains($text, 'user-stories'))->toBeFalse($file)
            ->and($text)->not->toMatch('#(?<![\w.-])specs/#', $file)
            ->and($text)->not->toMatch('/rmcp_[A-Za-z0-9_-]{16,}/', $file)
            ->and($text)->not->toMatch('/\b[0-9a-f]{64}\b/', $file);
    }
});

it('DK3 has one section per threat, in order, each with its three parts, then the known limits', function () {
    $headings = Readme::headings(Readme::read('docs/threat-model.md'));
    $sections = array_values(array_map(fn (array $heading): string => $heading[1], array_filter($headings, fn (array $heading): bool => $heading[0] === 2)));
    $threats = array_values(array_filter($sections, fn (string $section): bool => in_array($section, THREATS, true)));

    expect($threats)->toBe(THREATS);

    foreach (THREATS as $threat) {
        $at = array_search([2, $threat], $headings, true);
        expect($at)->toBeInt();

        $parts = [];

        for ($i = (int) $at + 1; $i < count($headings) && $headings[$i][0] > 2; $i++) {
            if ($headings[$i][0] === 3) {
                $parts[] = $headings[$i][1];
            }
        }

        expect($parts)->toBe(THREAT_PARTS, $threat);
    }

    $after = array_slice($sections, (int) array_search(THREATS[count(THREATS) - 1], $sections, true) + 1);

    expect($after)->toContain('Known limits found while building v1.0.0');
});
