<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A game provider of the shared game library: name, logo and facts (founded, owner, number of games). */
class LibraryProvider extends Model
{
    protected $fillable = ['key', 'name', 'logo', 'data', 'source'];

    protected function casts(): array
    {
        return ['data' => 'array'];
    }
}
