<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Personas ya encontradas por DNI (apiperu.pe u otra fuente de RENIEC). El nombre de un DNI
        // no cambia: se guarda para siempre y la siguiente consulta no gasta el plan del proveedor.
        Schema::create('personas_dni', function (Blueprint $table) {
            $table->char('dni', 8)->primary();
            $table->string('nombres', 150)->default('');
            $table->string('apellido_paterno', 100)->default('');
            $table->string('apellido_materno', 100)->default('');
            $table->string('nombre_completo', 300);
            $table->string('fuente', 30);
            $table->timestamps();
        });

        // Cada consulta al proveedor de pago: para respetar el tope mensual y saber quién la pidió.
        Schema::create('consultas_externas', function (Blueprint $table) {
            $table->id();
            $table->string('proveedor', 30);
            $table->string('documento', 15);
            $table->string('resultado', 20); // encontrado | no_existe | error
            $table->string('consultante', 60)->default(''); // cliente:ID, empresa:ID o general
            $table->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consultas_externas');
        Schema::dropIfExists('personas_dni');
    }
};
