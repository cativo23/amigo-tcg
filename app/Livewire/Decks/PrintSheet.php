<?php

declare(strict_types=1);

namespace App\Livewire\Decks;

use App\Modules\Decks\Index\StandardIndex;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The printable deck list. A shell only, like the editor: the page's script
 * finds the deck in the visitor's browser and builds the sheet there. The
 * player details on the sheet are typed and kept in the browser too, so the
 * server never sees a deck or a player (a minor's birthdate included).
 */
#[Layout('layouts.revamp')]
final class PrintSheet extends Component
{
    public string $id = '';

    public function mount(string $id): void
    {
        $this->id = $id;
    }

    public function render(StandardIndex $index): View
    {
        return view('livewire.decks.print', [
            // The date of the card list the sheet is built from: public metadata, printed in the sheet's footer.
            'indexDate' => $index->exists() ? (string) $index->meta()['date'] : null,
        ])->layoutData([
            'title' => 'Print deck',
            'description' => 'Print a Standard deck list for a tournament. Player details stay in your browser.',
        ]);
    }
}
