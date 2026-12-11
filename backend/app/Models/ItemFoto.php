<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

/** Product photo, re-encoded JPEG stored in Mongo (backed up with the data; containers have no persistent disk). */
class ItemFoto extends Model
{
    protected $connection = 'mongodb';
    protected $table = 'item_fotos'; // laravel-mongodb 5 ignores $collection

    protected $fillable = ['company_id', 'item_id', 'mime', 'data'];
}
