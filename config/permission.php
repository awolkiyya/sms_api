
<?php

use Spatie\Permission\DefaultTeamResolver;
use App\Models\Permission;
use App\Models\Role;

return [

    /*
    |--------------------------------------------------------------------------
    | Models
    |--------------------------------------------------------------------------
    */

    'models' => [

        'permission' => Permission::class,

        'role' => Role::class,

        'team' => null,

        'default_model' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Table Names
    |--------------------------------------------------------------------------
    */

    'table_names' => [

        'roles' => 'roles',

        'permissions' => 'permissions',

        'model_has_permissions' => 'model_has_permissions',

        'model_has_roles' => 'model_has_roles',

        'role_has_permissions' => 'role_has_permissions',
    ],

    /*
    |--------------------------------------------------------------------------
    | Column Names
    |--------------------------------------------------------------------------
    */

    'column_names' => [

        'role_pivot_key' => null,

        'permission_pivot_key' => null,

        /*
         * Your application models use UUID primary keys.
         * The morph ID column must therefore be UUID-compatible
         * in the Spatie migrations.
         */
        'model_morph_key' => 'model_id',

        'team_foreign_key' => 'team_id',
    ],

    /*
    |--------------------------------------------------------------------------
    | Permission Registration
    |--------------------------------------------------------------------------
    */

    'register_permission_check_method' => true,

    'register_octane_reset_listener' => false,

    /*
    |--------------------------------------------------------------------------
    | Events
    |--------------------------------------------------------------------------
    */

    'events_enabled' => false,

    /*
    |--------------------------------------------------------------------------
    | Teams
    |--------------------------------------------------------------------------
    */

    'teams' => false,

    'team_resolver' => DefaultTeamResolver::class,

    /*
    |--------------------------------------------------------------------------
    | Passport
    |--------------------------------------------------------------------------
    */

    'use_passport_client_credentials' => false,

    /*
    |--------------------------------------------------------------------------
    | Exception Messages
    |--------------------------------------------------------------------------
    */

    'display_permission_in_exception' => false,

    'display_role_in_exception' => false,

    /*
    |--------------------------------------------------------------------------
    | Wildcard Permissions
    |--------------------------------------------------------------------------
    */

    'enable_wildcard_permission' => false,

    // 'wildcard_permission' => Spatie\Permission\WildcardPermission::class,

    /*
    |--------------------------------------------------------------------------
    | Cache
    |--------------------------------------------------------------------------
    */

    'cache' => [

        'expiration_time' => DateInterval::createFromDateString('24 hours'),

        'key' => 'spatie.permission.cache',

        'store' => 'default',

        // 'column_names_except' => ['created_at', 'updated_at', 'deleted_at'],
    ],

];
