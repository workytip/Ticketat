<?php

namespace App\Models\Scopes;

use App\Support\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Limits every query on a tenant-owned model to the current organization (ADR 0001).
 *
 * **Row-level multi-tenancy.** All organizations share the same tables; each row has an
 * organization_id. The danger is forgetting "where organization_id = ?" in one query and
 * showing one university's attendees to another. A *global scope* removes that risk:
 * Laravel adds this where clause to every query on the model automatically, so
 * Event::find(5) means "event 5 *of the current organization*", and another
 * organization's event 5 is simply not found (404).
 *
 * **Fail closed.** With no current organization (a job or command that forgot to set one),
 * CurrentOrganization::id() throws, instead of the query silently returning every
 * organization's rows. Code that must cross organizations says so explicitly, with
 * withoutGlobalScopes() or MembershipService::inOrganization().
 */
final class OrganizationScope implements Scope
{
    /**
     * Called by Eloquent for every query on the model. qualifyColumn() gives
     * "events.organization_id", so the clause stays unambiguous in joins.
     */
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('organization_id'), app(CurrentOrganization::class)->id());
    }
}
