<?php

declare(strict_types=1);

namespace App\View\Components;

use App\Models\AccessPlan;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\Component;
use Illuminate\View\View;

class AccessPlans extends Component
{
    public function render(): View
    {
        // Safe during staged deployment before the new migration is applied.
        $catalogReady = Schema::hasTable('access_plans');
        $plans = $catalogReady
            ? AccessPlan::query()->published()->orderBy('sort_order')->orderBy('id')->get()->groupBy('audience')
            : collect();

        return view('main.partials.access-plans-v2', compact('plans', 'catalogReady'));
    }
}
