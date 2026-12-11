<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('dte_resumen', function (Blueprint $table) {
            $table->id();
            $table->decimal('totalNoSuj', 8, 2)->default(0.00)->nullable();
            $table->decimal('totalExenta', 8, 2)->default(0.00)->nullable();
            $table->decimal('totalGravada', 8, 2)->default(0.00)->nullable();
            $table->decimal('subTotalVentas', 8, 2)->default(0.00)->nullable();
            $table->decimal('descuNoSuj', 8, 2)->default(0.00)->nullable();
            $table->decimal('descuExenta', 8, 2)->default(0.00)->nullable();
            $table->decimal('descuGravada', 8, 2)->default(0.00)->nullable();
            $table->decimal('porcentajeDescuento', 8, 2)->default(0.00)->nullable();
            $table->decimal('totalDescu', 8, 2)->default(0.00)->nullable();
            $table->decimal('subTotal', 8, 2)->default(0.00)->nullable();
            $table->decimal('ivaRete1', 8, 2)->default(0.00)->nullable();
            $table->decimal('reteRenta', 8, 2)->default(0.00)->nullable();
            $table->decimal('montoTotalOperacion', 8, 2)->default(0.00)->nullable();
            $table->decimal('totalNoGravado', 8, 2)->default(0.00)->nullable();
            $table->decimal('totalPagar', 8, 2)->default(0.00)->nullable();
            $table->string('totalLetras')->nullable();
            $table->decimal('totalIva', 8, 2)->default(0.00)->nullable();
            $table->decimal('saldoFavor', 8, 2)->default(0.00)->nullable();
            $table->integer('condicionOperacion')->default(1);
            $table->json('pagos')->nullable();
            $table->string('numPagoElectronico')->nullable();
            $table->json('tributos')->nullable();

            /*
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
            */
    //22
            $table->decimal('totalNoSuj',8,2)->default(0.00);
            $table->decimal('totalExenta',8,2)->default(0.00);
            $table->decimal('totalGravada',8,2)->default(0.00);
            $table->decimal('subTotalVentas',8,2)->default(0.00);
            $table->decimal('descuNoSuj',8,2)->default(0.00);
            $table->decimal('descuExenta',8,2)->default(0.00);
            $table->decimal('descuGravada',8,2)->default(0.00);
            $table->decimal('porcentajeDescuento',8,2)->default(0.00);
            $table->decimal('totalDescu',8,2)->default(0.00);
            $table->decimal('subTotal',8,2)->default(0.00);
            $table->decimal('ivaRete1',8,2)->default(0.00);
            $table->decimal('reteRenta',8,2)->default(0.00);
            $table->decimal('montoTotalOperacion',8,2)->default(0.00);
            $table->decimal('totalNoGravado',8,2)->default(0.00);
            $table->decimal('totalPagar',8,2)->default(0.00);
            $table->decimal('totalIva',8,2)->default(0.00);
            $table->decimal('saldoFavor',8,2)->default(0.00);
            $table->int('condicionOperacion')->default(1);
            $table->int('pagos',8,2)->nullable();
            $table->int('numPagoElectronico')->nullable();
            $table->int('tributos')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('dte_resumen');
    }
};
