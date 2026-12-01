<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unit_addresses', function (Blueprint $table) {
            // Modo de teste: com números aqui, o bot só responde a eles e ignora os demais
            // pacientes. Vazio/nulo = atendimento normal. Guardados como 55DDD+número,
            // separados por vírgula, no mesmo formato que a WAHA entrega ao n8n.
            $table->string('bot_test_phones', 255)->nullable()->after('bot_paused_until');
        });
    }

    public function down(): void
    {
        Schema::table('unit_addresses', function (Blueprint $table) {
            $table->dropColumn('bot_test_phones');
        });
    }
};
