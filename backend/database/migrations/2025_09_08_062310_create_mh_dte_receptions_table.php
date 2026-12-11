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
        Schema::connection('mongodb')->create('mh_dte_receptions', function (Blueprint $table) {
            $table->string('user');
            $table->string('ambiente')->nullable();
            $table->integer('id_envio')->nullable();
            $table->string('version')->nullable();
            $table->string('codigo_generacion')->nullable();
            $table->string('numero_control')->nullable();
            $table->string('tipo_dte')->nullable();
            $table->json('signed_dte')->nullable();
            $table->string('estado')->nullable();
            $table->timestamp('fh_procesamiento')->nullable();
            $table->text('sello_recepcion')->nullable();
            $table->json('observaciones')->nullable();
            $table->json('response_body')->nullable();
            $table->integer('status_code')->nullable();
            $table->timestamps();
            
            // Add indexes for better query performance
            $table->index('user');
            $table->index('estado');
            $table->index('tipo_dte');
            $table->index('codigo_generacion');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('mongodb')->dropIfExists('mh_dte_receptions');
    }
};
