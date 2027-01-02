<?php

use App\Models\Dataset;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Samples that the NMR dataset browser sent before the SMILES was kept with the assigned peaks.
 * Their atoms are numbered in the order of the SMILES that came with the sample, and only test
 * samples were sent so far, for which the molecule in nmrXiv has the same SMILES.
 */
return new class extends Migration
{
    public function up(): void
    {
        Dataset::query()->whereNotNull('assignments')
            ->whereHas('study.sample', fn ($sample) => $sample->where('submitted_through', 'nmr-data'))
            ->with('study.sample.molecules')
            ->eachById(function (Dataset $dataset) {
                $saved = $dataset->assignments;
                $molecules = $dataset->study->sample->molecules;
                if (empty($saved['atom_peaks']) || isset($saved['smiles']) || $molecules->count() !== 1) {
                    return;
                }
                DB::table('datasets')->where('id', $dataset->id)
                    ->update(['assignments' => json_encode([...$saved, 'smiles' => $molecules->first()->smiles])]);
            });
    }

    public function down(): void
    {
        // The SMILES does no harm.
    }
};
