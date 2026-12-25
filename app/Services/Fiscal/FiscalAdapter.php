<?php

namespace App\Services\Fiscal;

use App\Models\FiscalDocument;
use App\Models\Invoice;

/** One implementation per country. Invoicing and accounting never see country-specific formats. */
interface FiscalAdapter
{
    public function key(): string;

    public function country(): string;

    public function payload(Invoice $invoice, FiscalDocument $doc): array;

    /** @return array{ok:bool,response:mixed,receipt_number?:?string,sdc_id?:?string,signature?:?string,internal_data?:?string,error?:?string} */
    public function submit(array $payload): array;

    public function ping(): void;
}
