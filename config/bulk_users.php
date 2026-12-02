<?php

return [
    'default_password' => env('BULK_USER_DEFAULT_PASSWORD'),
    'python_binary' => env('BULK_USER_UPLOAD_PYTHON', 'python'),
    'max_rows' => 500,
    'max_file_kilobytes' => 3072,
];
