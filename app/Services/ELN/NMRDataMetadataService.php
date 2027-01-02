<?php

namespace App\Services\ELN;

/**
 * Metadata of samples sent by the NMR dataset browser of NMRKit (nmr-data.nmrxiv.org).
 *
 * It sends the same publication-metadata.json as NOBS: a schema.org Study with one Study in
 * hasPart, whose name is the sample's folder in the zip file. It adds which peak belongs to
 * which atom: a Dataset for each assigned spectrum in the hasPart of the substance, whose name
 * is the folder of the spectrum, with "assignments": {"atom_peaks": [{atom, peak, label}]}.
 */
class NMRDataMetadataService extends NOBSMetadataService
{
    private const MOST_PEAKS = 2000;

    public function getELNType(): string
    {
        return 'nmr-data';
    }

    public function extractStudies(array $metadata): array
    {
        $assignments = [];
        $parts = $metadata['hasPart'] ?? [];
        foreach (isset($parts['@type']) ? [$parts] : $parts as $part) {
            if (($part['@type'] ?? null) === 'Study') {
                $assignments[] = $this->extractAssignments($part['about']['hasPart'] ?? []);
            }
        }

        // The parent gives one entry for each Study, in the same order.
        return array_map(
            fn (array $study, array $assigned) => [...$study, 'assignments' => $assigned],
            parent::extractStudies($metadata),
            $assignments,
        );
    }

    /**
     * With what the page of the browser asks for as nmrXiv does: title, email address, role and ROR of the affiliation.
     */
    protected function extractAuthors(array $metadata): array
    {
        $roles = (array) config('doi.datacite.contributor_types');

        return array_map(fn (array $author, array $found) => [
            ...$found,
            'title' => $author['honorificPrefix'] ?? null,
            'email' => $author['email'] ?? null,
            'contributor_type' => in_array($author['roleName'] ?? null, $roles, true) ? $author['roleName'] : 'Researcher',
            'ror_id' => $author['affiliation']['@id'] ?? null,
        ], array_values($metadata['author'] ?? []), parent::extractAuthors($metadata));
    }

    /**
     * The assigned peaks by the name of the spectrum's folder, as Dataset::$assignments holds them.
     *
     * @return array<string, list<array{atom: string, peak: float, label: string}>>
     */
    private function extractAssignments(mixed $datasets): array
    {
        $found = [];
        foreach (is_array($datasets) ? $datasets : [] as $dataset) {
            $name = $dataset['name'] ?? null;
            $peaks = $dataset['assignments']['atom_peaks'] ?? null;
            if (! is_string($name) || ! is_array($peaks)) {
                continue;
            }
            $rows = [];
            foreach (array_slice($peaks, 0, self::MOST_PEAKS) as $peak) {
                if (is_string($peak['atom'] ?? null) && is_numeric($peak['peak'] ?? null)) {
                    $rows[] = [
                        'atom' => mb_substr($peak['atom'], 0, 64),
                        'peak' => (float) $peak['peak'],
                        'label' => is_string($peak['label'] ?? null) ? mb_substr($peak['label'], 0, 255) : '',
                    ];
                }
            }
            if ($rows !== []) {
                $found[$name] = $rows;
            }
        }

        return $found;
    }
}
