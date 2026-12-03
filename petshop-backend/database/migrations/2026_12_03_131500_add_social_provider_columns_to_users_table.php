<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'provider_name')) {
                $table->string('provider_name', 30)->nullable()->after('avatar_url');
            }
            if (! Schema::hasColumn('users', 'provider_id')) {
                $table->string('provider_id', 255)->nullable()->after('provider_name');
            }
            if (! Schema::hasColumn('users', 'avatar')) {
                $table->string('avatar', 500)->nullable()->after('provider_id');
            }
            $table->index(['provider_name', 'provider_id'], 'users_provider_lookup_index');
        });

        // Non-destructive backfill from any existing oauth_* columns
        if (Schema::hasColumn('users', 'oauth_provider')) {
            DB::table('users')
                ->whereNotNull('oauth_provider')
                ->whereNull('provider_name')
                ->update([
                    'provider_name' => DB::raw('oauth_provider'),
                    'provider_id'   => DB::raw('oauth_provider_id'),
                    'avatar'        => DB::raw('avatar_url'),
                ]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex('users_provider_lookup_index');
            $cols = array_filter(
                ['provider_name', 'provider_id', 'avatar'],
                fn ($col) => Schema::hasColumn('users', $col)
            );
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
