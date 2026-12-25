<?php

namespace App\Services\Fiscal;

use App\Models\FiscalDocument;
use App\Models\Invoice;
use App\Services\DomainException;
use App\Support\Money;
use Illuminate\Support\Facades\Http;

/**
 * Rwanda Revenue Authority: EBM through a Virtual Sales Data Controller (VSDC).
 *
 * The VSDC is a service RRA issues to the taxpayer after registration; `base_url` points at it.
 * Field names follow the VSDC "save sales" interface. RRA must certify the invoicing system before live use,
 * and any difference in the current specification belongs in this file only.
 */
class RwandaVsdcAdapter implements FiscalAdapter
{
    public function __construct(private array $c) {}

    public function key(): string { return 'rra_vsdc'; }
    public function country(): string { return 'RW'; }

    public function payload(Invoice $inv, FiscalDocument $doc): array
    {
        if ($inv->currency !== 'RWF') {
            $conv = fn ($v) => Money::round(Money::mul($v, $inv->rate_to_base), 'RWF');
        } else {
            $conv = fn ($v) => Money::round($v, 'RWF');
        }
        $credit = $inv->type === 'credit_note';
        $abs = fn ($v) => ltrim($conv($v), '-');
        $bands = array_fill_keys(['A', 'B', 'C', 'D'], ['taxbl' => '0', 'tax' => '0']);
        $items = [];
        foreach ($inv->lines as $i => $l) {
            // Band B is standard-rated (18%); lines with no VAT fall in band A (exempt).
            $vat = collect($l['taxes'] ?? [])->first(fn ($t) => in_array($t['fiscal_code'] ?? null, ['A', 'B', 'C', 'D'], true));
            $band = $vat['fiscal_code'] ?? 'A';
            $taxAmt = $vat ? $abs($vat['amount']) : '0';
            $gross = Money::add($abs($l['net']), $taxAmt); // the VAT-inclusive amount; other levies are listed in the remark
            $bands[$band]['taxbl'] = Money::add($bands[$band]['taxbl'], $gross);
            $bands[$band]['tax'] = Money::add($bands[$band]['tax'], $taxAmt);
            $qty = $l['quantity'] ?: '1';
            $items[] = ['itemSeq' => $i + 1, 'itemClsCd' => $this->c['item_class_'.$l['kind']] ?? $this->c['item_class'] ?? '9011150000', 'itemCd' => 'RW3NTXU'.str_pad((string) crc32($l['kind']) % 9999999, 7, '0', STR_PAD_LEFT), 'itemNm' => mb_substr($l['description'], 0, 200), 'bcd' => null,
                'pkgUnitCd' => 'NT', 'pkg' => 1, 'qtyUnitCd' => 'U', 'qty' => (float) $qty, 'prc' => (float) Money::div($gross, $qty, 2), 'splyAmt' => (float) $gross, 'dcRt' => 0, 'dcAmt' => 0, 'isrccCd' => null, 'isrccNm' => null, 'isrcRt' => null, 'isrcAmt' => null,
                'taxTyCd' => $band, 'taxblAmt' => (float) $gross, 'taxAmt' => (float) $taxAmt, 'totAmt' => (float) $gross];
        }
        $sum = fn ($k) => (float) array_reduce($bands, fn ($c, $b) => Money::add($c, $b[$k]), '0');
        $other = collect($inv->taxes)->filter(fn ($t) => ! in_array($t['fiscal_code'] ?? null, ['A', 'B', 'C', 'D'], true));
        $original = $inv->original ? FiscalDocument::where('invoice_id', $inv->original->id)->first() : null;
        if ($credit && $original?->status !== 'accepted') throw new DomainException('The original invoice has not been accepted by RRA.');
        $at = $inv->issued_at->setTimezone('Africa/Kigali');
        $p = [
            'tin' => $this->c['tin'] ?? '', 'bhfId' => $this->c['branch_id'] ?? '00', 'invcNo' => $doc->sequence, 'orgInvcNo' => $original->sequence ?? 0, 'custTin' => $inv->customer_tax_id, 'prcOrdCd' => null, 'custNm' => $inv->customer_name,
            'salesTyCd' => 'N', 'rcptTyCd' => $credit ? 'R' : 'S', 'pmtTyCd' => '01', 'salesSttsCd' => '02', 'cfmDt' => $at->format('YmdHis'), 'salesDt' => $at->format('Ymd'), 'stockRlsDt' => $at->format('YmdHis'),
            'cnclReqDt' => null, 'cnclDt' => null, 'rfdDt' => $credit ? $at->format('YmdHis') : null, 'rfdRsnCd' => $credit ? '06' : null, 'totItemCnt' => count($items),
        ];
        foreach (['A' => 0, 'B' => 18, 'C' => 0, 'D' => 0] as $b => $rate) $p += ["taxblAmt$b" => (float) $bands[$b]['taxbl'], "taxRt$b" => $rate, "taxAmt$b" => (float) $bands[$b]['tax']];
        return $p + [
            'totTaxblAmt' => $sum('taxbl'), 'totTaxAmt' => $sum('tax'), 'totAmt' => $sum('taxbl'), 'prchrAcptcYn' => 'N',
            'remark' => $other->isEmpty() ? $inv->number : $inv->number.' | '.$other->map(fn ($t) => $t['name'].' RWF '.$abs($t['amount']))->implode(', '),
            'regrId' => 'system', 'regrNm' => 'system', 'modrId' => 'system', 'modrNm' => 'system',
            'receipt' => ['custTin' => $inv->customer_tax_id, 'custMblNo' => null, 'rptNo' => 1, 'trdeNm' => mb_substr($inv->property->name, 0, 20), 'adrs' => mb_substr((string) $inv->property->address, 0, 200), 'topMsg' => null, 'btmMsg' => null, 'prchrAcptcYn' => 'N'],
            'itemList' => $items,
        ];
    }

    public function submit(array $payload): array
    {
        $r = Http::timeout(30)->acceptJson()->post(rtrim($this->c['base_url'] ?? '', '/').'/trnsSales/saveSales', $payload);
        $j = $r->json();
        $d = $j['data'] ?? [];
        $ok = $r->successful() && ($j['resultCd'] ?? null) === '000' && ! empty($d['rcptSign']);
        return ['ok' => $ok, 'response' => $j ?? $r->body(), 'receipt_number' => isset($d['rcptNo']) ? $d['rcptNo'].'/'.($d['totRcptNo'] ?? $d['rcptNo']).' NS' : null, 'sdc_id' => $d['sdcId'] ?? null, 'signature' => $d['rcptSign'] ?? null, 'internal_data' => $d['intrlData'] ?? null,
            'error' => $ok ? null : trim(($j['resultCd'] ?? $r->status()).' '.($j['resultMsg'] ?? 'No receipt signature returned'))];
    }

    public function ping(): void
    {
        $r = Http::timeout(15)->acceptJson()->post(rtrim($this->c['base_url'] ?? '', '/').'/initializer/selectInitInfo', ['tin' => $this->c['tin'] ?? '', 'bhfId' => $this->c['branch_id'] ?? '00', 'dvcSrlNo' => $this->c['device_serial'] ?? ''])->throw()->json();
        if (! in_array($r['resultCd'] ?? '', ['000', '902'], true)) throw new DomainException('VSDC answered '.($r['resultCd'] ?? '?').': '.($r['resultMsg'] ?? 'unknown'));
    }
}
