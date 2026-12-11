<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
        |--------------------------------------------------------------------------
        | Load Spatie Configuration
        |--------------------------------------------------------------------------
        */

        $teams = (bool) config('permission.teams');

        $testing = (bool) config('permission.testing');

        $tableNames = config('permission.table_names');

        $columnNames = config('permission.column_names');

        if (empty($tableNames) || empty($columnNames)) {
            throw new RuntimeException(
                'Spatie permission configuration is missing. Run php artisan config:clear.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Resolve Table Names
        |--------------------------------------------------------------------------
        */

        $permissionsTable = $tableNames['permissions'] ?? null;
        $rolesTable = $tableNames['roles'] ?? null;
        $modelHasPermissionsTable = $tableNames['model_has_permissions'] ?? null;
        $modelHasRolesTable = $tableNames['model_has_roles'] ?? null;
        $roleHasPermissionsTable = $tableNames['role_has_permissions'] ?? null;

        if (
            ! $permissionsTable ||
            ! $rolesTable ||
            ! $modelHasPermissionsTable ||
            ! $modelHasRolesTable ||
            ! $roleHasPermissionsTable
        ) {
            throw new RuntimeException(
                'One or more Spatie permission table names are missing.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Resolve Column Names
        |--------------------------------------------------------------------------
        */

        $pivotRole = $columnNames['role_pivot_key'] ?? 'role_id';

        $pivotPermission = $columnNames['permission_pivot_key']
            ?? 'permission_id';

        $modelMorphKey = $columnNames['model_morph_key'] ?? 'model_id';

        $teamForeignKey = $columnNames['team_foreign_key'] ?? 'team_id';

        if ($teams && empty($teamForeignKey)) {
            throw new RuntimeException(
                'The team_foreign_key is missing from config/permission.php.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Existing Tables
        |--------------------------------------------------------------------------
        |
        | Do not silently skip existing tables. This migration should create
        | a complete permission schema on a fresh database.
        |
        */

        $requiredTables = [
            $permissionsTable,
            $rolesTable,
            $modelHasPermissionsTable,
            $modelHasRolesTable,
            $roleHasPermissionsTable,
        ];

        foreach ($requiredTables as $tableName) {
            if (Schema::hasTable($tableName)) {
                throw new RuntimeException(
                    "Cannot create Spatie permission schema: table [{$tableName}] already exists."
                );
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Permissions Table
        |--------------------------------------------------------------------------
        */

        Schema::create($permissionsTable, function (Blueprint $table): void {
            $table->uuid('id')->primary();

            $table->string('name');
            $table->string('guard_name');

            $table->timestamps();

            $table->unique(
                ['name', 'guard_name'],
                'permissions_name_guard_name_unique'
            );
        });

        /*
        |--------------------------------------------------------------------------
        | Roles Table
        |--------------------------------------------------------------------------
        */

        Schema::create($rolesTable, function (Blueprint $table) use (
            $teams,
            $testing,
            $teamForeignKey
        ): void {
            $table->uuid('id')->primary();

            if ($teams || $testing) {
                $table->uuid($teamForeignKey)->nullable();

                $table->index(
                    $teamForeignKey,
                    'roles_team_foreign_key_index'
                );
            }

            $table->string('name');
            $table->string('guard_name');

            $table->timestamps();

            if ($teams || $testing) {
                $table->unique(
                    [
                        $teamForeignKey,
                        'name',
                        'guard_name',
                    ],
                    'roles_team_name_guard_name_unique'
                );
            } else {
                $table->unique(
                    ['name', 'guard_name'],
                    'roles_name_guard_name_unique'
                );
            }
        });

        /*
        |--------------------------------------------------------------------------
        | Model Has Permissions Table
        |--------------------------------------------------------------------------
        */

        Schema::create($modelHasPermissionsTable, function (Blueprint $table) use (
            $permissionsTable,
            $pivotPermission,
            $modelMorphKey,
            $teamForeignKey,
            $teams
        ): void {
            $table->uuid($pivotPermission);

            $table->string('model_type');

            // Application models use UUID primary keys.
            $table->uuid($modelMorphKey);

            $table->index(
                [$modelMorphKey, 'model_type'],
                'model_has_permissions_model_id_model_type_index'
            );

            $table->foreign($pivotPermission)
                ->references('id')
                ->on($permissionsTable)
                ->cascadeOnDelete();

            if ($teams) {
                $table->uuid($teamForeignKey);

                $table->index(
                    $teamForeignKey,
                    'model_has_permissions_team_foreign_key_index'
                );

                $table->primary(
                    [
                        $teamForeignKey,
                        $pivotPermission,
                        $modelMorphKey,
                        'model_type',
                    ],
                    'model_has_permissions_permission_model_type_primary'
                );
            } else {
                $table->primary(
                    [
                        $pivotPermission,
                        $modelMorphKey,
                        'model_type',
                    ],
                    'model_has_permissions_permission_model_type_primary'
                );
            }
        });

        /*
        |--------------------------------------------------------------------------
        | Model Has Roles Table
        |--------------------------------------------------------------------------
        */

        Schema::create($modelHasRolesTable, function (Blueprint $table) use (
            $rolesTable,
            $pivotRole,
            $modelMorphKey,
            $teamForeignKey,
            $teams
        ): void {
            $table->uuid($pivotRole);

            $table->string('model_type');

            // Application models use UUID primary keys.
            $table->uuid($modelMorphKey);

            $table->index(
                [$modelMorphKey, 'model_type'],
                'model_has_roles_model_id_model_type_index'
            );

            $table->foreign($pivotRole)
                ->references('id')
                ->on($rolesTable)
                ->cascadeOnDelete();

            if ($teams) {
                $table->uuid($teamForeignKey);

                $table->index(
                    $teamForeignKey,
                    'model_has_roles_team_foreign_key_index'
                );

                $table->primary(
                    [
                        $teamForeignKey,
                        $pivotRole,
                        $modelMorphKey,
                        'model_type',
                    ],
                    'model_has_roles_role_model_type_primary'
                );
            } else {
                $table->primary(
                    [
                        $pivotRole,
                        $modelMorphKey,
                        'model_type',
                    ],
                    'model_has_roles_role_model_type_primary'
                );
            }
        });

        /*
        |--------------------------------------------------------------------------
        | Role Has Permissions Table
        |--------------------------------------------------------------------------
        */

        Schema::create($roleHasPermissionsTable, function (Blueprint $table) use (
            $permissionsTable,
            $rolesTable,
            $pivotPermission,
            $pivotRole
        ): void {
            $table->uuid($pivotPermission);
            $table->uuid($pivotRole);

            $table->foreign($pivotPermission)
                ->references('id')
                ->on($permissionsTable)
                ->cascadeOnDelete();

            $table->foreign($pivotRole)
                ->references('id')
                ->on($rolesTable)
                ->cascadeOnDelete();

            $table->primary(
                [$pivotPermission, $pivotRole],
                'role_has_permissions_permission_id_role_id_primary'
            );
        });

        /*
        |--------------------------------------------------------------------------
        | Clear Spatie Permission Cache
        |--------------------------------------------------------------------------
        */

        app('cache')
            ->store(
                config('permission.cache.store') !== 'default'
                    ? config('permission.cache.store')
                    : null
            )
            ->forget(config('permission.cache.key'));
    }

    public function down(): void
    {
        $tableNames = config('permission.table_names');

        if (empty($tableNames)) {
            throw new RuntimeException(
                'Spatie permission configuration is missing.'
            );
        }

        /*
        |--------------------------------------------------------------------------
        | Drop Tables In Foreign-Key Dependency Order
        |--------------------------------------------------------------------------
        */

        Schema::dropIfExists(
            $tableNames['role_has_permissions']
        );

        Schema::dropIfExists(
            $tableNames['model_has_roles']
        );

        Schema::dropIfExists(
            $tableNames['model_has_permissions']
        );

        Schema::dropIfExists(
            $tableNames['roles']
        );

        Schema::dropIfExists(
            $tableNames['permissions']
        );

        /*
        |--------------------------------------------------------------------------
        | Clear Permission Cache
        |--------------------------------------------------------------------------
        */

        app('cache')
            ->store(
                config('permission.cache.store') !== 'default'
                    ? config('permission.cache.store')
                    : null
            )
            ->forget(config('permission.cache.key'));
    }
};
