<?php

namespace App\Models;

use App\Services\Content\SeoRules;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A game of the shared game library (游戏库): name, provider, parameters and
 * cover, without site copy. Sources: reference (collected from a site's
 * reference), ai (listed by the AI) or manual (added in the admin; never
 * overwritten).
 */
class LibraryGame extends Model
{
    protected $fillable = ['key', 'title', 'provider', 'data', 'image', 'source', 'site_id', 'is_active'];

    protected function casts(): array
    {
        return ['data' => 'array', 'is_active' => 'boolean'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /** One game, however its name is written ("Fortune Tiger", "fortune-tiger", "FORTUNE TIGER™"). */
    public static function keyFor(string $title): string
    {
        return mb_substr(preg_replace('/[^\p{L}\p{N}]+/u', '', SeoRules::normalize($title)), 0, 180);
    }
}
