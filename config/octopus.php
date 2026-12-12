<?php

return [
    'api_base_url' => env('OCTOPUS_API_BASE_URL', 'https://api.oegb-kraken.energy'),
    'api_key' => env('OCTOPUS_API_KEY'),
    'account' => env('OCTOPUS_ACCOUNT'),
    'export_mpan' => env('OCTOPUS_EXPORT_MPAN'),
    'import_mpan' => env('OCTOPUS_IMPORT_MPAN'),
    'export_serial_number' => env('OCTOPUS_EXPORT_SERIAL_NUMBER'),
    'import_serial_number' => env('OCTOPUS_IMPORT_SERIAL_NUMBER'),
];
