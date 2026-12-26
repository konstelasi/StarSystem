<?php

namespace Modules\Frontend;

use App\Models\SchemaModel;
use App\PublicAccess\PublicModel;
use Illuminate\Database\Eloquent\Collection;

/**
 * The models of the address table and how each is public, read once for a
 * caller that follows many addresses in a row. FrontendRouter::read() makes
 * it. It is as old as that call, so it is kept no longer than the work that
 * asked for it.
 */
final class AddressedModels
{
    /**
     * @param  Collection<int, SchemaModel>  $models  By id, with their fields.
     * @param  array<int, PublicModel>  $public  By model id.
     */
    public function __construct(
        public readonly Collection $models,
        public readonly array $public,
    ) {}
}
