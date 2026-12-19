<?php

namespace App\Services\Books;

use App\Models\Setting;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

/**
 * Reads an AfriGig utility-account statement (CSV or Excel), checks that
 * every balance follows from the one before, and stores each line once by
 * receipt number. Uploading the same file twice adds nothing.
 */
class PaybillImporter
{
    private const COLUMNS = [
        'receipt' => ['receipt no', 'receipt'],
        'completed' => ['completion time', 'completed'],
        'details' => ['details'],
        'status' => ['transaction status', 'status'],
        'paid_in' => ['paid in'],
        'withdrawn' => ['withdrawn'],
        'balance' => ['balance'],
        'reason' => ['reason type'],
        'party' => ['other party info', 'other party'],
        'linked' => ['linked transaction id'],
        'account' => ['a/c no', 'account no', 'a/c'],
    ];

    public const DEFAULT_LOAN_RULES = [
        ['party' => 'langat', 'lender' => 'Derrick Langat'],
        ['party' => 'wenwa', 'account' => 'water', 'min' => 10000, 'lender' => 'Diana (paid by Abonyo Wenwa)'],
    ];

    public function import(UploadedFile $file, ?string $userId = null): array
    {
        $rows = $this->read($file);

        return $this->store($rows, $file->getClientOriginalName(), $userId);
    }

    /** @return list<array<string,mixed>> */
    public function read(UploadedFile $file): array
    {
        $ext = strtolower($file->getClientOriginalExtension());
        if ($ext === 'pdf') {
            throw new InvalidArgumentException('PDF statements are not read yet. On the AfriGig portal choose Export → CSV or Excel and upload that file.');
        }
        $table = $ext === 'csv' || $ext === 'txt'
            ? $this->csvTable($file->getRealPath())
            : IOFactory::load($file->getRealPath())->getActiveSheet()->toArray(null, true, false, false);

        return $this->parseTable($table);
    }

    private function csvTable(string $path): array
    {
        $out = [];
        $handle = fopen($path, 'r');
        while (($row = fgetcsv($handle, 0, ',', '"', '\\')) !== false) {
            if (isset($row[0])) {
                $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $row[0]);
            }
            $out[] = $row;
        }
        fclose($handle);

