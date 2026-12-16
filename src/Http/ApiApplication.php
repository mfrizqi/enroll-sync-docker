<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Core\Action;
use EnrolmentSync\Core\ExistingEnrolments;
use EnrolmentSync\Core\ImportInputException;
use EnrolmentSync\Core\ImportSummary;
use EnrolmentSync\Core\Reason;
use EnrolmentSync\Infrastructure\DatabaseException;
use EnrolmentSync\Infrastructure\ImportBusyException;
use EnrolmentSync\Infrastructure\JsonLogger;
use EnrolmentSync\Infrastructure\PreviewStore;

/** Thin HTTP adapter over the import core. Routing, parameter checking and JSON only. */
final class ApiApplication
{
    /**
     * @param \Closure(): ExistingEnrolments $existing
     * @param \Closure(string): ImportSummary $applyImport receives the stored upload path
     */
    public function __construct(
        private readonly PreviewStore $store,
        private readonly \Closure $existing,
        private readonly \Closure $applyImport,
        private readonly JsonLogger $logger,
    ) {
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        try {
            return $this->route($request);
        } catch (ImportInputException $e) {
            return HttpResponse::error(422, 'invalid_file', $e->getMessage());
        } catch (ImportBusyException $e) {
            return HttpResponse::error(409, 'import_in_progress', $e->getMessage());
        } catch (DatabaseException $e) {
            return HttpResponse::error(500, 'database_error', $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->log('error', 'http.unexpected', ['class' => $e::class, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);

            return HttpResponse::error(500, 'internal_error', 'An unexpected error occurred. See the server log for details.');
        }
    }

    private function route(HttpRequest $r): HttpResponse
    {
        $path = rtrim($r->path, '/');
        if ($path === '/api/health') {
            return HttpResponse::json(200, ['status' => 'ok']);
        }
        if ($path === '/api/previews') {
            return $r->method === 'POST' ? $this->createPreview($r) : $this->notAllowed('POST');
        }
        if (preg_match('#^/api/previews/([^/]+)(?:/(rows|apply|rejects\.csv))?$#', $path, $m) !== 1) {
            return HttpResponse::error(404, 'not_found', 'No such endpoint.');
        }

        $id = $m[1];
        $meta = $this->store->find($id);
        if ($meta === null) {
            return HttpResponse::error(404, 'preview_not_found', 'Preview not found or expired. Upload the file again.');
        }

        return match ($m[2] ?? '') {
            '' => $r->method === 'GET' ? HttpResponse::json(200, $meta) : $this->notAllowed('GET'),
            'rows' => $r->method === 'GET' ? $this->rows($id, $r) : $this->notAllowed('GET'),
            'rejects.csv' => $r->method === 'GET'
                ? HttpResponse::download($this->store->rejectsPath($id), 'text/csv; charset=utf-8', 'rejects.csv')
                : $this->notAllowed('GET'),
            'apply' => $r->method === 'POST' ? $this->apply($id) : $this->notAllowed('POST'),
        };
    }

    private function createPreview(HttpRequest $r): HttpResponse
    {
        $file = $r->files['file'] ?? null;
        $error = is_array($file) ? (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            return HttpResponse::error(413, 'file_too_large', 'The file is larger than the server allows.');
        }
        if ($error !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)) {
            return HttpResponse::error(400, 'no_file', 'Send the CSV as multipart form field "file".');
        }
        if (PHP_SAPI === 'cli-server' && !is_uploaded_file($file['tmp_name'])) {
            return HttpResponse::error(400, 'no_file', 'Upload was not received correctly.');
        }

        $meta = $this->store->create($file['tmp_name'], (string) ($file['name'] ?? 'upload.csv'), ($this->existing)());
        $this->logger->log('info', 'http.preview_created', ['preview' => $meta['id'], 'rows' => $meta['summary']['total'], 'size' => $meta['size']]);

        return HttpResponse::json(201, $meta);
    }

    private function rows(string $id, HttpRequest $r): HttpResponse
    {
        $action = null;
        $reason = null;
        if (($r->query['action'] ?? '') !== '') {
            $action = Action::tryFrom($r->query['action']);
            if ($action === null) {
                return HttpResponse::error(400, 'bad_filter', 'Unknown action filter.');
            }
        }
        if (($r->query['reason'] ?? '') !== '') {
            $reason = Reason::tryFrom($r->query['reason']);
            if ($reason === null) {
                return HttpResponse::error(400, 'bad_filter', 'Unknown reason filter.');
            }
        }
        $page = max(1, (int) ($r->query['page'] ?? 1));
        $perPage = min(500, max(1, (int) ($r->query['per_page'] ?? 100)));

        $result = $this->store->rows($id, $action, $reason, $r->query['q'] ?? '', $page, $perPage);

        return HttpResponse::json(200, [
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'per_page' => $perPage,
        ]);
    }

    private function apply(string $id): HttpResponse
    {
        $summary = ($this->applyImport)($this->store->uploadPath($id));
        $this->store->markApplied($id, $summary);
        $this->logger->log('info', 'http.import_applied', ['preview' => $id, 'summary' => $summary->toArray()]);

        return HttpResponse::json(200, [
            'preview_id' => $id,
            'summary' => $summary->toArray(),
            'guard_skipped' => $summary->guardSkipped,
        ]);
    }

    private function notAllowed(string $allowed): HttpResponse
    {
        return new HttpResponse(405, ['Allow' => $allowed, 'Content-Type' => 'application/json; charset=utf-8'], '{"error":{"code":"method_not_allowed","message":"Method not allowed."}}');
    }
}
