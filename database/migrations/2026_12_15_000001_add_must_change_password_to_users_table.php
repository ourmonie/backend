<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A member added by staff never chooses their own password: one is
     * generated, emailed, and the account stays unusable until they replace
     * it. This flag is what the sign-in guard reads.
     *
     * It defaults to false, so every account that already exists keeps
     * working exactly as it does today - the column changes nothing until
     * someone deliberately sets it.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(false)->after('password_changed_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('must_change_password');
        });
    }
};
