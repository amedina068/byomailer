<?php

namespace App\Http\Controllers;

use App\Enums\EnrollmentExitReason;
use App\Http\Controllers\Concerns\ResolvesContactFilter;
use App\Http\Resources\ContactResource;
use App\Models\Contact;
use App\Models\VisualAutomation;
use App\Models\VisualAutomationEnrollment;
use App\Services\VisualAutomationEmailStats;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class VisualAutomationContactController extends Controller
{
    use ResolvesContactFilter;

    /**
     * The filters and stats of the contacts that left at a goal or at an
     * exit condition.
     *
     * @var array<string, EnrollmentExitReason>
     */
    private const EXIT_FILTERS = [
        'converted' => EnrollmentExitReason::Goal,
        'exited' => EnrollmentExitReason::ExitCondition,
    ];

    public function index(Request $request, int $visualAutomationId, VisualAutomationEmailStats $emailStats): Response
    {
        $automation = VisualAutomation::query()
            ->withEnrolledContactsCount()
            ->findOrFail($visualAutomationId);

        $filter = $this->resolveFilter($request, ['completed', 'active', ...array_keys(self::EXIT_FILTERS)]);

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
            'emails' => $emailStats->nodeReport($automation),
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
     * The counts of contacts, not of enrollments. A contact that entered the
     * automation again has several enrollments. Only the newest one can be
     * active, so a contact with no active enrollment is completed. A
     * contact that converted in two enrollments counts one time.
     *
     * @return array{contacts: int, completed: int, active: int, converted: int, exited: int}
     */
    private function stats(VisualAutomation $automation): array
    {
        $enrollments = $automation->enrollments();
        $contacts = (clone $enrollments)->distinct()->count('contact_id');
        $active = (clone $enrollments)->where('status', 'active')->count();

        return [
            'contacts' => $contacts,
            'completed' => $contacts - $active,
            'active' => $active,
            'converted' => (clone $enrollments)->where('exit_reason', EnrollmentExitReason::Goal)->distinct()->count('contact_id'),
            'exited' => (clone $enrollments)->where('exit_reason', EnrollmentExitReason::ExitCondition)->distinct()->count('contact_id'),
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

        // A contact that is in the automation again is active, not completed.
        if ($filter === 'completed') {
            return $query->whereHas('visualAutomationEnrollments', $scope)
                ->whereDoesntHave('visualAutomationEnrollments', function ($q) use ($scope): void {
                    $scope($q)->where('status', 'active');
                });
        }

        if (isset(self::EXIT_FILTERS[$filter])) {
            return $query->whereHas('visualAutomationEnrollments', function ($q) use ($scope, $filter): void {
                $scope($q)->where('exit_reason', self::EXIT_FILTERS[$filter]);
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
