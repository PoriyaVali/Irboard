<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A song of the app's music page. See app/Services/MusicLibrary.php. */
class MusicTrack extends Model
{
    protected $table = 'v2_music_track';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'show' => 'boolean',
        'size' => 'integer',
        'duration' => 'integer',
        'bitrate' => 'integer',
        'plays' => 'integer',
        'downloads' => 'integer',
    ];
}
