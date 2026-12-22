<?php
/**
 * Purpose: Handles Team 2's JSON API under /ingestion/index.php/api/… and builds the upload service.
 *
 * Routed through PATH_INFO on the existing ingestion entry point, so the shared base-path detection
 * and session cookie path keep working without new public files.
 *
 * @author    Team 2 (Ingestion)
 * @copyright 2026 Sage Intacct Corporation, All Rights Reserved
 */
declare(strict_types=1);

require_once __DIR__ . '/service.php';
require_once __DIR__ . '/rules_extractor.php';
require_once __DIR__ . '/review.php';

function intelliFlowIngestionService(): InvoiceUploadService
{
    return new InvoiceUploadService(
        intelliFlowDatabase(),
        dirname(__DIR__, 2) . '/storage/uploads',
        intelliFlowUploadMaxBytes(),
        intelliFlowInvoiceExtractor(),
        ServerReader::fromEnvironment(dirname(__DIR__, 2))
    );
}

/** INTELLIFLOW_EXTRACTOR=rules (default) or mock; INTELLIFLOW_DATE_ORDER=DMY (default) or MDY for dates like 05/12/2026. */
function intelliFlowInvoiceExtractor(): InvoiceExtractor
{
    $kind = intelliFlowEnv('INTELLIFLOW_EXTRACTOR', 'rules');
    if ($kind === 'mock') {
        return new MockInvoiceExtractor();
    }
    if ($kind !== 'rules') {
        throw new RuntimeException('INTELLIFLOW_EXTRACTOR must be rules or mock.');
    }
    return new RuleBasedInvoiceExtractor(strtoupper(intelliFlowEnv('INTELLIFLOW_DATE_ORDER', 'DMY')));
}

/** The configured limit, lowered to what this PHP installation actually accepts. */
function intelliFlowUploadMaxBytes(): int
{
    $configured = intelliFlowEnv('INTELLIFLOW_UPLOAD_MAX_BYTES', '10485760');
    $limit = ctype_digit($configured) && (int) $configured > 0 ? (int) $configured : 10485760;
    foreach (['upload_max_filesize', 'post_max_size'] as $setting) {
        $ini = intelliFlowIniBytes((string) ini_get($setting));
        if ($ini > 0) {
            $limit = min($limit, $ini);
        }
    }
    return $limit;
}

