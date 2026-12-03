<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'phone')) {
                $table->string('phone', 50)->nullable()->after('email');
            }
            if (! Schema::hasColumn('users', 'city')) {
                $table->string('city', 100)->nullable()->after('phone');
            }
            if (! Schema::hasColumn('users', 'address')) {
                $table->text('address')->nullable()->after('city');
            }
            if (! Schema::hasColumn('users', 'avatar_url')) {
                $table->string('avatar_url', 500)->nullable()->after('address');
            }
            if (! Schema::hasColumn('users', 'oauth_provider')) {
                $table->string('oauth_provider', 30)->nullable()->index()->after('avatar_url');
            }
            if (! Schema::hasColumn('users', 'oauth_provider_id')) {
                $table->string('oauth_provider_id', 255)->nullable()->index()->after('oauth_provider');
            }
            if (! Schema::hasColumn('users', 'has_local_password')) {
                $table->boolean('has_local_password')->default(true)->after('password');
            }
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $cols = array_filter(
                ['phone', 'city', 'address', 'avatar_url', 'oauth_provider', 'oauth_provider_id', 'has_local_password'],
                fn ($col) => Schema::hasColumn('users', $col)
            );
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
