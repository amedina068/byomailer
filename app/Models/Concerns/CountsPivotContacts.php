<?php

namespace App\Models\Concerns;

use App\Models\Contact;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Counts the contacts of a tag, a list, a topic or a sequence from the pivot
 * table only.
 *
 * `withCount('contacts')` joins `contacts` for the tenant scope, and reads one
 * contact row for each pivot row. The join changes no number: a foreign key
 * deletes the pivot rows of a deleted contact, and the app attaches a contact
 * only to records of its own client. The tenant scope of the parent query
 * keeps the records of other clients out.
 */
trait CountsPivotContacts
{
    /**
     * @return BelongsToMany<Contact, $this>
     */
    abstract public function contacts(): BelongsToMany;

    /**
     * Add the number of contacts to each row, like `withCount('contacts')`.
     * The constraint can use only the columns of the pivot table.
     *
     * @param  Builder<static>  $query
     * @param  (Closure(QueryBuilder): mixed)|null  $constraint
     */
    public function scopeWithPivotContactsCount(Builder $query, string $as = 'contacts_count', ?Closure $constraint = null): void
    {
        $contacts = $this->contacts();

        $query->addSelect([
            $as => DB::table($contacts->getTable())
                ->selectRaw('count(*)')
                ->whereColumn($contacts->getQualifiedForeignPivotKeyName(), $contacts->getQualifiedParentKeyName())
                ->when($constraint, fn (QueryBuilder $pivot) => $constraint($pivot)),
        ]);
    }

    /**
     * The number of contacts of this record.
     *
     * @param  (Closure(QueryBuilder): mixed)|null  $constraint
     */
    public function pivotContactsCount(?Closure $constraint = null): int
    {
        return $this->contacts()
            ->newPivotQuery()
            ->when($constraint, fn (QueryBuilder $pivot) => $constraint($pivot))
            ->count();
    }
}
