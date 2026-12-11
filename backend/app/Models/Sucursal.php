<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class Sucursal extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'sucursales';

    protected $fillable = [
        'nombre', 'tipoEstablecimiento', 'codEstableMH', 'codEstable', 'direccion', 'telefono', 'correo', 'activo',
    ];

    protected $casts = ['activo' => 'boolean'];
}
