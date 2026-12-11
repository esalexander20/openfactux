<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

/** A saved product/service. `precio` is always WITHOUT IVA. */
class Item extends Model
{
    protected $connection = 'mongodb';
    protected $collection = 'items';

    // `stock` ({sucursal_id: cantidad}) is never mass-assigned: it only changes through App\Services\Inventario.
    protected $fillable = ['descripcion', 'tipoItem', 'uniMedida', 'precio', 'activo', 'rapido', 'codigo', 'controla_stock', 'stock_minimo'];

    protected $casts = ['precio' => 'float', 'tipoItem' => 'integer', 'uniMedida' => 'integer', 'activo' => 'boolean', 'rapido' => 'boolean', 'controla_stock' => 'boolean', 'stock_minimo' => 'float', 'tiene_foto' => 'boolean'];
}
