<?php

namespace App\Jobs;

use App\Actions\Draft\ReportElnSubmissionFailure;
use App\Actions\Project\AssignIdentifier;
use App\Models\Draft;
use App\Services\ChemotionRepositoryTrackerService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class ValidateAndSubmitELNDraft implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected int $draftId
    ) {}

    /**
     * Execute the job - Final processing after ProcessELNSpectra completes.
     */
    public function handle(): void
    {
        $draft = Draft::find($this->draftId);

        if (! $draft) {
            Log::error("Draft not found for finalizer: {$this->draftId}");

            Log::info('embargo_publish_trace', [
                'stage' => 'validate_and_submit_eln_draft_aborted',
                'reason' => 'draft_not_found',
                'draft_id' => $this->draftId,
            ]);

            return;
        }

        try {
            Log::info('embargo_publish_trace', [
                'stage' => 'validate_and_submit_eln_draft_start',
                'draft_id' => $draft->id,
            ]);

            Log::info('Starting final processing after ProcessELNSpectra', [
                'draft_id' => $draft->id,
            ]);

            $project = $draft->project;
            if (! $project) {
                Log::error('No project found for draft in finalizer', ['draft_id' => $draft->id]);

                Log::info('embargo_publish_trace', [
                    'stage' => 'validate_and_submit_eln_draft_aborted',
                    'reason' => 'project_not_found',
                    'draft_id' => $draft->id,
                ]);

                return;
            }

            $studies = $project->studies;
            foreach ($studies as $study) {
                $study->submitted_through = $draft->eln;
                $study->external_id = $draft->external_id;
                $study->processing_logs = $draft->processing_logs;
                $study->save();
            }

            // Set project properties
            $asProject = ($draft->settings['publish_as'] ?? null) === 'project';
            $draft->project_enabled = $asProject;
            $draft->save();

            $project->release_date = $draft->release_date;
            $project->status = 'queued';
            $project->save();

            app(AssignIdentifier::class)->reserveProjectIdentifier($project);

            // Process validation
            $validation = $project->validation;
            $validation->process();
            $validation = $validation->fresh();

            $status = true;

            $draft->update([
                'status' => 'PUBLISHING',
                'current_step' => '3',
            ]);

            // Check validation status for all studies
            foreach ($validation['report']['project']['studies'] as $study) {
                if (! $study['status']) {
                    $status = false;
                }
            }

            // A publication has to be complete as a whole, as when it is published by hand.
            if ($asProject && ! $validation['report']['project']['status']) {
                $status = false;
            }

            // Dispatch ProcessSubmission if validation passes
            if ($status) {
                Log::info('embargo_publish_trace', [
                    'stage' => 'validate_and_submit_eln_draft_validation_passed',
                    'project_id' => $project->id,
                    'draft_id' => $draft->id,
                ]);

                Log::info('Validation passed for project, dispatching ProcessSubmission', [
                    'project_id' => $project->id,
                    'draft_id' => $draft->id,
                ]);

                // Track submission as validated and ready for publishing
                $this->trackSubmissionValidated($draft, $project, $project->owner);

                ProcessSubmission::dispatch($project);

                Log::info('embargo_publish_trace', [
                    'stage' => 'validate_and_submit_eln_draft_process_submission_dispatched',
                    'project_id' => $project->id,
                    'draft_id' => $draft->id,
                ]);
            } else {
                Log::info('embargo_publish_trace', [
                    'stage' => 'validate_and_submit_eln_draft_validation_failed',
                    'project_id' => $project->id,
                    'draft_id' => $draft->id,
                ]);

                Log::error('Validation failed for project', [
                    'project_id' => $project->id,
                    'draft_id' => $draft->id,
                ]);

                // Track validation failure
                $this->trackValidationFailed($draft, $project);

                app(ReportElnSubmissionFailure::class)->handle($draft, 'Validating the submission');
            }

        } catch (\Exception $e) {
            Log::error('Failed to finalize ELN submission processing', [
                'draft_id' => $draft->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            Log::info('embargo_publish_trace', [
                'stage' => 'validate_and_submit_eln_draft_exception',
                'draft_id' => $draft->id,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }

    /**
     * The job threw (not the same as failing validation): tell the submitter and the admins.
     */
    public function failed(Throwable $exception): void
    {
        $draft = Draft::find($this->draftId);

        if ($draft) {
            app(ReportElnSubmissionFailure::class)->handle($draft, 'Validating the submission', $exception);
        }
    }

    /**
     * Track submission as validated and ready for publishing
     */
    private function trackSubmissionValidated(Draft $draft, $project, $owner): void
    {
        try {
            $trackerService = app(ChemotionRepositoryTrackerService::class);

            // Check if tracking is enabled
            if ($draft->eln !== 'chemotion' || ! $trackerService->isEnabled()) {
                Log::debug('Chemotion tracking is disabled, skipping tracking for validated submission', [
                    'external_id' => $draft->external_id,
                    'project_id' => $project->id,
                ]);

                return;
            }

            $metadata = [
                'validation_status' => 'passed',
                'project_id' => $project->id,
                'studies_count' => $project->studies->count(),
                'validated_at' => now()->toISOString(),
                'ready_for_publishing' => true,
            ];

            $trackerService->updateElnSubmissionStatus(
                submissionId: $draft->external_id,
                newStatus: ChemotionRepositoryTrackerService::STATUS_PROCESSED,
                additionalMetadata: $metadata,
                ownerName: $owner->first_name.' '.$owner->last_name,
                ownerEmail: $owner->email
            );

            Log::info('Chemotion tracking updated for validated submission', [
                'external_id' => $draft->external_id,
                'project_id' => $project->id,
            ]);

        } catch (\Exception $e) {
            Log::warning('Failed to update Chemotion tracking for validated submission', [
                'external_id' => $draft->external_id,
                'project_id' => $project->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Track validation failure
     */
    private function trackValidationFailed(Draft $draft, $project): void
    {
        try {
            $trackerService = app(ChemotionRepositoryTrackerService::class);

            // Check if tracking is enabled
            if ($draft->eln !== 'chemotion' || ! $trackerService->isEnabled()) {
                Log::debug('Chemotion tracking is disabled, skipping tracking for failed validation', [
                    'external_id' => $draft->external_id,
                    'project_id' => $project->id,
                ]);

                return;
            }

            $metadata = [
                'validation_status' => 'failed',
                'project_id' => $project->id,
                'validation_failed_at' => now()->toISOString(),
            ];

            $trackerService->updateElnSubmissionStatus(
                submissionId: $draft->external_id,
                newStatus: ChemotionRepositoryTrackerService::STATUS_REJECTED,
                additionalMetadata: $metadata
            );

            Log::info('Chemotion tracking updated for failed validation', [
                'external_id' => $draft->external_id,
                'project_id' => $project->id,
            ]);

        } catch (\Exception $e) {
            Log::warning('Failed to update Chemotion tracking for failed validation', [
                'external_id' => $draft->external_id,
                'project_id' => $project->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
