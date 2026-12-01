<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_sessions', function (Blueprint $table) {
            // Até quando a conversa fica com o atendente humano. Vencido o prazo, a leitura
            // da sessão devolve o modo bot e o atendimento automático volta sozinho.
            $table->timestamp('human_until')->nullable()->after('mode');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_sessions', function (Blueprint $table) {
            $table->dropColumn('human_until');
        });
    }
};
