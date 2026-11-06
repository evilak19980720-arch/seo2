<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

class Page extends Model
{
    protected $fillable = ['site_id', 'type', 'slug', 'title', 'meta_title', 'meta_description', 'content', 'noindex', 'publish_at', 'index_verdict', 'index_checked_at'];

    /** What a visitor reads: a change to any of these is a change of the page (sitemap lastmod, dateModified). */
    public const CONTENT_FIELDS = ['slug', 'title', 'meta_title', 'meta_description', 'content'];

    protected function casts(): array
    {
        return ['content' => 'array', 'noindex' => 'boolean', 'publish_at' => 'datetime', 'content_changed_at' => 'datetime', 'index_checked_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::saving(function (Page $page) {
            if (! $page->exists || $page->contentChanged(self::CONTENT_FIELDS)) {
                $page->content_changed_at = now();
            }
        });
    }

    /** True when one of the fields holds something else than before (re-saving the same copy is no change). */
    public function contentChanged(array $fields): bool
    {
        foreach ($fields as $field) {
            if ($this->isDirty($field) && json_encode($this->getOriginal($field)) !== json_encode($this->getAttribute($field))) {
                return true;
            }
        }

        return false;
    }

    /** When the page last changed for its readers; a page released later counts from its release. */
    public function modifiedAt(): ?Carbon
    {
        $changed = $this->content_changed_at ?? $this->updated_at;
        if ($this->publish_at && $this->publish_at->isPast() && (! $changed || $this->publish_at->gt($changed))) {
            return $this->publish_at;
        }

        return $changed;
    }

    /** Live now: no release date, or one that has passed. */
    public function isReleased(): bool
    {
        return $this->publish_at === null || $this->publish_at->lte(now());
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function path(): string
    {
        return trim($this->slug, '/');
    }
}
