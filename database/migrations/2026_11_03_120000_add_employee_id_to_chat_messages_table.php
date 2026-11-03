<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A conversa passa a ser particular: médico ↔ um atendente. As mensagens antigas (da recepção
        // compartilhada) ficam sem atendente, não aparecem em nenhuma conversa e somem em até 7 dias.
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->foreignId('employee_id')->nullable()->after('doctor_id')->constrained('employees')->cascadeOnDelete();
            $table->index(['doctor_id', 'employee_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('chat_messages', function (Blueprint $table) {
            $table->dropForeign(['employee_id']);
            $table->dropIndex(['doctor_id', 'employee_id', 'created_at']);
            $table->dropColumn('employee_id');
        });
    }
};
