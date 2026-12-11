<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class MhDteSigned extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'mh_dte_signeds';
    protected $fillable = ['user', 'dte', 'signed', 'type', 'status', 'body', 'company_id', 'sucursal_id', 'punto_venta_id', 'user_id'];
    protected $primaryKey = '_id';
}
