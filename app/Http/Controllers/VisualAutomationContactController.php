<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesContactFilter;
use App\Http\Resources\ContactResource;
use App\Models\Contact;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEnrollment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class VisualAutomationContactController extends Controller
{
    use ResolvesContactFilter;

    public function index(Request $request, int $visualAutomationId): Response
    {
        $automation = VisualAutomation::query()
            ->withCount('enrollments')
            ->findOrFail($visualAutomationId);

        $filter = $this->resolveFilter($request, ['completed', 'active']);

        $contacts = $this->contactsQuery($automation, $filter)
            ->addSelect(['enrollment_status' => $this->latestEnrollmentStatus($automation)])
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Contact $contact): array => [
                ...ContactResource::make($contact)->resolve($request),
                // A column of the subquery below, not a model property.
                'enrollment_status' => $contact->getAttribute('enrollment_status'),
            ]);

        return Inertia::render('visual-automations/Contacts', [
            'automation' => [
                'id' => $automation->id,
                'name' => $automation->name,
                'enrollments_count' => $automation->enrollments_count,
            ],
            'contacts' => $contacts,
            'filter' => $filter,
            'stats' => $this->stats($automation),
        ]);
    }

    /**
     * The status of the newest enrollment of the contact in this automation,
     * as a subquery. One query gives the status of each row on the page.
     *
     * @return Builder<VisualAutomationEnrollment>
     */
    private function latestEnrollmentStatus(VisualAutomation $automation): Builder
    {
        return VisualAutomationEnrollment::query()
            ->select('status')
            ->whereColumn('contact_id', 'contacts.id')
            ->where('visual_automation_id', $automation->id)
            ->latest('id')
            ->limit(1);
    }

    /**
     * @return array{contacts: int, completed: int, active: int}
     */
    private function stats(VisualAutomation $automation): array
    {
        $enrollments = $automation->enrollments();

        return [
            'contacts' => (clone $enrollments)->count(),
            'completed' => (clone $enrollments)->where('status', 'completed')->count(),
            'active' => (clone $enrollments)->where('status', 'active')->count(),
        ];
    }

    /**
     * @return Builder<Contact>
     */
    private function contactsQuery(VisualAutomation $automation, string $filter): Builder
    {
        $query = Contact::query()
            ->orderBy('name')
            ->orderBy('id');

        $scope = fn ($q) => $q->where('visual_automation_id', $automation->id);

        if ($filter === 'completed') {
            return $query->whereHas('visualAutomationEnrollments', function ($q) use ($scope): void {
                $scope($q)->where('status', 'completed');
            });
        }

        if ($filter === 'active') {
            return $query->whereHas('visualAutomationEnrollments', function ($q) use ($scope): void {
                $scope($q)->where('status', 'active');
            });
        }

        return $query->whereHas('visualAutomationEnrollments', $scope);
    }
}
