<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

/** Kardex: one stock change of an item in a sucursal (signed cantidad, resulting saldo). Append-only. */
class MovimientoInventario extends Model
{
    protected $connection = 'mongodb';
    protected $table = 'movimientos_inventario'; // laravel-mongodb 5 ignores $collection
    const UPDATED_AT = null;

    protected $fillable = ['company_id', 'item_id', 'sucursal_id', 'tipo', 'cantidad', 'saldo', 'motivo', 'ref', 'usuario'];

    protected $casts = ['cantidad' => 'float', 'saldo' => 'float'];
}
