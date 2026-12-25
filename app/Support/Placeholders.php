<?php

namespace App\Support;

/** Example text for form fields, in one place so every form gives the same hint. */
class Placeholders
{
    private const MAP = [
        'email' => 'name@example.com', 'phone' => '+250 788 123 456', 'whatsapp' => '+250 788 123 456', 'payer' => '+250 788 123 456', 'website' => 'https://www.example.com',
        'name' => 'Enter a name', 'first_name' => 'e.g. Aline', 'last_name' => 'e.g. Uwase', 'contact_name' => 'e.g. Aline Uwase', 'organization' => 'e.g. Lakeside Guest House', 'trading_name' => 'e.g. Lakeside',
        'address' => 'Street and number', 'city' => 'e.g. Kigali', 'region' => 'e.g. Western Province', 'tax_id' => 'e.g. 123456789', 'registration_number' => 'Company registration number',
        'code' => 'e.g. ABC', 'number' => 'e.g. 101', 'floor' => 'e.g. 1', 'reason' => 'Write a short reason', 'note' => 'Optional note', 'description' => 'Write a short description', 'comments' => 'Write your comments', 'body' => 'Write your message',
        'subject' => 'Short subject', 'special_requests' => 'e.g. Late arrival, quiet room', 'group_name' => 'e.g. Wedding party', 'promo_code' => 'e.g. SUMMER10', 'promo' => 'Optional', 'external_ref' => 'Transaction or slip number',
        'id_number' => 'Passport or ID number', 'national_id' => '16-digit ID number', 'social_security_number' => 'RSSB number', 'bank_name' => 'e.g. Bank of Kigali', 'bank_account_number' => 'Account number', 'position' => 'e.g. Receptionist',
        'amenities' => 'e.g. Wi-Fi, Breakfast, Balcony', 'memo' => 'What is this entry for?', 'resolution' => 'Describe the repair', 'response' => 'Describe what was done', 'title' => 'e.g. Shower does not drain', 'department' => 'e.g. Housekeeping',
        'location' => 'e.g. Laundry room', 'storage_location' => 'e.g. Reception safe', 'category' => 'e.g. Mains', 'unit' => 'e.g. kg, bottle, piece', 'sku' => 'e.g. SOAP-01', 'serial_number' => 'Number on the label', 'preferences' => 'e.g. High floor, no feather pillows',
        'notes' => 'Only staff can see this', 'policies' => 'House rules, breakfast times, cancellation terms', 'local_info' => 'Places to visit and how to get there', 'emergency_contacts' => 'Reception, police, ambulance', 'wifi_name' => 'Network name', 'wifi_password' => 'Network password',
        'slug' => 'Made from the name if left empty', 'modifiers' => 'Extra cheese=1000, No onions=0', 'source' => 'e.g. Central bank', 'period' => '2026-12', 'rate' => 'e.g. 1450', 'document_footer' => 'e.g. Thank you for staying with us', 'invoice_terms' => 'Payment terms and bank details',
        'pin' => '6 digits', 'staff_note' => 'e.g. On the way', 'details' => 'Anything else that helps',
    ];

    public static function for(string $name, string $type): string
    {
        $k = preg_match('/\[(\w+)\]$/', $name, $m) ? $m[1] : $name;
        if ($type === 'password') return ['password_confirmation' => 'Type it again', 'password' => 'Enter your password', 'current' => 'Your current password'][$k] ?? '';
        if (in_array($type, ['date', 'time', 'file', 'color', 'month', 'datetime-local', 'bool'], true)) return '';
        if ($type === 'money') return '0';
        return $type === 'number' && $k !== 'rate' ? '0' : (self::MAP[$k] ?? '');
    }
}
