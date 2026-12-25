<?php

namespace App\Services;

use App\Models\ExportJob;
use App\Support\Money;
use App\Support\Tenancy;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\CSV\Writer as Csv;
use OpenSpout\Writer\XLSX\Writer as Xlsx;

class ExportService
{
    public function write(ExportJob $j): void
    {
        $r = app(ReportService::class)->run($j->report, $j->params ?? []);
        $path = TenantFiles::root()."/exports/{$j->id}-{$j->report}.{$j->format}";
        Storage::makeDirectory(dirname($path));
        $j->format === 'pdf' ? Storage::put($path, self::pdf('pdf.report', ['r' => $r], 'landscape')) : $this->sheet($r, Storage::path($path), $j->format);
        $j->update(['status' => 'ready', 'path' => $path]);
    }

    private function sheet(array $r, string $file, string $format): void
    {
        $w = $format === 'csv' ? new Csv : new Xlsx;
        $w->openToFile($file);
        $w->addRow(Row::fromValues(array_values(array_map(fn ($c) => $c[0], $r['columns']))));
        // Excel shows 1,250,000 but keeps a real number, so sums still work. CSV stays plain for importing elsewhere.
        $money = array_filter(array_values($r['columns']), fn ($c) => $c[1] === 'money');
        $styles = $format === 'xlsx' ? array_map(fn () => (new Style)->setFormat(isset($r['columns']['currency']) || Money::decimals($r['currency']) ? '#,##0.00' : '#,##0'), $money) : [];
        foreach ($r['rows'] as $row) {
            $w->addRow(Row::fromValuesWithStyles(array_map(function ($k, $c) use ($row, $r) {
                $v = $row[$k] ?? null;
                if ($v === null) return '';
                return match ($c[1]) { 'money' => (float) Money::round($v, $row['currency'] ?? $r['currency']), 'int' => (int) $v, 'pct' => (float) $v, default => self::safe((string) $v) };
            }, array_keys($r['columns']), $r['columns']), null, $styles));
        }
        $w->close();
    }

    /** A guest named "=cmd()" must not run as a formula in someone's spreadsheet. */
    public static function safe(string $v): string { return preg_match('/^[=+\-@\t\r]/', $v) ? "'$v" : $v; }

    public static function pdf(string $view, array $data, string $orientation = 'portrait'): string
    {
        $t = Tenancy::current()->tenant();
        $prop = ($data['i'] ?? $data['p'] ?? $data['e'] ?? null)?->property; // a guest house with its own logo uses it on its documents
        $d = new Dompdf(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'defaultFont' => 'DejaVu Sans']);
        $d->loadHtml(view($view, $data + ['tenant' => $t, 'logo' => TenantFiles::dataUri($prop?->logo_path) ?? TenantFiles::dataUri($t->logo_path)])->render());
        $d->setPaper('A4', $orientation);
        $d->render();
        return $d->output();
    }
}
