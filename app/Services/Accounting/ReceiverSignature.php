<?php

namespace App\Services\Accounting;

use App\Exceptions\AccountingException;
use App\Models\AuditLog;
use App\Models\Invoice;
use App\Support\DocImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** The customer signs the invoice they received by email / WhatsApp; the signature prints in "Received by". */
class ReceiverSignature
{
    public const MAX_BYTES = 400_000;

    public function sign(Invoice $inv, string $dataUri, string $name, ?string $ip): Invoice
    {
        if (! $inv->isSendable()) {
            throw new AccountingException(__('This document cannot be signed.'));
        }
        if ($inv->receiver_signed_at) {
            throw new AccountingException(__('This document is already signed.'));
        }
        $name = trim(strip_tags($name));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new AccountingException(__('Write your name.'));
        }
        if (! preg_match('#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $dataUri, $m)) {
            throw new AccountingException(__('Draw your signature first.'));
        }
        $png = base64_decode($m[1], true);
        $size = $png ? @getimagesizefromstring($png) : false;
        if (! $png || strlen($png) > self::MAX_BYTES || ! $size || $size[2] !== IMAGETYPE_PNG) {
            throw new AccountingException(__('Draw your signature first.'));
        }
        $path = 'receiver-signatures/'.Str::uuid().'.png';
        Storage::disk(DocImage::DISK)->put($path, $png);
        $inv->forceFill(['receiver_signature_path' => $path, 'receiver_name' => $name, 'receiver_signed_at' => now(), 'receiver_ip' => $ip])->save();
        AuditLog::record('receiver_signed', $inv, null, ['name' => $name, 'ip' => $ip]);

        return $inv;
    }
}
