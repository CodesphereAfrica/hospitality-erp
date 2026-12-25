<?php

namespace App\Services\Messaging;

use App\Models\Integration;
use App\Models\MessageLog;
use App\Services\DomainException;
use App\Support\Tenancy;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;

class MessageSender
{
    /** Returns the provider's reference. Throws when the message was not accepted. */
    public function send(MessageLog $m): ?string
    {
        return match ($m->channel) {
            'email' => $this->email($m),
            'sms' => $this->sms($m, $this->need('africastalking')),
            'whatsapp' => $this->whatsapp($m, $this->need('whatsapp_cloud')),
        };
    }

    private function need(string $p): array
    {
        return Integration::where(['provider' => $p, 'is_active' => true])->first()?->credentials ?? throw new DomainException('This channel is not connected. Set it up under Integrations.');
    }

    private function email(MessageLog $m): ?string
    {
        $t = Tenancy::current()->tenant();
        $c = Integration::where(['provider' => 'smtp', 'is_active' => true])->first()?->credentials;
        $mailer = $c ? $this->mailer($c) : Mail::mailer();
        $from = [$c['from_address'] ?? config('mail.from.address'), $c['from_name'] ?? $t->display_name];
        $mailer->html(view('mail.message', ['body' => $m->body, 'tenant' => $t])->render(), function ($x) use ($m, $from, $t) {
            $x->to($m->recipient)->from(...$from)->subject($m->subject ?: $t->display_name);
            if ($t->email) $x->replyTo($t->email);
        });
        return null;
    }

    private function mailer(array $c)
    {
        return Mail::build(['transport' => 'smtp', 'host' => $c['host'], 'port' => (int) $c['port'], 'username' => $c['username'] ?: null, 'password' => $c['password'] ?? null, 'timeout' => 20]);
    }

    private function sms(MessageLog $m, array $c): ?string
    {
        $host = $c['username'] === 'sandbox' ? 'https://api.sandbox.africastalking.com' : 'https://api.africastalking.com';
        $r = Http::timeout(20)->asForm()->acceptJson()->withHeaders(['apiKey' => $c['api_key']])->post("$host/version1/messaging", array_filter(['username' => $c['username'], 'to' => $m->recipient, 'message' => $m->body, 'from' => $c['sender'] ?? null]))->throw();
        $x = $r->json('SMSMessageData.Recipients.0');
        if (($x['status'] ?? '') !== 'Success') throw new DomainException('SMS rejected: '.($x['status'] ?? $r->json('SMSMessageData.Message') ?? 'unknown'));
        return $x['messageId'] ?? null;
    }

    private function whatsapp(MessageLog $m, array $c): ?string
    {
        // Businesses may only open a conversation with an approved template, so automated messages use one.
        $body = empty($c['template']) ? ['type' => 'text', 'text' => ['body' => $m->body]]
            : ['type' => 'template', 'template' => ['name' => $c['template'], 'language' => ['code' => $c['template_language'] ?: 'en'], 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => preg_replace('/\s+/', ' ', $m->body)]]]]]];
        return Http::timeout(20)->withToken($c['access_token'])->post("https://graph.facebook.com/v23.0/{$c['phone_number_id']}/messages", ['messaging_product' => 'whatsapp', 'to' => preg_replace('/\D/', '', $m->recipient)] + $body)->throw()->json('messages.0.id');
    }

    public function ping(Integration $i): void
    {
        $c = $i->credentials;
        match ($i->provider) {
            'smtp' => $this->mailer($c)->getSymfonyTransport()->start(),
            'africastalking' => Http::timeout(20)->acceptJson()->withHeaders(['apiKey' => $c['api_key']])->get(($c['username'] === 'sandbox' ? 'https://api.sandbox.africastalking.com' : 'https://api.africastalking.com').'/version1/user', ['username' => $c['username']])->throw(),
            'whatsapp_cloud' => Http::timeout(20)->withToken($c['access_token'])->get("https://graph.facebook.com/v23.0/{$c['phone_number_id']}")->throw(),
        };
    }
}
