<?php
/**
 * Purpose: Serves only the allowlisted OpenAPI documents to Swagger UI.
 *
 * @author    Pinaki Das <pinaki.das@sage.com>
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/common/view/web.php';

require_once dirname(__DIR__, 2) . '/app/common/view/openapi.php';

$user = intelliFlowCurrentUser();
session_write_close();
intelliFlowServeOpenApi('/spec/' . ltrim($_SERVER['PATH_INFO'] ?? '', '/'), $user);
