<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Berkas upload dan hasil parsing disimpan pada disk "local" (storage/app),
    | di luar document root public/.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => env('APP_URL').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        // Disk khusus aplikasi: storage/app/uploads dan storage/app/results.
        'uploads' => [
            'driver' => 'local',
            'root' => storage_path('app/uploads'),
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        'results' => [
            'driver' => 'local',
            'root' => storage_path('app/results'),
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
