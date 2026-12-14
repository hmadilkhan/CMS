<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Guest links: a link sent to an outside sub-contractor (no CRM user) that
 * opens ONE project's activity - department notes, department fields, files -
 * read-only, without logging in (client, 2026-12-15).
 *
 * The token is looked up by its SHA-256 hash (token_hash) and kept encrypted
 * with the app key (token_encrypted) so staff can copy or email the same link
 * again later. A link works until expires_at (null = no expiry) or until it is
 * revoked; it may be opened any number of times.
 *
 * Also adds the "Project Guest Links" permission (create, send, revoke),
 * granted to Admin; Super Admin passes every gate already.
 */
return new class extends Migration
{
    private const PERMISSION = 'Project Guest Links';

    public function up(): void
    {
        Schema::create('project_guest_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->text('token_encrypted');
            $table->string('guest_name')->nullable();
            $table->string('last_sent_to')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_opened_at')->nullable();
            $table->unsignedInteger('open_count')->default(0);
            $table->timestamps();
        });

        $now = now();

        if (! DB::table('permissions')->where('name', self::PERMISSION)->where('guard_name', 'web')->exists()) {
            DB::table('permissions')->insert([
                'name' => self::PERMISSION,
                'guard_name' => 'web',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roleId = DB::table('roles')->where('name', 'Admin')->where('guard_name', 'web')->value('id');
        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->where('guard_name', 'web')->value('id');

        if ($roleId && $permissionId && ! DB::table('role_has_permissions')->where(['role_id' => $roleId, 'permission_id' => $permissionId])->exists()) {
            DB::table('role_has_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('project_guest_links');

        $ids = DB::table('permissions')->where('name', self::PERMISSION)->pluck('id');
        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
