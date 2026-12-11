<?php
declare(strict_types=1);

// This configuration is sent to the browser. Do not put credentials here.
return [
    'loader' => 'rest',
    'rest' => ['url' => '../api/index.php/export/vendor-spend'],
];
