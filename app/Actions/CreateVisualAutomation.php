<?php

namespace App\Actions;

use App\Models\User;
use App\Models\VisualAutomation;
use Illuminate\Support\Facades\DB;

class CreateVisualAutomation
{
    /**
     * Create a draft visual automation in the client of the user. The user is
     * the author. A new automation is never live, so it enrolls no contact
     * until it passes the activation check.
     *
     * @param  array<string, mixed>  $definition  The validated name, workflow and other saved fields.
     * @param  list<int>|null  $projectIds  Null puts the automation in no project.
     */
    public function handle(User $user, array $definition, ?array $projectIds = null): VisualAutomation
    {
        return DB::transaction(function () use ($user, $definition, $projectIds): VisualAutomation {
            $automation = VisualAutomation::create([
                ...$definition,
                'client_id' => $user->client_id,
                'user_id' => $user->id,
                'status' => VisualAutomation::STATUS_DRAFT,
            ]);

            if ($projectIds !== null) {
                $automation->syncProjects($projectIds);
            }

            return $automation;
        });
    }
}
