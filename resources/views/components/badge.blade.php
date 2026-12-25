@props(['s'])
@php
    $c = match (true) {
        in_array($s, ['ready', 'confirmed', 'checked_in', 'paid', 'approved', 'accepted', 'active', 'sent', 'completed', 'connected', 'closed', 'received', 'succeeded', 'served', 'done', 'ok', 'trial', 'vip', 'in_house', 'present', 'returned', 'success']) => 'bg-okbg text-ok',
        in_array($s, ['cancelled', 'no_show', 'failed', 'maintenance', 'critical', 'rejected', 'suspended', 'expired', 'urgent', 'absent', 'complaint', 'blocked', 'review']) => 'bg-badbg text-bad',
        in_array($s, ['dirty', 'hold', 'tentative', 'pending', 'past_due', 'high', 'checkout', 'requested', 'unpaid', 'partial', 'not_configured', 'waitlist', 'new', 'open', 'draft', 'skipped']) => 'bg-warnbg text-warn',
        in_array($s, ['occupied', 'cleaning', 'inspection', 'in_progress', 'assigned', 'preparing', 'queued', 'sending', 'room', 'city_ledger', 'answered', 'resolved', 'untested']) => 'bg-infobg text-info',
        default => 'bg-sunk text-muted',
    };
@endphp
<span {{ $attributes->class(['badge', $c]) }}>{{ __(ucfirst(str_replace('_', ' ', (string) $s))) }}</span>
