<?php

namespace App\Services;

use App\Support\Tenancy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** All tenant files live under tenants/{id}/ on a private disk and leave only through authorized routes. */
class TenantFiles
{
    public static function root(): string { return 'tenants/'.Tenancy::current()->id(); }

    public static function put(UploadedFile $f, string $folder): string
    {
        app(SubscriptionService::class)->assertLimit('storage_mb', (int) ceil($f->getSize() / 1048576));
        $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'][$f->getMimeType()] ?? throw new DomainException('Upload a JPG, PNG, WebP or PDF file.');
        return Storage::putFileAs(self::root()."/$folder", $f, Str::random(32).".$ext");
    }

    public static function owns(string $path): bool { return str_starts_with($path, self::root().'/') && ! str_contains($path, '..'); }

    public static function bytes(): int { return array_sum(array_map(fn ($p) => Storage::size($p), Storage::allFiles(self::root()))); }

    /** For PDFs, which cannot fetch authorized URLs. */
    public static function dataUri(?string $path): ?string
    {
        return $path && self::owns($path) && Storage::exists($path) ? 'data:'.Storage::mimeType($path).';base64,'.base64_encode(Storage::get($path)) : null;
    }
}
