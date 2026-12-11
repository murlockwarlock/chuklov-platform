<?php

namespace App\Modules\Sessions\Domain\Models;

use App\Modules\Identity\Domain\Models\Client;
use App\Modules\MedicalProfiles\Domain\Models\MedicalComplaintDefinition;
use App\Modules\MedicalProfiles\Domain\Models\MedicalProblemTag;
use App\Modules\Organizations\Domain\Models\Organization;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** @property int|null $medical_complaint_definition_id */
#[Fillable([
    'organization_id',
    'client_id',
    'medical_session_id',
    'patient_profile_id',
    'medical_complaint_definition_id',
    'lineage_key',
    'name',
    'frequency_mode',
    'frequency_count',
    'frequency_period_unit',
    'time_of_day',
    'before_score',
    'after_score',
    'needs_confirmation',
    'state',
    'sort_order',
    'encryption_key_version',
])]
class MedicalSessionPain extends Model
{
    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<MedicalSession, $this> */
    public function session(): BelongsTo
    {
        return $this->belongsTo(MedicalSession::class, 'medical_session_id');
    }

    /** @return BelongsToMany<MedicalProblemTag, $this> */
    public function problemTags(): BelongsToMany
    {
        return $this->belongsToMany(
            MedicalProblemTag::class,
            'medical_session_pain_tags',
            'medical_session_pain_id',
            'medical_problem_tag_id',
        )->withPivot('organization_id');
    }

    /** @return BelongsTo<MedicalComplaintDefinition, $this> */
    public function complaintDefinition(): BelongsTo
    {
        return $this->belongsTo(MedicalComplaintDefinition::class, 'medical_complaint_definition_id');
    }

    protected function casts(): array
    {
        return [
            'time_of_day' => 'array',
            'frequency_count' => 'integer',
            'before_score' => 'integer',
            'after_score' => 'integer',
            'needs_confirmation' => 'boolean',
            'sort_order' => 'integer',
            'encryption_key_version' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
