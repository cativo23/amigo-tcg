<?php

declare(strict_types=1);

namespace App\Livewire\Decks;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The deck editor. A shell only: the deck id in the URL names a deck in the
 * visitor's browser, and the page's script looks it up, so an id the server
 * has never seen is not an error here.
 */
#[Layout('layouts.revamp')]
final class Show extends Component
{
    public string $id = '';

    public function mount(string $id): void
    {
        abort_unless(config('features.decks'), 404);

        $this->id = $id;
    }

    public function render(): View
    {
        return view('livewire.decks.show')->layoutData([
            'title' => 'Deck builder',
            'description' => 'Build a 60-card Standard deck. It is saved in your browser.',
        ]);
    }
}
