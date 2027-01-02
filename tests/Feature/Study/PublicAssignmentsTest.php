<?php

namespace Tests\Feature\Study;

use App\Http\Resources\StudyResource;
use App\Models\Dataset;
use App\Models\Project;
use App\Models\Study;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The assigned peaks of a published sample, on its pages and in the API.
 */
class PublicAssignmentsTest extends TestCase
{
    use RefreshDatabase;

    private const PEAKS = [['atom' => 'C3', 'peak' => 40.2, 'label' => '']];

    private function dataset(bool $public = true, ?array $assignments = null): Dataset
    {
        $user = User::factory()->withPersonalTeam()->create();
        $shared = ['owner_id' => $user->id, 'team_id' => $user->currentTeam->id, 'is_public' => $public];
        $project = Project::factory()->create($shared);
        $study = Study::factory()->create([...$shared, 'project_id' => $project->id]);

        return Dataset::factory()->create([
            ...$shared,
            'project_id' => $project->id,
            'study_id' => $study->id,
            'identifier' => 71,
            'assignments' => $assignments ?? ['acs' => '', 'atom_peaks' => self::PEAKS, 'source' => 'nmr-data', 'updated_at' => '2027-01-02T11:52:00+00:00'],
        ]);
    }

    public function test_the_api_gives_the_assigned_peaks_of_a_public_dataset(): void
    {
        $this->dataset();

        $this->getJson('/api/v1/D71')->assertOk()
            ->assertJsonPath('data.assignments', ['acs' => '', 'atom_peaks' => self::PEAKS]);
    }

    public function test_the_api_says_null_where_nothing_is_assigned(): void
    {
        $this->dataset(assignments: ['acs' => ' ', 'atom_peaks' => []]);

        $this->getJson('/api/v1/D71')->assertOk()->assertJsonPath('data.assignments', null);
    }

    public function test_the_peaks_of_a_private_dataset_stay_private(): void
    {
        $this->dataset(public: false);

        $this->getJson('/api/v1/D71')->assertNotFound();
    }

    public function test_the_sample_resource_has_the_peaks_of_each_dataset(): void
    {
        $study = $this->dataset()->study;

        $data = (new StudyResource($study))->lite(false, ['datasets'])->response()->getData(true);

        $this->assertSame(self::PEAKS, $data['data']['datasets'][0]['assignments']['atom_peaks']);
    }
}
