<?php

declare(strict_types=1);

namespace RoundlyConsulting\Advertisements\Actions;

use Illuminate\Support\Facades\DB;
use RoundlyConsulting\Advertisements\Models\Advertisement;
use RoundlyConsulting\Advertisements\Models\Placement;
use RoundlyConsulting\Advertisements\Support\PlacementResolver;

final class AttachPlacements
{
    public function __construct(
        private readonly PlacementResolver $resolver,
    ) {}

    /**
     * @param  iterable<int, Placement|int|string>  $placements
     */
    public function execute(Advertisement $advertisement, iterable $placements): Advertisement
    {
        $keys = $this->resolver->resolveKeys($placements);

        // One transaction: Eloquent inserts the join rows one by one, so a failing id would
        // otherwise leave the rows before it (and, for a sync, the detach) behind.
        DB::transaction(fn () => $advertisement->placements()->syncWithoutDetaching($keys));

        return $advertisement->load('placements');
    }
}