/** Converts php.ini sizes such as 2M or 512K to bytes; 0 means unlimited. */
function intelliFlowIniBytes(string $value): int
{
    $value = trim($value);
    if (!preg_match('/^(\d+)\s*([KMG]?)$/iD', $value, $match)) {
        return 0;
    }
    $factor = ['' => 1, 'K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper($match[2])];
    return (int) $match[1] * $factor;
}

/** @return never */
function ingestionReply(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function ingestionJsonBody(): array
{
    $raw = file_get_contents('php://input');
    try {
        $decoded = json_decode($raw === false ? '' : $raw, true, 32, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new IngestionValidationException('Provide a valid JSON object.');
    }
    if (!is_array($decoded) || (array_is_list($decoded) && !($decoded === [] && str_starts_with(trim((string) $raw), '{')))) {
        throw new IngestionValidationException('Provide a JSON object.');
    }
    return $decoded;
}

/** @return array{tmp: string, name: string} */
function ingestionUploadedFile(int $maxBytes): array
{
    $contentLength = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
    $postLimit = intelliFlowIniBytes((string) ini_get('post_max_size'));
    if ($postLimit > 0 && $contentLength > $postLimit) {
        // PHP silently discards the whole body in this case, so $_FILES would just look empty.
        ingestionReply(413, ['error' => 'The file is larger than ' . InvoiceUploadService::formatBytes($maxBytes) . '.']);
    }
    $file = $_FILES['file'] ?? null;
    if (!is_array($file) || !is_int($file['error'] ?? null) || !is_string($file['tmp_name'] ?? null)) {
        throw new IngestionValidationException('Choose one file in the form field "file".');
    }
    switch ($file['error']) {
        case UPLOAD_ERR_OK:
            break;
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE:
            ingestionReply(413, ['error' => 'The file is larger than ' . InvoiceUploadService::formatBytes($maxBytes) . '.']);
        case UPLOAD_ERR_NO_FILE:
            throw new IngestionValidationException('Choose a file to upload.');
        case UPLOAD_ERR_PARTIAL:
            throw new IngestionValidationException('The upload was interrupted. Please try again.');
        default:
            throw new RuntimeException('PHP upload error code ' . $file['error'] . '.');
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        throw new RuntimeException('Rejected a file that was not received through HTTP upload.');
    }
    return ['tmp' => $file['tmp_name'], 'name' => is_string($file['name'] ?? null) ? $file['name'] : 'upload'];
}

/** @return never */
function ingestionSendDocument(array $document): void
{
    $fallback = preg_replace('/[^A-Za-z0-9._-]+/', '_', $document['filename']) ?: 'document';
    header('Content-Type: ' . $document['mime_type'] . ($document['mime_type'] === 'text/plain' ? '; charset=utf-8' : ''));
    header('Content-Length: ' . (string) filesize($document['path']));
    header("Content-Disposition: inline; filename=\"{$fallback}\"; filename*=UTF-8''" . rawurlencode($document['filename']));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($document['path']);
    exit;
}

/** @return never */
function intelliFlowIngestionApi(string $path): void
{
    try {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        $user = intelliFlowCurrentUser();
        if ($user === null) {
            ingestionReply(401, ['error' => 'Sign in first.']);
        }
        // Every request that changes something (POST, PUT) needs the session's CSRF token.
        if ($method !== 'GET' && !intelliFlowValidCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
            ingestionReply(403, ['error' => 'Invalid CSRF token.']);
        }
        $service = intelliFlowIngestionService();
        $review = new InvoiceReviewService(intelliFlowDatabase(), $service);

        if ($path === 'lookups') {
            $method === 'GET' ? ingestionReply(200, $review->lookups($user)) : ingestionReply(405, ['error' => 'Method not allowed.']);
        }
        if ($path === 'summary') {
            $method === 'GET'
                ? ingestionReply(200, ['summary' => $service->summary($user)])
                : ingestionReply(405, ['error' => 'Method not allowed.']);
        }
        if ($path === 'workspace') {
            $method === 'GET'
                ? ingestionReply(200, $service->workspace($user, [
                    'search' => $_GET['search'] ?? '',
                    'status' => $_GET['status'] ?? '',
                    'uploaded_date' => $_GET['uploaded_date'] ?? '',
                    'page' => $_GET['page'] ?? 1,
                    'page_size' => $_GET['page_size'] ?? 10,
                ]))
                : ingestionReply(405, ['error' => 'Method not allowed.']);
        }
        if (preg_match('#^invoices/([1-9][0-9]{0,11})/submit$#D', $path, $match)) {
            $method === 'POST'
                ? ingestionReply(200, $review->submit((int) $match[1], $user))
                : ingestionReply(405, ['error' => 'Method not allowed.']);
        }
        if (preg_match('#^invoices/([1-9][0-9]{0,11})/resubmit$#D', $path, $match)) {
            $method === 'POST'
                ? ingestionReply(200, $review->resubmit((int) $match[1], $user))
                : ingestionReply(405, ['error' => 'Method not allowed.']);
        }
        if (preg_match('#^workspace/invoices/([1-9][0-9]{0,11})$#D', $path, $match)) {
            $method === 'GET'
                ? ingestionReply(200, ['invoice' => $service->invoiceRecord((int) $match[1], $user)])
                : ingestionReply(405, ['error' => 'Method not allowed.']);
        }
        if ($path === 'uploads') {
            if ($method === 'GET') {
                ingestionReply(200, ['uploads' => $service->listUploads($user)]);
            }
            if ($method === 'POST') {
                $file = ingestionUploadedFile($service->maxBytes());
                ingestionReply(201, $service->store($file['tmp'], $file['name'], $user));
            }
            ingestionReply(405, ['error' => 'Method not allowed.']);
        }
        if (preg_match('#^uploads/([1-9][0-9]{0,11})(?:/(text|document|server-read|review|confirm|split|invoice))?$#D', $path, $match)) {
            $id = (int) $match[1];
            $action = $match[2] ?? '';
            if ($action === '' && $method === 'GET') {
                ingestionReply(200, ['upload' => $service->get($id, $user, true)]);
            }
            if ($action === 'text' && $method === 'POST') {
                ingestionReply(200, ['upload' => $service->submitText($id, $user, ingestionJsonBody())]);
            }
            if ($action === 'server-read' && $method === 'POST') {
                // A reading can take several seconds; release the session lock so the user's other requests are not blocked.
                session_write_close();
                // ?fresh=1 reads the file again even if an identical file was read on the server before.
                ingestionReply(200, ['upload' => $service->serverRead($id, $user, ($_GET['fresh'] ?? '') === '1')]);
            }
            if ($action === 'review' && $method === 'GET') {
                ingestionReply(200, $review->get($id, $user));
            }
            
            if ($action === 'review' && ($method === 'PUT' || $method === 'POST')) {
                ingestionReply(200, $review->save($id, $user, ingestionJsonBody()));
            }
            if ($action === 'confirm' && $method === 'POST') {
                ingestionReply(201, $review->confirm($id, $user, ingestionJsonBody()));
            }
            if ($action === 'invoice' && ($method === 'PUT' || $method === 'POST')) {
                ingestionReply(200, $review->revise($id, $user, ingestionJsonBody()));
            }
            if ($action === 'split' && $method === 'POST') {
                // No body (or {}) splits as proposed in the upload's bill_split.
                $hasBody = trim((string) file_get_contents('php://input')) !== '';
                ingestionReply(201, $service->split($id, $user, $hasBody ? ingestionJsonBody() : []));
            }
            if ($action === 'document' && $method === 'GET') {
                ingestionSendDocument($service->document($id, $user));
            }
            ingestionReply(405, ['error' => 'Method not allowed.']);
        }
        ingestionReply(404, ['error' => 'Endpoint not found.']);
    } catch (ReviewFormatException | ReviewIncompleteException $exception) {
        ingestionReply(422, ['error' => $exception->getMessage(), 'problems' => $exception->problems]);
    } catch (IngestionValidationException $exception) {
        ingestionReply(422, ['error' => $exception->getMessage()]);
    } catch (InvoiceSubmissionConflictException $exception) {
        ingestionReply(409, ['error' => $exception->getMessage()]);
    } catch (IngestionForbiddenException $exception) {
        ingestionReply(403, ['error' => $exception->getMessage()]);
    } catch (IngestionNotFoundException $exception) {
        ingestionReply(404, ['error' => $exception->getMessage()]);
    } catch (ServerReaderBusyException $exception) {
        header('Retry-After: 5');
        ingestionReply(503, ['error' => $exception->getMessage(), 'retry' => true]);
    } catch (ServerReaderUnavailableException $exception) {
        ingestionReply(503, ['error' => $exception->getMessage(), 'retry' => false]);
    } catch (Throwable $exception) {
        error_log('Ingestion API request failed: ' . $exception->getMessage());
        ingestionReply(500, ['error' => 'Request failed. Check the server log.']);
    }
}
