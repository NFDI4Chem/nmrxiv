<?php

namespace App\Http\Resources;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DatasetResource extends JsonResource
{
    private bool $lite = true;

    private array $properties = [];

    public function lite(bool $lite, ?array $properties = []): self
    {
        $this->lite = $lite;
        if ($properties && count($properties) > 0) {
            $this->properties = $properties;
        }

        return $this;
    }

    /**
     * Transform the resource into an array.
     *
     * @param  Request  $request
     * @return array|Arrayable|\JsonSerializable
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'type' => $this->type,
            'identifier' => $this->identifier,
            'doi' => $this->doi,
            'project' => [
                'name' => $this->project ? $this->project->name : '',
                'public_url' => $this->project ? $this->project->public_url : null,
            ],
            'study' => [
                'name' => $this->study ? $this->study->name : '',
                'public_url' => $this->study ? $this->study->public_url : null,
            ],
            'owner' => new UserResource($this->owner),
            'dataset_photo_url' => $this->dataset_photo_url,
            'is_public' => $this->is_public,
            'public_url' => $this->public_url ? $this->public_url : null,
            'has_nmrium' => $this->has_nmrium,
            'assignments' => $this->publicAssignments(),
            'external_url' => $this->external_url,
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
            $this->mergeWhen(in_array('nmrium', $this->properties), function () {
                return [
                    'nmrium_info' => $this->resource->normalizedNmriumInfo(),
                ];
            }),
        ];
    }

    /**
     * The peaks that were assigned to atoms, without how and when they were entered.
     * The atoms are numbered from 1 in the order of `smiles`, where that is known.
     *
     * @return array{acs: string, atom_peaks: list<array{atom: string|null, peak: mixed, label: string|null}>, smiles: string|null}|null
     */
    private function publicAssignments(): ?array
    {
        if (! $this->resource->hasAssignments()) {
            return null;
        }
        $saved = $this->resource->assignments;

        return [
            'acs' => trim((string) ($saved['acs'] ?? '')),
            'atom_peaks' => array_values($saved['atom_peaks'] ?? []),
            'smiles' => $saved['smiles'] ?? null,
        ];
    }
}
