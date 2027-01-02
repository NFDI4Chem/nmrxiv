<?php

namespace App\Jobs;

use App\Actions\Author\SyncProjectAuthors;
use App\Actions\Author\SyncStudyAuthors;
use App\Actions\Citation\SyncCitations;
use App\Actions\Draft\DraftProcessingLogger;
use App\Actions\Draft\ProcessDraft;
use App\Actions\Draft\ReportElnSubmissionFailure;
use App\Http\Controllers\FileSystemController;
use App\Models\Author;
use App\Models\Draft;
use App\Models\FileSystemObject;
use App\Models\License;
use App\Models\Molecule;
use App\Models\Sample;
use App\Services\ChemotionRepositoryTrackerService;
use App\Services\ELNMetadataServiceFactory;
use App\Services\FileSystemObjectService;
use App\Services\PathGeneratorService;
use App\Services\ZipArchiveExtractor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use ZipArchive;

class ProcessDraftELNSubmission implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected int $draftId
    ) {}

    /**
     * Execute the job.
     */
    public function handle(
        FileSystemObjectService $fileSystemService,
        PathGeneratorService $pathGenerator,
        FileSystemController $fileSystemController,
        ProcessDraft $processDraft,
        DraftProcessingLogger $logger
    ): void {
        $draft = Draft::find($this->draftId);

        if (! $draft) {
            Log::error("Draft not found: {$this->draftId}");

            return;
        }

        try {
            $logger->log($draft, 'info', 'Starting ELN submission processing');

            // Check if ELN is supported
            if (! ELNMetadataServiceFactory::isSupported($draft->eln)) {
                $logger->log($draft, 'info', "ELN not supported: {$draft->eln}");

                return;
            }

            if (! $draft->zip_url) {
                $logger->log($draft, 'info', 'No zip_url found for draft');
                throw new \Exception('No zip_url found for draft');
            }

            $draft->update(['status' => 'PROCESSING']);

            $extractedFiles = $this->processZipFile($draft, $pathGenerator, $logger);

            $draft->update([
                'status' => 'ZIP_PROCESSED',
                'current_step' => '1',
            ]);

            if (empty($extractedFiles)) {
                $logger->log($draft, 'error', 'No files extracted from zip');
                throw new \Exception('No files extracted from zip');
            }

            $this->createFileSystemObjects($draft, $extractedFiles, $fileSystemService, $logger);

            $this->processFolders($draft, $fileSystemController, $processDraft, $logger);

            $draft->update([
                'status' => 'NMRXIV DRAFT CREATED',
                'current_step' => '1',
            ]);

        } catch (\Exception $e) {
            $logger->log($draft, 'error', 'ELN processing failed: '.$e->getMessage());
            $draft->update(['status' => 'FAILED']);
            throw $e;
        }
    }

    /**
     * All attempts are used up: tell the submitter and the admins.
     */
    public function failed(Throwable $exception): void
    {
        $draft = Draft::find($this->draftId);

        if ($draft) {
            app(ReportElnSubmissionFailure::class)->handle($draft, 'Importing the submitted files', $exception);
        }
    }

    /**
     * Download and extract zip file.
     */
    private function processZipFile(Draft $draft, PathGeneratorService $pathGenerator, DraftProcessingLogger $logger): array
    {
        // Download zip file with proxy support
        $httpClient = Http::timeout(300);

        // Configure proxy if environment variables are set
        $proxyOptions = [];

        if ($httpProxy = config('http.http_proxy')) {
            $proxyOptions['http'] = $httpProxy;
        }

        if ($httpsProxy = config('http.https_proxy')) {
            $proxyOptions['https'] = $httpsProxy;
        }

        if (! empty($proxyOptions)) {
            $httpClient = $httpClient->withOptions([
                'proxy' => $proxyOptions,
            ]);
        }

        $response = $httpClient->get($draft->zip_url);

        if (! $response->successful()) {
            $logger->log($draft, 'error', "Failed to download zip file. HTTP status: {$response->status()}");
            throw new \Exception("Failed to download zip file. HTTP status: {$response->status()}");
        }

        $tempZipPath = tempnam(sys_get_temp_dir(), 'eln_zip_');
        $extractor = app(ZipArchiveExtractor::class);

        try {
            file_put_contents($tempZipPath, $response->body());

            $zip = $extractor->open($tempZipPath);

            try {
                $entries = $extractor->inspect($zip);

                $logger->log($draft, 'info', 'Zip file validated', ['files' => count($entries)]);

                return $this->moveFilesToStorage($draft, $zip, $entries, $extractor, $pathGenerator);
            } finally {
                $zip->close();
            }
        } finally {
            if (file_exists($tempZipPath)) {
                unlink($tempZipPath);
            }
        }
    }

    /**
     * Stream validated archive entries into draft storage.
     *
     * @param  list<array{index: int, name: string, relativePath: string, filename: string, size: int}>  $entries
     */
    private function moveFilesToStorage(
        Draft $draft,
        ZipArchive $zip,
        array $entries,
        ZipArchiveExtractor $extractor,
        PathGeneratorService $pathGenerator
    ): array {
        $extractedFiles = [];
        $baseDestination = $draft->external_id;

        foreach ($entries as $entry) {
            $storageRelativePath = $baseDestination.'/'.$entry['relativePath'];
            $storagePath = $pathGenerator->generateDraftFilePath($draft, $storageRelativePath);

            $stream = $extractor->stream($zip, $entry);

            try {
                Storage::getDriver()->writeStream(ltrim($storagePath, '/'), $stream);
            } finally {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }

            $extractedFiles[] = [
                'upload' => [
                    'filename' => $entry['filename'],
                    'total' => $entry['size'],
                ],
                'fullPath' => $storageRelativePath,
                'relativePath' => $storageRelativePath,
                'storagePath' => $storagePath,
            ];
        }

        return $extractedFiles;
    }

    /**
     * Create FileSystemObjects for extracted files.
     */
    private function createFileSystemObjects(Draft $draft, array $extractedFiles, FileSystemObjectService $fileSystemService, DraftProcessingLogger $logger): void
    {
        foreach ($extractedFiles as $file) {
            try {
                $fileSystemService->createDraftFileSystemObject($draft, $file, '');
            } catch (\Exception $e) {
                $logger->log($draft, 'error', "Failed to create FileSystemObject for {$file['upload']['filename']}: ".$e->getMessage());
                Log::error("Failed to create FileSystemObject for {$file['upload']['filename']}: ".$e->getMessage());
            }
        }
    }

    /**
     * Process folders for instrument detection.
     */
    private function processFolders(Draft $draft, FileSystemController $fileSystemController, ProcessDraft $processDraft, DraftProcessingLogger $logger): void
    {
        $draftFolders = FileSystemObject::with('children')
            ->where([
                ['level', 0],
                ['status', '<>', 'missing'],
                ['draft_id', $draft->id],
            ])
            ->orderBy('type')
            ->orderBy('created_at', 'DESC')
            ->get();

        if ($draftFolders->isNotEmpty()) {
            $fileSystemController->processFolder($draftFolders, $draft, true, $logger);

            DB::transaction(function () use ($draft, $processDraft, $logger) {
                $user_id = $draft->owner_id;
                $team_id = $draft->team_id;
                $user = $draft->owner;
                $team = $draft->team;

                $project = $processDraft->createOrUpdateProject($draft, $user_id, $team_id, $user, $team);

                $nmrXivValidation = $project->validation;

                $processDraft->cleanupOrphanedData($project);
                $processDraft->processStudies($draft, $project, $nmrXivValidation);
                $processDraft->processOrphanedFiles($draft, $project, $nmrXivValidation);

                $logger->log($draft, 'info', 'Processing metadata from draft');

                $metadataService = ELNMetadataServiceFactory::create($draft->eln);

                // Validate and extract metadata
                if ($metadataService->validateMetadataFromDraft($draft)) {
                    $allMetadata = $metadataService->extractAllMetadataFromDraft($draft);
                    $draft->tracking_item_name = $allMetadata['project']['tracking_item_name'];
                    $draft->save();

                    // update STATUS_PROCESSED in Chemotion Repository Tracker
                    $trackerService = app(ChemotionRepositoryTrackerService::class);
                    if ($draft->eln === 'chemotion' && $trackerService->isEnabled()) {
                        $trackerService->updateElnSubmissionStatus(
                            submissionId: $draft->external_id,
                            newStatus: ChemotionRepositoryTrackerService::STATUS_PROCESSED,
                        );
                    }

                    if ($allMetadata) {
                        $logger->log($draft, 'info', 'Metadata extracted from draft');
                        $this->processStudyMetadata($draft, $allMetadata, $processDraft, $logger);
                    } else {
                        $logger->log($draft, 'warning', 'No metadata extracted from draft');
                    }
                } else {
                    $logger->log($draft, 'warning', 'Invalid metadata structure for draft');
                }

                $logger->log($draft, 'info', 'Dispatching Archiving Jobs, Auto-Processing ELN Spectra, Validation And Submission Of ELN Draft');

                Log::info('embargo_publish_trace', [
                    'stage' => 'process_draft_eln_submission_dispatch_chain',
                    'project_id' => $project->id,
                    'draft_id' => $draft->id,
                    'chained_jobs' => ['ArchiveStudy', 'ProcessELNSpectra', 'ValidateAndSubmitELNDraft'],
                ]);

                ArchiveStudy::dispatch($project)
                    ->chain([
                        new ProcessELNSpectra($project->id),
                        new ValidateAndSubmitELNDraft($draft->id),
                    ]);

            });
        }
    }

    /**
     * Process and attach metadata to studies.
     */
    private function processStudyMetadata(Draft $draft, array $allMetadata, ProcessDraft $processDraft, DraftProcessingLogger $logger): void
    {
        try {
            $logger->log($draft, 'info', 'Processing study metadata');

            // Get the project associated with this draft
            $project = $draft->project;
            if (! $project) {
                $logger->log($draft, 'error', 'No project found for draft');

                return;
            }

            // Process each study from the metadata
            foreach ($allMetadata['studies'] ?? [] as $studyMetadata) {
                $this->attachMetadataToStudy($project, $studyMetadata, $logger);
            }

            if (($draft->settings['publish_as'] ?? null) === 'project') {
                $this->attachMetadataToProject($project, $allMetadata['project'], $logger);
            }

            $logger->log($draft, 'info', 'Successfully processed study metadata');

        } catch (\Exception $e) {
            $logger->log($draft, 'error', 'Failed to process study metadata: '.$e->getMessage());
        }
    }

    /**
     * Name, description, keywords and citations of the publication that the samples form together.
     * Authors and licence reach the project with the samples.
     */
    private function attachMetadataToProject($project, array $metadata, DraftProcessingLogger $logger): void
    {
        $project->update([
            'name' => $metadata['name'],
            'slug' => Str::slug($metadata['name'], '-'),
            'description' => $metadata['description'],
        ]);
        $project->syncTagsWithType(array_values(array_filter(array_column($metadata['keywords'], 'name'))), 'Project');
        app(SyncCitations::class)->syncFromStudyElnPayload($project, $metadata['citation'], $project->owner);
        $logger->log($project->draft, 'info', 'Attached metadata to the publication: '.$project->name);
    }

    /**
     * Attach metadata (authors, citations, molecules) to a specific study.
     */
    private function attachMetadataToStudy($project, array $studyMetadata, DraftProcessingLogger $logger): void
    {
        try {
            $trackingItemName = $studyMetadata['tracking_item_name'] ? $studyMetadata['tracking_item_name'] : null;

            $studyName = null;

            if ($trackingItemName) {
                $studyName = 'sample_'.explode('-', $trackingItemName)[count(explode('-', $trackingItemName)) - 1];
            } else {
                $studyName = $studyMetadata['name'];
            }

            if (! $studyName) {
                $logger->log($project->draft, 'error', 'Study name not found');

                return;
            }

            $logger->log($project->draft, 'info', 'Study name: '.$studyName);

            // Find the study in the project
            $study = $project->studies()
                ->where(function ($query) use ($studyName) {
                    $query->where([
                        ['name', $studyName],
                    ]);
                })
                ->first();

            // If no direct match found, try to find studies within the sample folder
            $studiesInSample = collect();
            if (! $study) {
                $logger->log($project->draft, 'info', 'Direct study not found. Looking for studies within sample folder: '.$studyName);

                // Find all studies whose name starts with the analysis folders in this sample
                // The folder structure is: sample_X/analysis_Y/dataset_Z
                // Studies are created with names like "dataset_Z"
                $folderName = $studyMetadata['folderName'] ?? $studyName;

                // Get analysis IDs from the metadata datasets
                $analysisIds = [];
                if (isset($studyMetadata['chemical_substance']['datasets'])) {
                    foreach ($studyMetadata['chemical_substance']['datasets'] as $dataset) {
                        if (isset($dataset['analyses'])) {
                            $analysisIds[] = $dataset['analyses'];
                        }
                        if (isset($dataset['datasets']) && is_array($dataset['datasets'])) {
                            foreach ($dataset['datasets'] as $datasetId) {
                                $studiesInSample->push($project->studies()->where('name', $datasetId)->first());
                            }
                        }
                    }
                }

                $studiesInSample = $studiesInSample->filter();

                if ($studiesInSample->isEmpty()) {
                    $logger->log($project->draft, 'error', 'No studies found for sample folder: '.$studyName);

                    return;
                }

                $logger->log($project->draft, 'info', 'Found '.$studiesInSample->count().' studies in sample folder');
            } else {
                $studiesInSample = collect([$study]);
            }

            // Process metadata for each study in the sample
            foreach ($studiesInSample as $study) {
                if (! $study) {
                    continue;
                }

                // Get the draft to access processing logs
                $draft = $project->draft;
                $processingLogs = $draft ? $draft->processing_logs : [];

                $study->update([
                    'name' => $this->publishedStudyName($studyMetadata['name'], $study->name),
                    'external_url' => $studyMetadata['url'],
                    'tracking_item_name' => $studyMetadata['tracking_item_name'],
                    'processing_logs' => $processingLogs,
                ]);

                $logger->log($project->draft, 'info', 'Attaching metadata to study: '.$study->name);

                $this->updateStudyDescription($study, $studyMetadata, $logger);

                $this->attachLicenseToStudy($study, $studyMetadata, $logger);

                $this->attachKeywordsToStudy($study, $studyMetadata, $logger);

                $this->attachAuthorsToStudy($study, $studyMetadata['authors'], $logger);

                $this->attachCitationsToStudy($study, $studyMetadata['citation'] ?? [], $logger);

                if (isset($studyMetadata['chemical_substance']['molecule'])) {
                    $this->attachMoleculesToStudy($study, [$studyMetadata['chemical_substance']['molecule']], $logger);
                }

                $this->attachAssignmentsToDatasets($study, $studyMetadata['assignments'] ?? [], $studyMetadata['chemical_substance']['molecule']['smiles'] ?? null, $logger);
            }

            // update STATUS_PROCESSED in Chemotion Repository Tracker (only once for the first study)
            $trackerService = app(ChemotionRepositoryTrackerService::class);
            if ($studiesInSample->isNotEmpty() && $project->draft?->eln === 'chemotion' && $trackerService->isEnabled()) {
                $firstStudy = $studiesInSample->first();
                $trackerService->updateElnSubmissionStatus(
                    submissionId: $firstStudy->tracking_item_name,
                    newStatus: ChemotionRepositoryTrackerService::STATUS_PROCESSED,
                    additionalMetadata: $studyMetadata,
                    ownerName: $firstStudy->owner->first_name.' '.$firstStudy->owner->last_name,
                    ownerEmail: $firstStudy->owner->email
                );
            }

        } catch (\Exception $e) {
            $logger->log($project->draft, 'error', 'Failed to attach metadata to study: '.$e->getMessage());
        }
    }

    /**
     * Assigned peaks that came with the submission, by the name of the dataset. What a person
     * has saved in nmrXiv since an earlier attempt stays. The atoms are numbered in the order of
     * the SMILES that came along, which can differ from that of the molecule in nmrXiv.
     *
     * @param  array<string, list<array{atom: string, peak: float, label: string}>>  $assignments
     */
    private function attachAssignmentsToDatasets($study, array $assignments, ?string $smiles, DraftProcessingLogger $logger): void
    {
        foreach ($study->datasets()->whereIn('name', array_map('strval', array_keys($assignments)))->get() as $dataset) {
            if ($dataset->hasAssignments()) {
                continue;
            }
            $dataset->update(['assignments' => [
                'acs' => '',
                'atom_peaks' => $assignments[$dataset->name],
                'smiles' => $smiles,
                'source' => 'manual',
                'updated_at' => now()->toIso8601String(),
            ]]);
            $logger->log($study->project->draft, 'info', 'Attached '.count($assignments[$dataset->name]).' assigned peaks to dataset: '.$dataset->name);
        }
    }

    /**
     * The folder is added to the name only where it says something else.
     */
    private function publishedStudyName(?string $name, string $folderName): string
    {
        return $name === $folderName ? $folderName : $name.' ('.$folderName.')';
    }

    /**
     * Attach authors to study using proper relationships.
     */
    private function attachAuthorsToStudy($study, array $authors, DraftProcessingLogger $logger): void
    {
        if (empty($authors)) {
            $logger->log($study->project->draft, 'error', 'No authors found for study: '.$study->name);

            return;
        }

        try {
            $project = $study->project;
            if (! $project) {
                $logger->log($study->project->draft, 'error', 'No project found for study: '.$study->name);

                return;
            }

            $authorData = [];
            foreach ($authors as $author) {
                if (empty($author['given_name']) || empty($author['family_name'])) {
                    $logger->log($study->project->draft, 'error', 'Skipping author with missing required fields: '.$author);

                    continue;
                }

                $authorData[] = [
                    'given_name' => $author['given_name'],
                    'family_name' => $author['family_name'],
                    'orcid_id' => $author['identifier'] ?? $author['orcid_id'] ?? null,
                    'email_id' => $author['email'] ?? $author['email_id'] ?? null,
                    'title' => $author['title'] ?? null,
                    'affiliation' => $author['affiliation'] ?? null,
                    'ror_id' => $author['ror_id'] ?? null,
                    'contributor_type' => $author['contributor_type'] ?? 'Researcher',
                ];
            }

            if (! empty($authorData)) {
                // Sync authors to project
                $authors = app(SyncProjectAuthors::class)->handle($project, $authorData);

                // Also sync the same Author rows directly to the study for independent studies
                $this->syncStudyAuthors($study, $authors, $logger);
            }

        } catch (\Exception $e) {
            $logger->log($study->project->draft, 'error', 'Failed to attach authors to study: '.$e->getMessage());
        }
    }

    /**
     * Sync authors to study.
     *
     * @param  array<int, Author>  $authors  Author rows returned by SyncProjectAuthors.
     */
    private function syncStudyAuthors($study, array $authors, DraftProcessingLogger $logger): void
    {
        try {
            $authorIds = app(SyncStudyAuthors::class)->handle($study, $authors);

            $logger->log($study->project->draft, 'info', 'Synced '.count($authorIds).' authors to study: '.$study->name);

        } catch (\Exception $e) {
            $logger->log($study->project->draft, 'error', 'Failed to sync authors to study: '.$e->getMessage());
        }
    }

    /**
     * Attach citations to study.
     */
    private function attachCitationsToStudy($study, array $citations, DraftProcessingLogger $logger): void
    {
        if (empty($citations)) {
            $logger->log($study->project->draft, 'info', 'No citations found for study: '.$study->name);

            return;
        }

        try {
            $study->update([
                'citations' => $citations,
            ]);

            $ownerUser = $study->owner;
            if ($ownerUser) {
                app(SyncCitations::class)->syncFromStudyElnPayload($study, $citations, $ownerUser);
            }

            $logger->log($study->project->draft, 'info', 'Attached '.count($citations).' citations to study: '.$study->name);

        } catch (\Exception $e) {
            $logger->log($study->project->draft, 'error', 'Failed to attach citations to study: '.$e->getMessage());
        }
    }

    /**
     * Update study description.
     */
    private function updateStudyDescription($study, array $studyMetadata, DraftProcessingLogger $logger): void
    {
        try {
            $description = $studyMetadata['description'] ?? $studyMetadata['abstract'] ?? null;

            if ($description && $description !== $study->description) {
                $study->update([
                    'description' => $description,
                ]);

                $logger->log($study->project->draft, 'info', 'Updated study description: '.$description);
            } else {
                $logger->log($study->project->draft, 'info', 'Study description missing or empty');
            }
        } catch (\Exception $e) {
            $logger->log($study->project->draft, 'error', 'Failed to update study description: '.$e->getMessage());
        }
    }

    /**
     * Attach license to study.
     */
    private function attachLicenseToStudy($study, array $studyMetadata, DraftProcessingLogger $logger): void
    {
        try {
            $licenseInfo = $studyMetadata['license'] ?? null;

            $license = is_array($licenseInfo) && $licenseInfo !== [] ? $this->resolveLicense($licenseInfo) : null;

            if (! $license) {
                // The license is optional in the ELN but mandatory in nmrXiv, so fall back to the default.
                $defaultSpdxId = (string) config('services.eln.default_license');
                $license = License::whereRaw('lower(spdx_id) = ?', [strtolower($defaultSpdxId)])->first();

                $logger->log($study->project->draft, 'info', 'No matching license in the ELN metadata, using the default', [
                    'default' => $defaultSpdxId,
                    'license' => $licenseInfo,
                ]);
            }

            if ($license) {
                $study->update([
                    'license_id' => $license->id,
                ]);

                $study->project->update([
                    'license_id' => $license->id,
                ]);

                $study->datasets->each(function ($dataset) use ($license) {
                    $dataset->update([
                        'license_id' => $license->id,
                    ]);
                });

                $logger->log($study->project->draft, 'info', 'License attached to study: '.$license->title);
            } else {
                $logger->log($study->project->draft, 'warning', 'License not found');
            }
        } catch (\Exception $e) {
            $logger->log($study->project->draft, 'error', 'Failed to attach license to study: '.$e->getMessage());
        }
    }

    /**
     * Find the nmrXiv license for the license block of an ELN metadata file.
     *
     * Uses the DataCite style keys Chemotion sends: rightsIdentifier (SPDX id), rightsURI and rightsName.
     *
     * @param  array<string, mixed>  $licenseInfo
     */
    private function resolveLicense(array $licenseInfo): ?License
    {
        $spdxId = $licenseInfo['rightsIdentifier'] ?? null;
        $url = $licenseInfo['rightsURI'] ?? null;
        $title = $licenseInfo['rightsName'] ?? null;

        $license = null;

        if (filled($spdxId) && is_string($spdxId)) {
            $license = License::whereRaw('lower(spdx_id) = ?', [strtolower(trim($spdxId))])->first();
        }

        if (! $license && filled($url) && is_string($url)) {
            $wanted = $this->normalizeLicenseUrl($url);
            $license = License::all()->first(fn (License $candidate) => $this->normalizeLicenseUrl((string) $candidate->url) === $wanted);
        }

        if (! $license && filled($title) && is_string($title)) {
            $license = License::where('title', 'ILIKE', '%'.$title.'%')->first();
        }

        return $license;
    }

    /**
     * Compare license URLs regardless of scheme, trailing slash and a "/legalcode" suffix.
     */
    private function normalizeLicenseUrl(string $url): string
    {
        $url = strtolower(trim($url));
        $url = preg_replace('#^https?://(www\.)?#', '', $url);
        $url = preg_replace('#/legalcode$#', '', rtrim($url, '/'));

        return rtrim($url, '/');
    }

    /**
     * Attach keywords/tags to study.
     */
    private function attachKeywordsToStudy($study, array $studyMetadata, DraftProcessingLogger $logger): void
    {
        try {
            $keywordsData = $studyMetadata['keywords'] ?? [];

            if (! empty($keywordsData)) {
                $keywords = [];

                if (is_array($keywordsData)) {
                    foreach ($keywordsData as $keywordItem) {
                        if (is_array($keywordItem) && isset($keywordItem['name'])) {
                            $keywords[] = $keywordItem['name'];
                        } elseif (is_string($keywordItem)) {
                            $keywords[] = $keywordItem;
                        }
                    }
                } elseif (is_string($keywordsData)) {
                    $keywords = array_map('trim', explode(',', $keywordsData));
                }

                // Filter out empty keywords
                $keywords = array_filter($keywords, function ($keyword) {
                    return ! empty($keyword) && is_string($keyword) && ! empty(trim($keyword));
                });

                if (! empty($keywords)) {
                    // Typed like the rest of the app, so the copy done at publish time reuses these tags.
                    $study->syncTagsWithType($keywords, 'Study');
                    $study->project->syncTagsWithType($keywords, 'Project');
                    $logger->log($study->project->draft, 'info', 'Keywords attached to study: '.implode(', ', $keywords));
                } else {
                    $logger->log($study->project->draft, 'info', 'Keywords not found');
                }
            }
        } catch (\Exception $e) {
            $logger->log($study->project->draft, 'error', 'Failed to attach keywords to study: '.$e->getMessage());
        }
    }

    /**
     * Attach molecules to study using proper relationships.
     */
    private function attachMoleculesToStudy($study, array $molecules, DraftProcessingLogger $logger): void
    {
        if (empty($molecules)) {
            $logger->log($study->project->draft, 'error', 'No molecules found for study: '.$study->name);

            return;
        }

        try {
            // Same value ValidateAndSubmitELNDraft writes to the study: the draft's ELN identifier.
            $submittedThrough = $study->project->draft->eln;

            $sample = $study->sample;
            if (! $sample) {
                $sample = Sample::create([
                    'name' => $study->name.' Sample',
                    'description' => '',
                    'study_id' => $study->id,
                    'project_id' => $study->project_id,
                    'submitted_through' => $submittedThrough,
                ]);

                $logger->log($study->project->draft, 'info', "Created sample '{$sample->name}' with submitted_through: {$submittedThrough}");
            } elseif ($sample->submitted_through !== $submittedThrough) {
                // Keep the sample in line with the study's submission source
                $sample->update(['submitted_through' => $submittedThrough]);
                $logger->log($study->project->draft, 'info', "Updated existing sample '{$sample->name}' with submitted_through: {$submittedThrough}");
            }

            $attachedMolecules = [];
            $moleculeData = [];

            foreach ($molecules as $moleculeInfo) {
                $molecule = $this->createOrFindMolecule($moleculeInfo, $logger);

                if ($molecule) {
                    $composition = $moleculeInfo['percentage_composition'] ?? 100.0;

                    if (! $sample->molecules()->where('molecule_id', $molecule->id)->exists()) {
                        $sample->molecules()->attach($molecule->id, [
                            'percentage_composition' => $composition,
                        ]);
                    }
                }
            }
            $logger->log($study->project->draft, 'info', 'Molecules attached to study: '.count($attachedMolecules));

        } catch (\Exception $e) {
            $logger->log($study->project->draft, 'error', 'Failed to attach molecules to study: '.$e->getMessage());
        }
    }

    /**
     * Create or find molecule by identifiers.
     */
    private function createOrFindMolecule(array $moleculeInfo, DraftProcessingLogger $logger): ?Molecule
    {
        try {
            $molecule = null;

            if (! empty($moleculeInfo['inchi'])) {
                $molecule = Molecule::where('inchi', $moleculeInfo['inchi'])->first();
            }

            if (! $molecule && ! empty($moleculeInfo['smiles'])) {
                $molecule = Molecule::where('smiles', $moleculeInfo['smiles'])->first();
            }

            if (! $molecule) {
                try {
                    $molecule = DB::transaction(function () use ($moleculeInfo) {
                        return Molecule::create([
                            'molecular_formula' => $moleculeInfo['molecular_formula'] ?? null,
                            'molecular_weight' => $moleculeInfo['molecular_weight'] ?? null,
                            'smiles' => $moleculeInfo['smiles'] ?? null,
                            'absolute_smiles' => $moleculeInfo['absolute_smiles'] ?? null,
                            'canonical_smiles' => $moleculeInfo['canonical_smiles'] ?? $moleculeInfo['smiles'] ?? null,
                            'inchi' => $moleculeInfo['inchi'] ?? null,
                            'standard_inchi' => $moleculeInfo['standard_inchi'] ?? $moleculeInfo['inchi'] ?? null,
                            'inchi_key' => $moleculeInfo['inchi_key'] ?? null,
                            'standard_inchi_key' => $moleculeInfo['standard_inchi_key'] ?? $moleculeInfo['inchi_key'] ?? null,
                        ]);
                    });

                    Log::info('Created new molecule', [
                        'molecule_id' => $molecule->id,
                        'molecular_formula' => $molecule->molecular_formula,
                        'inchi_key' => $molecule->inchi_key,
                    ]);
                } catch (QueryException $e) {
                    $standardInchi = $moleculeInfo['standard_inchi'] ?? $moleculeInfo['inchi'] ?? null;

                    if (! empty($moleculeInfo['inchi'])) {
                        $molecule = Molecule::where('inchi', $moleculeInfo['inchi'])->first();
                    }

                    if (! $molecule && ! empty($moleculeInfo['smiles'])) {
                        $molecule = Molecule::where('smiles', $moleculeInfo['smiles'])->first();
                    }

                    if (! $molecule && $standardInchi) {
                        $molecule = Molecule::where('standard_inchi', $standardInchi)->first();
                    }

                    if (! $molecule) {
                        Log::error('Failed to create or find molecule', [
                            'molecule_info' => $moleculeInfo,
                            'error' => $e->getMessage(),
                        ]);

                        return null;
                    }

                    Log::info('Found existing molecule', [
                        'molecule_id' => $molecule->id,
                        'molecular_formula' => $molecule->molecular_formula,
                        'inchi_key' => $molecule->inchi_key,
                    ]);
                }
            } else {
                Log::info('Found existing molecule', [
                    'molecule_id' => $molecule->id,
                    'molecular_formula' => $molecule->molecular_formula,
                    'inchi_key' => $molecule->inchi_key,
                ]);
            }

            return $molecule;

        } catch (\Exception $e) {
            Log::error('Failed to create or find molecule', [
                'molecule_info' => $moleculeInfo,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
