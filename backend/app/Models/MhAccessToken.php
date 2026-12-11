<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

/** Cached Hacienda bearer token, per taxpayer (user) and ambiente. Stored encrypted. */
class MhAccessToken extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'mh_access_tokens';

    protected $fillable = ['user', 'ambiente', 'token', 'expires_at'];

    protected $hidden = ['token'];

    protected function casts(): array
    {
        return ['token' => 'encrypted', 'expires_at' => 'datetime'];
    }
}
