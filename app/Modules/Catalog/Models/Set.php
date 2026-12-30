<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Modules\Catalog\Support\SetLogo;
use App\Support\Cast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

final class Set extends Model
{
    protected $fillable = [
        'tcgdex_id',
        'name',
        'abbreviation',
        'series',
        'released_on',
        'card_count',
        'logo_url',
        'variant_counts',
    ];

    protected function casts(): array
    {
        return [
            'released_on' => 'date',
            'card_count' => 'integer',
            'variant_counts' => 'array',
        ];
    }

    /**
     * The logo to render: never one stored from a host other than tcgdex's
     * assets host, so a row written before that host check can't show a
     * foreign image.
     */
    public function getSafeLogoUrlAttribute(): ?string
    {
        $logo = $this->logo_url;

        return SetLogo::url(Cast::string($this->attributes['tcgdex_id'] ?? null), is_string($logo) ? $logo : null);
    }

    /**
     * The code a set is known by on a tab, tray or summary line: its
     * abbreviation (PBL), else its tcgdex id (ME05), upper-cased.
     */
    public function getDisplayCodeAttribute(): string
    {
        return Str::upper($this->abbreviation ?: $this->tcgdex_id);
    }

    /** @return HasMany<Card, $this> */
    public function cards(): HasMany
    {
        return $this->hasMany(Card::class);
    }
}
