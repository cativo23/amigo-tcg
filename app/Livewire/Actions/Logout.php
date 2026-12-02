<?php

namespace App\Livewire\Actions;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;

class Logout
{
    /**
     * Log the current user out of the application.
     */
    public function __invoke(): void
    {
        Auth::guard('web')->logout();

        Session::invalidate();
        Session::regenerateToken();

        // The next page clears this browser's account deck caches (resources/js/app.js). Only an explicit
        // logout does: an expired session must keep edits that are still waiting to be sent.
        Session::flash('decks.signed-out', true);
    }
}
