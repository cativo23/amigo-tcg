<?php

declare(strict_types=1);

namespace App\Livewire\Decks;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The deck list. A shell only: the decks live in the visitor's browser, so
 * the server sends no deck data and the page's script fills it in.
 */
#[Layout('layouts.revamp')]
final class Index extends Component
{
    public function mount(): void
    {
        abort_unless(config('features.decks'), 404);
    }

    public function render(): View
    {
        return view('livewire.decks.index')->layoutData([
            'title' => 'Decks',
            'description' => 'Build 60-card Standard decks. They are saved in your browser.',
        ]);
    }
}
