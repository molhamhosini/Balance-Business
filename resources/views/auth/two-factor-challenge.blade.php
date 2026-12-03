<!doctype html>
<html lang="{{ app()->getLocale() }}" dir="{{ app()->getLocale() === 'ar' ? 'rtl' : 'ltr' }}">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ __('Two-step verification') }} · {{ __('Business Balance') }}</title>
<style>
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f1f5f9;font-family:"IBM Plex Sans Arabic",Tahoma,"Segoe UI",Arial,sans-serif;color:#0f172a}
.card{background:#fff;border-radius:14px;box-shadow:0 1px 3px rgba(0,0,0,.08),0 8px 24px rgba(15,23,42,.06);padding:32px;width:100%;max-width:400px;margin:16px}
h1{font-size:20px;margin:0 0 8px}p{color:#475569;font-size:14px;line-height:1.6;margin:0 0 20px}
input{width:100%;font-size:22px;letter-spacing:.3em;text-align:center;padding:12px;border:1px solid #cbd5e1;border-radius:10px;direction:ltr}
input:focus{outline:2px solid #0f766e;border-color:#0f766e}
button{width:100%;margin-top:16px;padding:12px;font-size:15px;font-weight:600;color:#fff;background:#0f766e;border:0;border-radius:10px;cursor:pointer}
.err{color:#be123c;font-size:13px;margin-top:8px}
.link{display:block;margin-top:16px;text-align:center;font-size:13px;color:#64748b;background:none;border:0;cursor:pointer;width:auto;padding:0;font-weight:400}
.icon{width:44px;height:44px;border-radius:12px;background:#ccfbf1;color:#0f766e;display:flex;align-items:center;justify-content:center;margin-bottom:16px}
</style>
</head>
<body>
<div class="card">
  <div class="icon"><svg width="24" height="24" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24"><path d="M12 3l7 3v5c0 4.5-3 8.5-7 10-4-1.5-7-5.5-7-10V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg></div>
  <h1>{{ __('Two-step verification') }}</h1>
  <p>{{ __('Enter the 6-digit code from the authenticator app on your phone. If you lost your phone, enter one of your recovery codes.') }}</p>
  <form method="post" action="{{ route('two-factor.verify') }}">
    @csrf
    <input name="code" inputmode="numeric" autocomplete="one-time-code" autofocus required maxlength="32" aria-label="{{ __('Code') }}">
    @error('code')<div class="err">{{ $message }}</div>@enderror
    <button type="submit">{{ __('Verify') }}</button>
  </form>
  <form method="post" action="{{ route('two-factor.cancel') }}">
    @csrf
    <button type="submit" class="link">{{ __('Sign out') }}</button>
  </form>
</div>
</body>
</html>
