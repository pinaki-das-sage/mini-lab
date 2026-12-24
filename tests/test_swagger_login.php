<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/common/view/web.php';

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};

putenv('APP_BASE_PATH=/qa');
$check(intelliFlowSwaggerReturnUrl('/qa/swagger.html') === '/qa/swagger.html', 'The local Swagger page is an allowed return target.');
$check(intelliFlowSwaggerReturnUrl('/qa/swagger.html?spec=ingestion') === '/qa/swagger.html?spec=ingestion', 'A permitted specification selection is preserved.');
foreach ([
    'https://example.test/qa/swagger.html',
    '//example.test/qa/swagger.html',
    '/qa/../swagger.html',
    '/qa/swagger.html?spec=unknown',
    '/qa/swagger.html?next=https://example.test',
    '/swagger.html',
] as $candidate) {
    $check(intelliFlowSwaggerReturnUrl($candidate) === null, 'Unsafe or malformed return target was rejected: ' . $candidate);
}
$check(intelliFlowSwaggerReturnUrl(null) === null, 'A normal login has no return target and keeps its home redirect.');

putenv('APP_BASE_PATH=');
$_SERVER['SCRIPT_NAME'] = '/qa/login/index.php';
$check(intelliFlowSwaggerReturnUrl('/qa/swagger.html') === '/qa/swagger.html', 'The inferred application base path is respected.');

echo "Swagger login return: {$checks} checks passed.\n";
