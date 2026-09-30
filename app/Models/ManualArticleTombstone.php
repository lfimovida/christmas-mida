<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * LF-100441: um artigo da matriz do manual que o admin apagou. O
 * ManualArticlesSeeder (em cada arranque) não o volta a criar.
 */
class ManualArticleTombstone extends Model
{
    protected $fillable = ['seed_slug', 'deleted_by'];
}
