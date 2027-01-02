<?php

namespace Tests\Feature\ExternalServices\ELN;

use App\Actions\Draft\ProcessDraft;
use App\Jobs\ArchiveStudy;
use App\Jobs\ProcessDraftELNSubmission;
use App\Jobs\ProcessELNSpectra;
use App\Jobs\ProcessSubmission;
use App\Jobs\ValidateAndSubmitELNDraft;
use App\Models\Draft;
use App\Models\License;
use App\Models\Study;
use App\Models\User;
use App\Services\DOI\DOIService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\TickerSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * A sample that the NMR dataset browser of NMRKit sends.
 */
class NMRDataSubmissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_dataset_browser_is_accepted_as_a_sender(): void
    {
        Queue::fake();
        $user = User::factory()->withPersonalTeam()->create();

        $this->actingAs($user, 'sanctum')->postJson('/api/v1/nmr-data/upload', [
            'external_id' => 'nmr-data-abc123',
            'callback_url' => 'https://nmr-data.nmrxiv.org',
            'zip_url' => 'https://example.com/sample.zip',
        ])->assertOk()->assertJson(['external_id' => 'nmr-data-abc123', 'created_new' => true]);

        $this->assertDatabaseHas('drafts', ['external_id' => 'nmr-data-abc123', 'eln' => 'nmr-data']);
        Queue::assertPushed(ProcessDraftELNSubmission::class);
    }

    public function test_a_sample_gets_its_name_licence_authors_and_molecule(): void
    {
        Queue::fake();
        Storage::fake(config('filesystems.default'));
        $license = License::factory()->create(['spdx_id' => 'CC0-1.0', 'title' => 'CC0 1.0']);
        $user = User::factory()->withPersonalTeam()->create();
        $draft = Draft::factory()->create([
            'eln' => 'nmr-data',
            'external_id' => 'nmr-data-abc123',
            'zip_url' => 'https://example.com/sample.zip',
            'owner_id' => $user->id,
            'team_id' => $user->currentTeam->id,
        ]);
        Http::fake(['example.com/*' => Http::response($this->zip([
            'sample/publication-metadata.json' => json_encode($this->metadata()),
            'sample/Pulegone/Pulegone.mol' => 'mol',
            'sample/Pulegone/assignments.nmredata.sdf' => 'sdf',
            'sample/Pulegone/1_1h/acqu' => 'data',
            'sample/Pulegone/1_1h/acqus' => 'data',
            'sample/Pulegone/1_1h/fid' => 'data',
            'sample/Pulegone/1_1h/pdata/1/procs' => 'data',
            'sample/Pulegone/2_13c/acqu' => 'data',
            'sample/Pulegone/2_13c/acqus' => 'data',
            'sample/Pulegone/2_13c/fid' => 'data',
            'sample/Pulegone/2_13c/pdata/1/procs' => 'data',
        ]))]);

        app()->call([new ProcessDraftELNSubmission($draft->id), 'handle']);

        $study = Study::with(['datasets', 'sample.molecules', 'studyAuthors'])->sole();
        $this->assertSame('Pulegone', $study->name);
        $this->assertSame('Quick check: fits', $study->description);
        $this->assertSame($license->id, $study->license_id);
        $this->assertEqualsCanonicalizing(['1_1h', '2_13c'], $study->datasets->pluck('name')->all());
        $this->assertSame(['Mustermann'], $study->studyAuthors->pluck('family_name')->all());
        $this->assertSame(['CC(C)=C1CCC(C)CC1=O'], $study->sample->molecules->pluck('canonical_smiles')->all());
        $this->assertSame('nmr-data', $study->sample->submitted_through);
        $carbon = $study->datasets->firstWhere('name', '2_13c');
        $this->assertTrue($carbon->hasAssignments());
        $this->assertEquals([['atom' => 'C8', 'peak' => 204.1, 'label' => '']], $carbon->assignments['atom_peaks']);
        $this->assertSame($this->metadata()['hasPart'][0]['about']['hasBioChemEntityPart']['smiles'], $carbon->assignments['smiles']);
        $this->assertFalse($study->datasets->firstWhere('name', '1_1h')->hasAssignments());
        Queue::assertPushedWithChain(ArchiveStudy::class, [
            ProcessELNSpectra::class,
            ValidateAndSubmitELNDraft::class,
        ]);
    }

    public function test_what_it_can_do_is_told(): void
    {
        $this->getJson('/api/v1/nmr-data/features')->assertOk()->assertExactJson(['connect' => true, 'publications' => true]);
        $this->getJson('/api/v1/nobs/features')->assertOk()->assertExactJson(['connect' => false, 'publications' => false]);
        $this->getJson('/api/v1/other/features')->assertNotFound();
    }

    public function test_several_samples_become_one_publication_under_embargo(): void
    {
        Queue::fake();
        Storage::fake(config('filesystems.default'));
        License::factory()->create(['spdx_id' => 'CC-BY-4.0', 'title' => 'CC BY 4.0']);
        Notification::fake();
        $this->seed([TickerSeeder::class, RolesAndPermissionsSeeder::class]);
        $user = User::factory()->withPersonalTeam()->create();
        $until = now()->addMonths(3)->toDateString();
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/nmr-data/upload', [
            'external_id' => 'nmr-data-group', 'callback_url' => 'https://nmr-data.nmrxiv.org', 'zip_url' => 'https://example.com/samples.zip',
            'publish_as' => 'project', 'release_date' => $until,
        ])->assertOk();
        $draft = Draft::where('external_id', 'nmr-data-group')->sole();

        $one = $this->metadata()['hasPart'][0];
        $one['license'] = ['rightsIdentifier' => 'CC-BY-4.0'];
        $one['author'] = [['givenName' => 'Erika', 'familyName' => 'Mustermann', 'honorificPrefix' => 'Dr.', 'email' => 'erika@example.com', 'roleName' => 'DataCurator',
            'affiliation' => ['@id' => 'https://ror.org/05qpz1x62', 'name' => 'Friedrich Schiller University Jena']],
            ['givenName' => 'Max', 'familyName' => 'Mustermann', 'roleName' => 'King']];
        $files = ['sample/publication-metadata.json' => json_encode([
            '@context' => 'https://schema.org', '@type' => 'Study', 'name' => 'Terpenes of mint', 'description' => 'Two terpenes measured in chloroform', 'keywords' => [['name' => 'terpenes'], ['name' => 'mint']],
            'citation' => [['@type' => 'ScholarlyArticle', 'title' => 'On mint', 'authors' => 'Mustermann E', 'citation_text' => 'J. Mint 2026']],
            'hasPart' => [$one, [...$one, 'name' => 'Menthone']],
        ])];
        foreach (['Pulegone', 'Menthone'] as $name) {
            foreach (['acqu', 'acqus', 'fid', 'pdata/1/procs'] as $file) {
                $files["sample/$name/2_13c/$file"] = 'data';
            }
        }
        Http::fake(['example.com/*' => Http::response($this->zip($files))]);

        app()->call([new ProcessDraftELNSubmission($draft->id), 'handle']);

        $project = $draft->fresh()->project;
        $this->assertSame('Terpenes of mint', $project->name);
        $this->assertSame('Two terpenes measured in chloroform', $project->description);
        $this->assertEqualsCanonicalizing(['terpenes', 'mint'], $project->tags->pluck('name')->all());
        $this->assertSame(['On mint'], $project->citations->pluck('title')->all());
        $this->assertSame('CC-BY-4.0', $project->license->spdx_id);
        $this->assertEqualsCanonicalizing(['Pulegone', 'Menthone'], $project->studies->pluck('name')->all());
        $erika = $project->authors->firstWhere('given_name', 'Erika');
        $this->assertSame(['Dr.', 'erika@example.com', 'https://ror.org/05qpz1x62', 'DataCurator'], [$erika->title, $erika->email_id, $erika->ror_id, $erika->pivot->contributor_type]);
        $this->assertSame('Researcher', $project->authors->firstWhere('given_name', 'Max')->pivot->contributor_type);

        // The spectra are read by NMRKit, which is not here.
        $project->studies->each(fn ($study) => $study->forceFill(['has_nmrium' => true])->save());
        $project->studies->each(fn ($study) => $study->datasets->each(fn ($dataset) => $dataset->fsObject->forceFill(['instrument_type' => 'bruker'])->save()));
        app()->call([new ValidateAndSubmitELNDraft($draft->id), 'handle']);
        Queue::assertPushed(ProcessSubmission::class);
        $this->assertTrue($draft->fresh()->project_enabled == true);

        $dois = $this->createMock(DOIService::class);
        $dois->method('createDOI')->willReturnCallback(fn ($suffix) => ['data' => ['id' => '10.99999/nmrxiv.'.$suffix]]);
        $this->app->instance(DOIService::class, $dois);
        app()->call([new ProcessSubmission($project->fresh()), 'handle']);
        $project = $project->fresh();
        $this->assertSame('embargo', $project->status);
        $this->assertFalse((bool) $project->is_public);
        $this->assertStringStartsWith($until, (string) $project->release_date);

        $this->actingAs($user, 'sanctum')->getJson('/api/v1/nmr-data/status/nmr-data-group')->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('project.status', 'embargo')->assertJsonPath('project.is_public', false);
        $other = User::factory()->withPersonalTeam()->create();
        $this->actingAs($other, 'sanctum')->getJson('/api/v1/nmr-data/status/nmr-data-group')->assertNotFound();
    }

    public function test_an_incomplete_publication_is_not_submitted(): void
    {
        Queue::fake();
        $user = User::factory()->withPersonalTeam()->create();
        $draft = Draft::factory()->create(['eln' => 'nmr-data', 'external_id' => 'nmr-data-empty', 'owner_id' => $user->id, 'team_id' => $user->currentTeam->id, 'settings' => ['publish_as' => 'project']]);
        app(ProcessDraft::class)->createOrUpdateProject($draft, $user->id, $user->currentTeam->id, $user, $user->currentTeam);

        app()->call([new ValidateAndSubmitELNDraft($draft->id), 'handle']);

        Queue::assertNotPushed(ProcessSubmission::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function metadata(): array
    {
        $molecule = [
            '@type' => 'MolecularEntity',
            'name' => 'Pulegone',
            'molecularFormula' => 'C10H16O',
            'inChI' => 'InChI=1S/C10H16O/c1-7(2)9-5-4-8(3)6-10(9)11/h8H,4-6H2,1-3H3',
            'inChIKey' => 'NZGWDASTMWDZIW-UHFFFAOYSA-N',
            'smiles' => 'CC(C)=C1CCC(C)CC1=O',
        ];

        return [
            '@context' => 'https://schema.org',
            '@type' => 'Study',
            'name' => 'Pulegone',
            'hasPart' => [[
                '@type' => 'Study',
                'name' => 'Pulegone',
                'description' => 'Quick check: fits',
                'license' => ['rightsIdentifier' => 'CC0-1.0'],
                'author' => [['givenName' => 'Erika', 'familyName' => 'Mustermann']],
                'about' => ['@type' => 'ChemicalSubstance', 'name' => 'Pulegone', 'hasBioChemEntityPart' => $molecule, 'hasPart' => [
                    ['@type' => 'Dataset', 'name' => '2_13c', 'assignments' => ['atom_peaks' => [
                        ['atom' => 'C8', 'peak' => 204.1, 'label' => ''],
                        ['atom' => ['C1'], 'peak' => 22.1],
                        ['atom' => 'C1', 'peak' => 'broad'],
                    ]]],
                    ['@type' => 'Dataset', 'name' => '1_1h', 'assignments' => 'none'],
                ]],
            ]],
        ];
    }

    /**
     * @param  array<string, string>  $files
     */
    private function zip(array $files): string
    {
        $path = tempnam(sys_get_temp_dir(), 'nmr_data_');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $content = file_get_contents($path);
        unlink($path);

        return $content;
    }
}
