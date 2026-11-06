<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One search-engine crawler request read from the access log. */
class CrawlerVisit extends Model
{
    public $timestamps = false;

    protected $fillable = ['site_id', 'bot', 'verified', 'ip', 'method', 'path', 'status', 'bytes', 'user_agent', 'visited_at'];

    protected function casts(): array
    {
        return ['verified' => 'boolean', 'visited_at' => 'datetime'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }
}
