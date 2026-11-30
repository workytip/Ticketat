<?php

namespace App\Models\Concerns;

use App\Models\Organization;
use App\Models\Scopes\OrganizationScope;
use App\Support\CurrentOrganization;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * For top-level tenant-owned models (venues, events...): the table has `organization_id`.
 *
 * - Every query is limited to the current organization (OrganizationScope).
 * - New rows get the current organization automatically.
 *
 * Child rows (sections, seats) do not use this trait: they are only reached through
 * their scoped parent, never queried on their own.
 *
 * @mixin Model
 */
trait BelongsToOrganization
{
    /**
     * Laravel calls boot{TraitName}() once for every model using the trait: the place to
     * register the global scope and the "creating" hook for all of them at once.
     */
    public static function bootBelongsToOrganization(): void
    {
        static::addGlobalScope(new OrganizationScope);

        // ??= keeps an organization_id set explicitly (flows without a current one)
        static::creating(function (Model $model): void {
            $model->organization_id ??= app(CurrentOrganization::class)->id();
        });
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
