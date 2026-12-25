<?php

namespace App\Jobs;

use App\Models\FiscalDocument;
use App\Models\IntegrationLog;
use App\Services\Fiscal\FiscalAdapters;
use Illuminate\Support\Facades\DB;

class SubmitFiscalDocument extends TenantJob
{
    public int $tries = 1; // retries are scheduled in the database, so they survive a lost queue

    public function __construct(int $tenantId, public int $documentId) { parent::__construct($tenantId); }

    protected function process(): void
    {
        $adapter = app(FiscalAdapters::class)->active();
        // Claim the document first: two workers can never send the same invoice.
        $doc = DB::transaction(function () {
            $d = FiscalDocument::lockForUpdate()->findOrFail($this->documentId);
            if ($d->status === 'accepted' || ($d->status === 'sending' && $d->updated_at->gt(now()->subMinutes(5)))) return null;
            $d->update(['status' => 'sending', 'attempts' => $d->attempts + 1]);
            return $d;
        });
        if (! $doc) return;
        try {
            if (! $adapter) throw new \RuntimeException('The fiscal integration is switched off.');
            // The first payload is kept and resent unchanged with the same invoice number, so a retry cannot create a second fiscal invoice.
            $payload = $doc->request ?? $adapter->payload($doc->invoice, $doc);
            $doc->update(['request' => $payload]);
            $payload = $doc->refresh()->request; // send exactly what is stored
            $res = $adapter->submit($payload);
        } catch (\Throwable $e) {
            $res = ['ok' => false, 'response' => null, 'error' => $e->getMessage()];
        }
        $wait = [1, 5, 15, 60, 240][$doc->attempts - 1] ?? 720;
        $doc->update($res['ok']
            ? ['status' => 'accepted', 'response' => $res['response'], 'receipt_number' => $res['receipt_number'], 'sdc_id' => $res['sdc_id'], 'signature' => $res['signature'], 'internal_data' => $res['internal_data'], 'error' => null, 'accepted_at' => now(), 'next_attempt_at' => null]
            : ['status' => 'failed', 'response' => $res['response'], 'error' => mb_substr($res['error'], 0, 1000), 'next_attempt_at' => now()->addMinutes($wait)]);
        $doc->invoice->update(['fiscal_status' => $res['ok'] ? 'accepted' : 'failed']);
        IntegrationLog::create(['provider' => $doc->adapter, 'action' => "submit {$doc->invoice->number}", 'ok' => $res['ok'], 'summary' => $res['ok'] ? $res['receipt_number'] : $res['error']]);
    }
}
