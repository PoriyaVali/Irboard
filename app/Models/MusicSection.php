<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A section of the app's music page. See app/Services/MusicLibrary.php. */
class MusicSection extends Model
{
    protected $table = 'v2_music_section';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'show' => 'boolean',
        'sort' => 'integer',
    ];
}
