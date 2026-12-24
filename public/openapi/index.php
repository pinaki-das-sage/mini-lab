<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/common/view/web.php';
require_once dirname(__DIR__, 2) . '/app/common/view/openapi.php';

// Retain the earlier public URL with the same permissions and allowlist as /docs.
$user = intelliFlowCurrentUser();
session_write_close();
intelliFlowServeOpenApi('/spec' . ($_SERVER['PATH_INFO'] ?? ''), $user);