        return $out;
    }

    /** @return list<array<string,mixed>> */
    public function parseTable(array $table): array
    {
        $map = null;
        $rows = [];
        foreach ($table as $raw) {
            $cells = array_map(fn ($c) => is_string($c) ? trim($c) : $c, $raw);
            if ($map === null) {
                $map = $this->headerMap($cells);
                continue;
            }
            $receipt = strtoupper(trim((string) ($cells[$map['receipt']] ?? '')));
            if ($receipt === '' || ! preg_match('/^[A-Z0-9]{8,14}$/', $receipt)) {
                continue;
            }
            $in = $this->money($cells[$map['paid_in']] ?? null);
            $out = abs($this->money($cells[$map['withdrawn']] ?? null));
            $party = (string) ($cells[$map['party']] ?? '');
            $rows[] = [
                'receipt' => $receipt,
                'completed_at' => $this->date($cells[$map['completed']] ?? null),
                'details' => Str::limit((string) ($cells[$map['details']] ?? ''), 297),
                'status' => (string) ($cells[$map['status']] ?? 'Completed'),
                'paid_in' => $in,
                'withdrawn' => $out,
                'balance' => $this->money($cells[$map['balance']] ?? null),
                'reason_type' => (string) ($cells[$map['reason']] ?? ''),
                'other_party' => Str::limit($party, 197),
                'payer_name' => Str::limit(trim(Str::after($party, ' - ')) ?: $party, 147),
                'account_text' => Str::limit(trim((string) ($cells[$map['account']] ?? '')), 117),
                'linked_txn' => (string) ($cells[$map['linked']] ?? '') ?: null,
            ];
        }
        if ($map === null || ! $rows) {
            throw new InvalidArgumentException('No statement lines found. The file needs the AfriGig columns Receipt No., Completion Time, Paid In, Withdrawn and Balance.');
        }
        // AfriGig lists newest first; lines sharing a second keep their file order.
        if ($rows[0]['completed_at'] > $rows[count($rows) - 1]['completed_at']) {
            $rows = array_reverse($rows);
        }
        usort($rows, fn ($a, $b) => $a['completed_at'] <=> $b['completed_at']);

        return $rows;
    }

    private function headerMap(array $cells): ?array
    {
        $lower = array_map(fn ($c) => strtolower(rtrim(trim((string) $c), '.')), $cells);
        if (! in_array('receipt no', $lower, true) && ! in_array('receipt', $lower, true)) {
            return null;
        }
        $map = [];
        foreach (self::COLUMNS as $key => $names) {
            foreach ($names as $name) {
                $index = array_search($name, $lower, true);
                if ($index !== false) {
                    $map[$key] = $index;
                    break;
                }
            }
        }
        foreach (['receipt', 'completed', 'paid_in', 'withdrawn', 'balance'] as $required) {
            if (! isset($map[$required])) {
                throw new InvalidArgumentException("The statement is missing the column for {$required}.");
            }
        }

        return $map + ['details' => -1, 'status' => -1, 'reason' => -1, 'party' => -1, 'linked' => -1, 'account' => -1];
    }

    private function money(mixed $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }
        if (is_numeric($value)) {
            return round((float) $value, 2);
        }

        return round((float) preg_replace('/[^0-9.\-]/', '', (string) $value), 2);
    }

    private function date(mixed $value): string
    {
        if (is_numeric($value)) {
            return Carbon::instance(ExcelDate::excelToDateTimeObject((float) $value))->format('Y-m-d H:i:s');
        }
        $text = trim((string) $value);
        foreach (['d-m-Y H:i:s', 'd/m/Y H:i:s', 'Y-m-d H:i:s', 'd-m-Y H:i', 'd/m/Y H:i'] as $format) {
            try {
                $date = Carbon::createFromFormat($format, $text);
                if ($date !== false) {
                    return $date->format('Y-m-d H:i:s');
                }
            } catch (\Throwable) {
            }
        }

        return Carbon::parse($text)->format('Y-m-d H:i:s');
    }

    public static function loanRules(): array
    {
        $settings = Setting::allAsMap()['books_v47'] ?? [];

        return $settings['loan_rules'] ?? self::DEFAULT_LOAN_RULES;
    }

    public static function kindFor(array $row): string
    {
        if (strcasecmp((string) $row['status'], 'Completed') !== 0) {
            return 'failed';
        }
        if ((float) $row['withdrawn'] > 0) {
            return 'withdrawal';
        }
        $party = strtolower((string) $row['other_party']);
        $account = strtolower((string) $row['account_text']);
        foreach (self::loanRules() as $rule) {
            if (! str_contains($party, strtolower($rule['party']))) {
                continue;
            }
            if (isset($rule['account']) && ! str_contains($account, strtolower($rule['account']))) {
                continue;
            }
            if (isset($rule['min']) && (float) $row['paid_in'] < (float) $rule['min']) {
                continue;
            }

            return 'loan';
        }

        return 'customer';
    }

    /** @param list<array<string,mixed>> $rows */
    public function store(array $rows, string $fileName, ?string $userId): array
    {
        $breaks = [];
        for ($i = 1; $i < count($rows); $i++) {
            $expected = round($rows[$i - 1]['balance'] + $rows[$i]['paid_in'] - $rows[$i]['withdrawn'], 2);
            if (abs($expected - $rows[$i]['balance']) > 0.009) {
                $breaks[] = ['receipt' => $rows[$i]['receipt'], 'expected' => $expected, 'statement' => $rows[$i]['balance']];
            }
        }
        $first = $rows[0];
        $last = $rows[count($rows) - 1];
        $opening = round($first['balance'] - $first['paid_in'] + $first['withdrawn'], 2);

        $existing = DB::table('paybill_lines')->whereIn('receipt', array_column($rows, 'receipt'))->pluck('receipt')->flip();
        $importId = (string) Str::uuid();
        $now = now();
        $new = [];
        foreach ($rows as $row) {
            if (isset($existing[$row['receipt']])) {
                continue;
            }
            $new[] = $row + [
                'id' => (string) Str::uuid(),
                'import_id' => $importId,
                'kind' => self::kindFor($row),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::transaction(function () use ($importId, $fileName, $rows, $new, $breaks, $opening, $first, $last, $userId, $now) {
            DB::table('paybill_imports')->insert([
                'id' => $importId,
                'file_name' => Str::limit($fileName, 250),
                'rows_total' => count($rows),
                'rows_new' => count($new),
                'rows_skipped' => count($rows) - count($new),
                'balance_breaks' => count($breaks),
                'opening_balance' => $opening,
                'closing_balance' => $last['balance'],
                'first_at' => $first['completed_at'],
                'last_at' => $last['completed_at'],
                'uploaded_by' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            foreach (array_chunk($new, 200) as $chunk) {
                DB::table('paybill_lines')->insert($chunk);
            }
        });

        return [
            'import_id' => $importId,
            'rows' => count($rows),
            'new' => count($new),
            'already_imported' => count($rows) - count($new),
            'opening' => $opening,
            'closing' => $last['balance'],
            'first_at' => $first['completed_at'],
            'last_at' => $last['completed_at'],
            'paid_in' => round(array_sum(array_column($rows, 'paid_in')), 2),
            'withdrawn' => round(array_sum(array_column($rows, 'withdrawn')), 2),
            'balance_breaks' => $breaks,
        ];
    }
}
