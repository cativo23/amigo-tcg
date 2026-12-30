<?php

declare(strict_types=1);

namespace App\Livewire\Staff;

use App\Support\OwnerStats as Stats;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
final class OwnerStats extends Component
{
    public function mount(): void
    {
        Gate::authorize('manage-platform-settings');
    }

    public function render(Stats $stats): View
    {
        Gate::authorize('manage-platform-settings');

        return view('livewire.staff.owner-stats', [
            'members' => $stats->members(),
            'verified' => $stats->verified(),
            'publicCollections' => $stats->publicCollections(),
            'days' => $stats->daily(),
        ]);
    }
}
