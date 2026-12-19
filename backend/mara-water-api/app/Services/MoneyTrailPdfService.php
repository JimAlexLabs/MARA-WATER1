<?php

namespace App\Services;

use App\Support\DisplayDate;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

/**
 * PDF packs for Planning / Finance: paybill movements, cash expenses,
 * and the full money trail — same date window as TransactionLogExportService.
 */
class MoneyTrailPdfService
{
    public function __construct(private readonly TransactionLogExportService $logs)
    {
    }

    /** @return array{date_from:string,date_to:string,rows:list<array<string,mixed>>,counts:array<string,int>,total_rows:int,statement_as_of?:string,as_of?:string} */
    private function pack(?string $from, ?string $to): array
    {
        return $this->logs->collect($from, $to);
    }

    public function paybillPdf(?string $from = null, ?string $to = null): Response
    {
        $pack = $this->pack($from, $to);
        $rows = array_values(array_filter(
            $pack['rows'],
            fn ($r) => ($r['source'] ?? '') === 'Paybill statement'
        ));
        $in = round(array_sum(array_column($rows, 'money_in')), 2);
        $out = round(array_sum(array_column($rows, 'money_out')), 2);

        return $this->render(
            'Paybill statement — all paid in & withdrawals',
            $pack,
            $rows,
            [
                'Paid in (total)' => $in,
                'Withdrawn (total)' => $out,
                'Net (in − out)' => round($in - $out, 2),
                'Lines' => count($rows),
            ],
            sprintf('mara-paybill-%s-to-%s.pdf', $pack['date_from'], $pack['date_to'])
        );
    }

    public function expensesPdf(?string $from = null, ?string $to = null): Response
    {
        $pack = $this->pack($from, $to);
        $want = ['Petty cash', 'Fuel log', 'Planning ledger', 'Stock arrival', 'Supply order'];
        $rows = array_values(array_filter(
            $pack['rows'],
            fn ($r) => in_array($r['source'] ?? '', $want, true) && (float) ($r['money_out'] ?? 0) > 0
        ));
        $bySource = [];
        foreach ($rows as $r) {
            $bySource[$r['source']] = ($bySource[$r['source']] ?? 0) + (float) $r['money_out'];
        }
        $total = round(array_sum(array_column($rows, 'money_out')), 2);
        $totals = ['Total money out' => $total, 'Lines' => count($rows)];
        foreach ($bySource as $src => $amt) {
            $totals[$src] = round($amt, 2);
        }

        return $this->render(
            'Expenses & money paid / used',
            $pack,
            $rows,
            $totals,
            sprintf('mara-expenses-%s-to-%s.pdf', $pack['date_from'], $pack['date_to'])
        );
    }

    public function fullPdf(?string $from = null, ?string $to = null): Response
    {
        $pack = $this->pack($from, $to);
        $rows = $pack['rows'];
        $in = round(array_sum(array_column($rows, 'money_in')), 2);
        $out = round(array_sum(array_column($rows, 'money_out')), 2);
        $totals = [
            'Money in' => $in,
            'Money out' => $out,
            'Net' => round($in - $out, 2),
            'Lines' => count($rows),
        ];
        foreach ($pack['counts'] as $src => $n) {
            $totals[$src.' (lines)'] = $n;
        }

        return $this->render(
            'Full money trail — paybill, expenses, purchases, sales, production',
            $pack,
            $rows,
            $totals,
            sprintf('mara-money-trail-%s-to-%s.pdf', $pack['date_from'], $pack['date_to'])
        );
    }

    /**
     * @param array<string,mixed> $pack
     * @param list<array<string,mixed>> $rows
     * @param array<string,float|int> $totals
     */
    private function render(string $title, array $pack, array $rows, array $totals, string $filename): Response
    {
        $html = $this->html($title, $pack, $rows, $totals);
        $pdf = Pdf::loadHTML($html)->setPaper('a4', 'landscape');

        return $pdf->download($filename);
    }

    /**
     * @param array<string,mixed> $pack
     * @param list<array<string,mixed>> $rows
     * @param array<string,float|int> $totals
     */
    private function html(string $title, array $pack, array $rows, array $totals): string
    {
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $kes = fn ($n) => number_format((float) $n, 2);

        $totalBlocks = '';
        foreach ($totals as $label => $value) {
            $display = is_int($value) ? (string) $value : $kes($value);
            $totalBlocks .= '<div class="stat"><div class="lbl">'.$e($label).'</div><div class="val">'.$e($display).'</div></div>';
        }

        $body = '';
        foreach ($rows as $r) {
            $body .= '<tr>'
                .'<td>'.$e(DisplayDate::day($r['date'] ?? '')).'</td>'
                .'<td>'.$e($r['time'] ?? '').'</td>'
                .'<td>'.$e($r['source'] ?? '').'</td>'
                .'<td>'.$e($r['kind'] ?? '').'</td>'
                .'<td class="desc">'.$e($r['description'] ?? '').'</td>'
                .'<td class="num">'.(((float) ($r['money_in'] ?? 0) > 0) ? $kes($r['money_in']) : '').'</td>'
                .'<td class="num">'.(((float) ($r['money_out'] ?? 0) > 0) ? $kes($r['money_out']) : '').'</td>'
                .'<td>'.$e($r['reference'] ?? '').'</td>'
                .'<td>'.$e($r['party'] ?? '').'</td>'
                .'</tr>';
        }
        if ($body === '') {
            $body = '<tr><td colspan="9">No lines in this period.</td></tr>';
        }

        $from = $e(DisplayDate::day($pack['date_from']));
        $to = $e(DisplayDate::day($pack['date_to']));
        $asOf = $e($pack['as_of'] ?? now('Africa/Nairobi')->toDateTimeString());
        $stmt = $e($pack['statement_as_of'] ?? UtilityAccountStatement::AS_OF);

        return <<<HTML
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
  body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #111; }
  h1 { font-size: 16px; margin: 0 0 4px; }
  .sub { color: #444; margin-bottom: 10px; }
  .stats { display: table; width: 100%; margin-bottom: 12px; }
  .stat { display: table-cell; padding: 6px 8px; border: 1px solid #ccc; }
  .lbl { font-size: 8px; color: #555; text-transform: uppercase; }
  .val { font-size: 12px; font-weight: bold; margin-top: 2px; }
  table { width: 100%; border-collapse: collapse; }
  th { background: #1e3a5f; color: #fff; text-align: left; padding: 5px 4px; font-size: 8px; }
  td { border-bottom: 1px solid #ddd; padding: 3px 4px; vertical-align: top; }
  td.num { text-align: right; white-space: nowrap; }
  td.desc { max-width: 220px; }
  tr:nth-child(even) td { background: #f7f9fc; }
  .foot { margin-top: 10px; font-size: 8px; color: #666; }
</style>
</head>
<body>
  <h1>{$e($title)}</h1>
  <div class="sub">Homa Springs Limited / Mara Water · AfriGig Paybill 4321343 · Period {$from} to {$to}</div>
  <div class="stats">{$totalBlocks}</div>
  <table>
    <thead>
      <tr>
        <th>Date</th><th>Time</th><th>Source</th><th>Kind</th><th>Description</th>
        <th>In KES</th><th>Out KES</th><th>Reference</th><th>Party</th>
      </tr>
    </thead>
    <tbody>{$body}</tbody>
  </table>
  <div class="foot">Exported {$asOf} Africa/Nairobi · Paybill statement as of {$stmt} · Generated from live MARA WATER books</div>
</body>
</html>
HTML;
    }
}
