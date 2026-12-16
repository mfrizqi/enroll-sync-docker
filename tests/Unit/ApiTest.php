<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Unit;

use EnrolmentSync\Core\EmptyExistingEnrolments;
use EnrolmentSync\Core\ImportSummary;
use EnrolmentSync\Http\ApiApplication;
use EnrolmentSync\Http\HttpRequest;
use EnrolmentSync\Http\HttpResponse;
use EnrolmentSync\Infrastructure\ImportBusyException;
use EnrolmentSync\Infrastructure\JsonLogger;
use EnrolmentSync\Infrastructure\PreviewStore;
use EnrolmentSync\Tests\Support\TempCsv;
use PHPUnit\Framework\TestCase;

final class ApiTest extends TestCase
{
    private string $root;
    /** @var list<string> */
    private array $applied = [];
    private bool $busy = false;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/api-test-' . bin2hex(random_bytes(4));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function app(): ApiApplication
    {
        return new ApiApplication(
            new PreviewStore($this->root),
            static fn () => new EmptyExistingEnrolments(),
            function (string $path): ImportSummary {
                if ($this->busy) {
                    throw new ImportBusyException('Another import is still running. Nothing was changed; try again shortly.');
                }
                $this->applied[] = $path;

                return new ImportSummary();
            },
            new JsonLogger(null),
        );
    }

    /** @param array<string, string> $query */
    private function call(string $method, string $path, array $query = [], ?string $uploadPath = null): HttpResponse
    {
        $files = $uploadPath === null ? [] : ['file' => ['name' => '../evil/sample.csv', 'tmp_name' => $uploadPath, 'error' => UPLOAD_ERR_OK, 'size' => 1]];

        return $this->app()->handle(new HttpRequest($method, $path, $query, $files));
    }

    /** @return array<string, mixed> */
    private function json(HttpResponse $r): array
    {
        return json_decode($r->bodyAsString(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function preview(): array
    {
        $r = $this->call('POST', '/api/previews', [], __DIR__ . '/../fixtures/sample.csv');
        self::assertSame(201, $r->status);

        return $this->json($r);
    }

    public function testUploadCreatesAPreviewWithSummaryAndNoServerPaths(): void
    {
        $meta = $this->preview();
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $meta['id']);
        self::assertSame('sample.csv', $meta['filename']);
        self::assertSame(36, $meta['summary']['total']);
        self::assertSame([32, 2, 2], [$meta['summary']['create'], $meta['summary']['skip'], $meta['summary']['conflict']]);
        self::assertSame(4, $meta['rejects_count']);
        self::assertStringNotContainsString($this->root, json_encode($meta));
    }

    public function testRowsCanBeFilteredByActionReasonAndSearchAndPaged(): void
    {
        $id = $this->preview()['id'];

        $skips = $this->json($this->call('GET', "/api/previews/{$id}/rows", ['action' => 'skip']));
        self::assertSame(2, $skips['total']);

        $bad = $this->json($this->call('GET', "/api/previews/{$id}/rows", ['reason' => 'invalid_email']));
        self::assertSame([5], array_column($bad['rows'], 'line'));
        self::assertSame('invalid_email', $bad['rows'][0]['problems'][0]['code']);

        $search = $this->json($this->call('GET', "/api/previews/{$id}/rows", ['q' => 'USER15']));
        self::assertSame([15, 16], array_column($search['rows'], 'line'));

        $paged = $this->json($this->call('GET', "/api/previews/{$id}/rows", ['page' => '2', 'per_page' => '10']));
        self::assertSame([11, 20], [$paged['rows'][0]['line'], $paged['rows'][9]['line']]);
        self::assertSame(36, $paged['total']);
    }

    public function testUnknownFiltersAreRejected(): void
    {
        $id = $this->preview()['id'];
        self::assertSame(400, $this->call('GET', "/api/previews/{$id}/rows", ['action' => 'delete'])->status);
        self::assertSame(400, $this->call('GET', "/api/previews/{$id}/rows", ['reason' => 'nope'])->status);
    }

    public function testRejectsCsvListsInvalidAndConflictingRowsWithTheirOriginalValues(): void
    {
        $id = $this->preview()['id'];
        $r = $this->call('GET', "/api/previews/{$id}/rejects.csv");
        self::assertSame('text/csv; charset=utf-8', $r->headers['Content-Type']);
        self::assertStringContainsString('rejects.csv', $r->headers['Content-Disposition']);

        $lines = array_map('str_getcsv', explode("\n", trim($r->bodyAsString())), array_fill(0, 5, ','), array_fill(0, 5, '"'), array_fill(0, 5, ''));
        self::assertSame(['line', 'action', 'reason', 'problems', 'email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'], $lines[0]);
        self::assertSame(['5', '10', '15', '16'], array_column(array_slice($lines, 1), 0));
        self::assertSame('invalid_email', $lines[1][2]);
        self::assertSame('john@example.com@example.com', $lines[1][4]);
        self::assertSame('role_conflict_in_file', $lines[3][2]);
    }

    public function testApplyUsesTheStoredFileAndMarksThePreviewApplied(): void
    {
        $meta = $this->preview();
        $r = $this->call('POST', "/api/previews/{$meta['id']}/apply");
        self::assertSame(200, $r->status);
        self::assertCount(1, $this->applied);
        self::assertSame(hash_file('sha256', __DIR__ . '/../fixtures/sample.csv'), hash_file('sha256', $this->applied[0]));
        self::assertSame('applied', $this->json($this->call('GET', "/api/previews/{$meta['id']}"))['status']);
    }

    public function testUploadingNeverAppliesAnything(): void
    {
        $this->preview();
        self::assertSame([], $this->applied);
    }

    public function testBusyDatabaseIsReportedAsConflictWithoutDetails(): void
    {
        $id = $this->preview()['id'];
        $this->busy = true;
        $r = $this->call('POST', "/api/previews/{$id}/apply");
        self::assertSame(409, $r->status);
        self::assertSame('import_in_progress', $this->json($r)['error']['code']);
    }

    public function testBadInputsGetCleanErrors(): void
    {
        self::assertSame(400, $this->call('POST', '/api/previews')->status);
        self::assertSame(422, $this->call('POST', '/api/previews', [], TempCsv::write("email,role\n"))->status);
        self::assertSame(404, $this->call('GET', '/api/previews/' . str_repeat('a', 32))->status);
        self::assertSame(404, $this->call('GET', '/api/previews/..%2f..%2fetc/rows')->status);
        self::assertSame(404, $this->call('GET', '/api/nothing')->status);
        self::assertSame(405, $this->call('GET', '/api/previews')->status);
        self::assertSame(200, $this->call('GET', '/api/health')->status);
    }

    public function testFailedUploadLeavesNoPreviewBehind(): void
    {
        $this->call('POST', '/api/previews', [], TempCsv::write("email,role\n"));
        self::assertSame([], glob($this->root . '/previews/*') ?: []);
    }

    public function testExpiredPreviewsArePurged(): void
    {
        $id = $this->preview()['id'];
        touch($this->root . "/previews/{$id}/meta.json", time() - 90000);
        (new PreviewStore($this->root))->purgeExpired();
        self::assertSame(404, $this->call('GET', "/api/previews/{$id}")->status);
    }
}
