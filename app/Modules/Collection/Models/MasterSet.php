<?php

declare(strict_types=1);

namespace App\Modules\Collection\Models;

use App\Modules\Collection\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Model;

/**
 * A set a member counts by print instead of by card number.
 *
 * @property int $id
 * @property int $user_id
 * @property int $set_id
 */
final class MasterSet extends Model
{
    protected $fillable = ['user_id', 'set_id'];

    protected static function booted(): void
    {
        self::addGlobalScope(new TenantScope);
    }
}
