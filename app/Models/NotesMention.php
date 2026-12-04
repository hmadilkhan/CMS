<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class NotesMention extends Model
{
    use HasFactory;

    protected $guarded = [];

    protected $casts = [
        'edit_expires_at' => 'datetime',
        'edit_link_opened_at' => 'datetime',
    ];
}
