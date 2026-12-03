<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

use Illuminate\Database\Eloquent\Relations\MorphToMany;

/**
 * morphToMany / morphedByMany of a tenant model: pivot writes require the owning model to
 * resolve with its scope (see GuardsPivotWrites). Reads are not affected.
 */
class ParentScopedMorphToMany extends MorphToMany
{
    use GuardsPivotWrites;
}
