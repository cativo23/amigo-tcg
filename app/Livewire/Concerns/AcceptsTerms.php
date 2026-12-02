<?php

declare(strict_types=1);

namespace App\Livewire\Concerns;

use App\Models\User;

/**
 * Adds the required terms box to a signup component and records which
 * terms version the new member accepted. The record is written with
 * forceFill: the columns are not fillable, so no mass assignment can
 * forge an acceptance.
 */
trait AcceptsTerms
{
    public bool $terms_accepted = false;

    /**
     * Merged into the form's own rules so a missing tick is reported
     * together with every other field error.
     *
     * @return array<string, list<string>>
     */
    protected function termsRules(): array
    {
        return ['terms_accepted' => ['accepted']];
    }

    /**
     * @return array<string, string>
     */
    protected function termsMessages(): array
    {
        return ['terms_accepted.accepted' => 'Please accept the Terms of use and the Privacy policy.'];
    }

    /**
     * Sets the acceptance on the unsaved or about-to-be-saved account, so it
     * lands in the same write as the account itself.
     */
    protected function fillTermsAcceptance(User $user): void
    {
        $user->forceFill([
            'terms_version' => config('amigotcg.terms.version'),
            'terms_accepted_at' => now(),
            'terms_accepted_via' => 'signup',
        ]);
    }
}
