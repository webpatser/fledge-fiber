<?php

declare(strict_types=1);

/** @return array<string, array<string, mixed>> */
function securityAdvisories(): array
{
    $register = json_decode(
        file_get_contents(__DIR__.'/../../../security-advisories.json'),
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );

    return $register['advisories'];
}

it('lists advisories by their Packagist or GitHub id', function () {
    expect(securityAdvisories())->not->toBeEmpty();

    foreach (array_keys(securityAdvisories()) as $id) {
        expect($id)->toMatch('/\A(PKSA|GHSA)(-[a-z0-9]{4}){3}\z/');
    }
});

it('has the required keys, and at most an extra ghsa key, in every entry', function () {
    foreach (securityAdvisories() as $id => $entry) {
        // `ghsa` is optional: it lets a checker match an advisory that Packagist lists under another id.
        expect(array_keys(array_diff_key($entry, ['ghsa' => true])))
            ->toBe(['package', 'cve', 'title', 'status', 'fixed_in', 'note'], $id);

        if (array_key_exists('ghsa', $entry)) {
            expect($entry['ghsa'])->toMatch('/\AGHSA(-[a-z0-9]{4}){3}\z/', $id);
        }

        expect($entry['package'])->toStartWith('amphp/', $id);
        expect($entry['cve'] ?? 'CVE-2000-0000')->toMatch('/\ACVE-\d{4}-\d{4,}\z/', $id);
        expect(trim($entry['title']))->not->toBe('', $id);
        expect(trim($entry['note']))->not->toBe('', $id);
    }
});

it('repeats the id as ghsa when an entry is keyed by its GitHub id', function () {
    foreach (securityAdvisories() as $id => $entry) {
        if (str_starts_with($id, 'GHSA-')) {
            expect($entry['ghsa'] ?? null)->toBe($id);
        }
    }
});

it('names a four-segment version for fixed advisories and none for the others', function () {
    foreach (securityAdvisories() as $id => $entry) {
        expect($entry['status'])->toBeIn(['fixed', 'not-affected', 'affected'], $id);

        if ($entry['status'] === 'fixed') {
            expect($entry['fixed_in'])->toMatch('/\A\d+\.\d+\.\d+\.\d+\z/', $id);
        } else {
            expect($entry['fixed_in'])->toBeNull($id);
        }
    }
});
