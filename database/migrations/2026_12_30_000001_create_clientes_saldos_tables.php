<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('clientes_saldos_sucursal')) {
            Schema::create('clientes_saldos_sucursal', function (Blueprint $table) {
                $table->id();
                $table->string('rfc', 30)->index();
                $table->unsignedInteger('id_global')->default(0)->index();
                $table->string('branch_code', 50)->index();
                $table->decimal('saldo', 15, 2)->default(0);
                $table->boolean('existe_en_sucursal')->default(false);
                $table->timestamp('synced_at')->nullable();
                $table->timestamps();

                $table->unique(['rfc', 'branch_code'], 'clientes_saldos_rfc_branch_unique');
            });
        }

        if (!Schema::hasTable('clientes_saldos_cursores')) {
            Schema::create('clientes_saldos_cursores', function (Blueprint $table) {
                $table->id();
                $table->string('branch_code', 50)->unique();
                $table->unsignedBigInteger('ultimo_cambio_id')->default(0);
                $table->timestamp('ultimo_check_at')->nullable();
                $table->text('ultimo_error')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('clientes_saldos_cursores');
        Schema::dropIfExists('clientes_saldos_sucursal');
    }
};
