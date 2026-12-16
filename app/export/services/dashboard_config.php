<?php
declare(strict_types=1);

// Public browser configuration. Never put credentials or database connection details here.
return [
    'loader' => 'rest',
    // A custom same-origin ES module can export createLoader(settings).
    'module' => null,
    'settings' => ['url' => '../api/index.php/export'],
    'charts' => [
        'overview' => 'chartjs',
        'studio' => 'echarts',
        'engines' => ['chartjs', 'echarts', 'd3', 'apexcharts'],
    ],
];
git fetch origin
git switch -c merge-into-rutvik
git merge origin/rutvik
git push origin HEAD:rutvik