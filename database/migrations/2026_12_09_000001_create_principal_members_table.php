<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Member Directory's Principal Members section.
 *
 * A principal is a display designation, not a financial or identity state.
 * A row here says only "show this member at the head of the directory, in
 * this order" - nothing about balances, permissions or verification changes
 * because of it, and an administrator can add, remove or re-order these
 * without a deploy.
 *
 * Deliberately a separate table rather than columns on `members`: the
 * ordering is presentation config, and keeping it off the member record
 * means it can never be swept into a member update, a mass assignment, or a
 * financial adjustment by accident.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('principal_members', function (Blueprint $table) {
            $table->id();

            // One row per member: a member cannot head the directory twice.
            // A member row that disappears carries its designation with it.
            $table->foreignId('member_id')
                ->unique()
                ->constrained('members')
                ->cascadeOnDelete();

            // The configured organizational hierarchy. Lower heads the list,
            // so an administrator can put the chairman first and the rest
            // beneath without any notion of rank living in the code.
            $table->unsignedInteger('sort_order')->default(0)->index();

            $table->timestamps();
        });

        // The directory's default ordering is registration date across the
        // whole active membership. Without this every page of the directory
        // is a filesort over the full member table.
        Schema::table('members', function (Blueprint $table) {
            $table->index('member_since');
        });
    }

    public function down(): void
    {
        Schema::table('members', function (Blueprint $table) {
            $table->dropIndex(['member_since']);
        });

        Schema::dropIfExists('principal_members');
    }
};
