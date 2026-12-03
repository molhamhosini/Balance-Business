<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Sign-in history: successful and failed logins, lockouts and two-step checks, with IP and browser. */
class LoginLog extends Model
{
    public const UPDATED_AT = null;

    public const EVENTS = [
        'login' => 'تسجيل دخول', 'failed' => 'محاولة دخول فاشلة', 'logout' => 'تسجيل خروج', 'lockout' => 'إيقاف مؤقت بعد محاولات كثيرة',
        'inactive' => 'محاولة دخول لحساب موقوف', '2fa_passed' => 'تحقق بخطوتين ناجح', '2fa_failed' => 'رمز تحقق خاطئ',
        '2fa_enabled' => 'تفعيل التحقق بخطوتين', '2fa_disabled' => 'إيقاف التحقق بخطوتين', '2fa_reset' => 'إعادة ضبط التحقق بخطوتين من المدير',
        'recovery_used' => 'استخدام رمز استرداد', 'password_changed' => 'تغيير كلمة المرور',
    ];

    public const ALERT = ['failed', 'lockout', 'inactive', '2fa_failed', '2fa_reset', '2fa_disabled'];

    protected $guarded = ['id'];

    protected $casts = ['created_at' => 'datetime'];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }

    public static function record(string $event, ?User $user = null, ?string $email = null): self
    {
        $req = request();

        return self::create([
            'user_id' => $user?->getKey(),
            'email' => mb_substr((string) ($email ?? $user?->email), 0, 255) ?: null,
            'event' => $event,
            'ip' => $req?->ip(),
            'user_agent' => $req ? mb_substr((string) $req->userAgent(), 0, 255) : null,
        ]);
    }
}
