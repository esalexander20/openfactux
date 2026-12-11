<?php

namespace App\Models;

use MongoDB\Laravel\Eloquent\Model;

class DteResumen extends Model
{
    //
    protected $connection = 'mongodb';
    protected $collection = 'DteResumenes';
    protected $primaryKey = '_id';

    protected $fillable = [
        'totalNoSuj',
        'totalExenta',
        'totalGravada',
        'subTotalVentas',
        'descuNoSuj',
        'descuExenta',
        'descuGravada',
        'porcentajeDescuento',
        'totalDescu',
        'subTotal',
        'ivaRete1',
        'reteRenta',
        'montoTotalOperacion',
        'totalNoGravado',
        'totalPagar',
        'totalLetras',
        'totalIva',
        'saldoFavor',
        'condicionOperacion',
        'pagos',
        'numPagoElectronico',
        'tributos'
    ];
    
    protected $casts = [
        'totalNoSuj' => 'decimal:2',
        'totalExenta' => 'decimal:2',
        'totalGravada' => 'decimal:2',
        'subTotalVentas' => 'decimal:2',
        'descuNoSuj' => 'decimal:2',
        'descuExenta' => 'decimal:2',
        'descuGravada' => 'decimal:2',
        'porcentajeDescuento' => 'decimal:2',
        'totalDescu' => 'decimal:2',
        'subTotal' => 'decimal:2',
        'ivaRete1' => 'decimal:2',
        'reteRenta' => 'decimal:2',
        'montoTotalOperacion' => 'decimal:2',
        'totalNoGravado' => 'decimal:2',
        'totalPagar' => 'decimal:2',
        'totalIva' => 'decimal:2',
        'saldoFavor' => 'decimal:2',
        'condicionOperacion' => 'integer',
        'pagos' => 'array',
        'tributos' => 'array'
    ];
}
