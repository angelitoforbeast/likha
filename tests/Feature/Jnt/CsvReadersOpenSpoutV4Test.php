<?php

namespace Tests\Feature\Jnt;

use App\Jobs\ProcessJntUpload;
use App\Jobs\ProcessJntUploadV2;
use App\Jobs\ProcessPancakeConversationsUpload;
use App\Jobs\ProcessPaymentActivityUpload;
use App\Models\UploadLog;
use App\Models\UploadLogV2;
use Tests\TestCase;

/**
 * Spec 374 (review): the installed OpenSpout v4 has no setFieldDelimiter() & co. on the CSV reader; it takes an
 * Options object. Every upload job that reads a CSV builds its reader that way. No database: the jobs' own CSV paths
 * are driven through reflection, as far as the reader goes.
 */
class CsvReadersOpenSpoutV4Test extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $f) @unlink($f);
        parent::tearDown();
    }

    /** A CSV file as the couriers and Pancake export it: CRLF lines, a quoted field with a comma and a quote. */
    private function csv(array $rows): string
    {
        $f = tempnam(sys_get_temp_dir(), 'csv374') . '.csv';
        $h = fopen($f, 'wb');
        foreach ($rows as $r) fputcsv($h, $r, ',', '"', '', "\r\n");
        fclose($h);
        $this->files[] = $f;

        return $f;
    }

    private static function invoke(object $o, string $method, ...$args): mixed
    {
        return (new \ReflectionMethod($o, $method))->invoke($o, ...$args);
    }

    private static function setProp(object $o, string $prop, mixed $value): void
    {
        (new \ReflectionProperty($o, $prop))->setValue($o, $value);
    }

    /** @return list<list<string>> every row the reader gives */
    private static function rows(object $reader, string $path): array
    {
        $reader->open($path);
        $out = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) $out[] = array_map('strval', $row->toArray());
        }
        $reader->close();

        return $out;
    }

    public function test_374_jnt_v2_a_small_csv_goes_through_process_single_file(): void
    {
        $path = $this->csv([
            ['Waybill Number', 'Status', 'Signing Time', 'Receiver', 'Item Name', 'COD'],
            ['JT0001', 'Delivered', '2026-11-20 10:00:00', 'Dela Cruz, Juan', 'Cream "299"', '299'],
            ['JT0002', 'In Transit', '', 'Ana', 'Soap', '150'],
        ]);
        $job = new ProcessJntUploadV2(374);
        $out = tempnam(sys_get_temp_dir(), 'jntv2out');
        $this->files[] = $out;
        self::setProp($job, 'csvPath', $out);
        self::setProp($job, 'cachedBulkRunId', 9);
        self::invoke($job, 'openCsv');
        // The log row is only saved for progress; no database here.
        $log = new class extends UploadLogV2 {
            public function save(array $options = []): bool { return true; }
        };

        self::invoke($job, 'processSingleFile', $path, 'csv', $log);
        self::invoke($job, 'closeCsv');

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($out))));
        $this->assertCount(3, $lines, 'the header line and the two waybills');
        $this->assertStringContainsString('"JT0001","Dela Cruz, Juan"', $lines[1], 'a quoted comma stays in its field');
        $this->assertStringContainsString('"Cream ""299"""', $lines[1]);
        $this->assertStringContainsString('"JT0002"', $lines[2]);
        $this->assertSame(2, $log->processed_rows);
    }

    public function test_374_jnt_v1_the_csv_reader_reads_the_header(): void
    {
        $path = $this->csv([['Not', 'A', 'Waybill file'], ['1', '2', '3']]);
        $job = new ProcessJntUpload(374);

        // The reader opens and reads the header; the wrong columns are refused as before.
        $this->expectExceptionObject(new \RuntimeException('Wrong File Uploaded'));
        self::invoke($job, 'processSingleFile', $path, 'csv', new UploadLog());
    }

    public function test_374_pancake_conversations_the_csv_reader_reads_quoted_fields(): void
    {
        $path = $this->csv([['Page', 'Customer'], ['Page P1', 'Dela Cruz, "Jun"']]);

        $reader = self::invoke(new ProcessPancakeConversationsUpload('x.csv'), 'createReader', 'csv');

        $this->assertSame([['Page', 'Customer'], ['Page P1', 'Dela Cruz, "Jun"']], self::rows($reader, $path));
    }

    public function test_374_payment_activity_the_csv_reader_is_built_with_options(): void
    {
        $path = $this->csv([['Date', 'Amount'], ['2026-11-20', '1,234.50']]);
        $job = (new \ReflectionClass(ProcessPaymentActivityUpload::class))->newInstanceWithoutConstructor();

        $reader = self::invoke($job, 'createReader', 'csv');

        $this->assertSame([['Date', 'Amount'], ['2026-11-20', '1,234.50']], self::rows($reader, $path));
        $options = (new \ReflectionProperty($reader, 'options'))->getValue($reader);
        $this->assertSame([',', '"', 'UTF-8'], [$options->FIELD_DELIMITER, $options->FIELD_ENCLOSURE, $options->ENCODING]);
    }
}
