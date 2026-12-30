<?php

namespace App\Services\ELN;

/**
 * Metadata of samples sent by the NMR dataset browser of NMRKit (nmr-data.nmrxiv.org).
 *
 * It sends the same publication-metadata.json as NOBS: a schema.org Study with one Study in
 * hasPart, whose name is the sample's folder in the zip file.
 */
class NMRDataMetadataService extends NOBSMetadataService
{
    public function getELNType(): string
    {
        return 'nmr-data';
    }
}
