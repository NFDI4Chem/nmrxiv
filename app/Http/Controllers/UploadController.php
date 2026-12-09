<?php

namespace App\Http\Controllers;

use App\Models\Draft;
use App\Models\Project;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class UploadController extends Controller
{
    public function upload(Request $request)
    {
        $draftId = $request->get('draft_id');

        if (is_numeric($draftId)) {
            $draft = Draft::find((int) $draftId);

            if ($draft && $request->user()?->can('updateDraft', $draft)) {
                $project = Project::where('draft_id', $draft->id)->first();

                if ($project && $project->status !== 'draft') {
                    return redirect()->route('publish', ['draft' => $draft->id]);
                }
            }
        }

        return Inertia::render('Upload', [
            'draft_id' => $draftId,
            'step' => $request->get('step'),
            'deposition' => $request->get('deposition'),
        ]);
    }

    public function publish(Request $request, Draft $draft)
    {
        $this->authorize('updateDraft', $draft);

        $project = Project::where('draft_id', $draft->id)->first();

        if (! $project) {
            return redirect()->route('upload', ['draft_id' => $draft->id]);
        }

        if (! Gate::forUser(Auth::user())->check('updateProject', $project)) {
            throw new AuthorizationException;
        }

        $validation = $project->validation;
        $validation->process();

        return Inertia::render('Publish', [
            'draft' => $draft,
            'project' => Project::with(['studies.datasets', 'studies.sample.molecules', 'studies.sample.mixtureComposition.components.molecule', 'owner', 'citations', 'fundingReferences', 'authors', 'tags', 'license'])->where('draft_id', $draft->id)->first(),
            'validation' => $validation,
        ]);
    }

    /**
     * Fallback for publish/{draft} when the draft no longer exists.
     *
     * Processing removes the draft before the project reaches a terminal
     * status, so a manual refresh of the publish page in that window used to
     * 404. While the project still points at the draft, send the user to the
     * project page instead. Unknown drafts keep returning 404.
     */
    public function publishDraftMissing(Request $request): RedirectResponse
    {
        $draftId = $request->route('draft');

        if (! is_numeric($draftId)) {
            abort(404);
        }

        $project = Project::where('draft_id', (int) $draftId)->first();

        if (! $project || ! Gate::forUser($request->user())->check('viewProject', $project)) {
            abort(404);
        }

        $message = in_array($project->status, ['queued', 'processing'], true)
            ? 'Your submission is still being processed. You will receive an email once it is complete.'
            : 'Your submission has been processed.';

        return redirect()->route('dashboard.projects', $project)->with('success', $message);
    }
}
