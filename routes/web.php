<?php

use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

// Second sign-in step for users who turned on two-step verification.
Route::middleware(['web', 'auth'])->prefix('two-factor')->group(function () {
    Route::get('/', [\App\Http\Controllers\TwoFactorChallengeController::class, 'show'])->name('two-factor.challenge');
    Route::post('/', [\App\Http\Controllers\TwoFactorChallengeController::class, 'verify'])->middleware('throttle:10,1')->name('two-factor.verify');
    Route::post('/cancel', [\App\Http\Controllers\TwoFactorChallengeController::class, 'cancel'])->name('two-factor.cancel');
});

Route::get('/locale/{locale}', function (string $locale) {
    abort_unless(in_array($locale, ['ar', 'en'], true), 404);
    session(['locale' => $locale]);
    auth()->user()?->update(['locale' => $locale]);

    return back();
})->middleware(['web', 'auth', '2fa'])->name('locale.switch');

Route::get('/vouchers/{voucher}/print', function (\App\Models\Voucher $voucher) {
    abort_unless(auth()->user()->canAccessTenant($voucher->company) && auth()->user()->can(\App\Support\Perm::VOUCHERS_VIEW), 403);

    return view('print.voucher', ['v' => $voucher->load(['company', 'branch', 'cashAccount', 'counterAccount', 'taxCode', 'creator', 'poster'])]);
})->middleware(['web', 'auth', '2fa'])->name('voucher.print');

// Link sent to the customer by email / WhatsApp: no login, protected by a signed, expiring URL.
Route::get('/i/{invoice}', function (\App\Models\Invoice $invoice) {
    abort_unless($invoice->isSendable(), 404);

    return view('print.invoice', ['inv' => $invoice->load(['company', 'branch', 'party', 'lines.taxCode', 'lines.item', 'original']), 'lang' => request('lang'),
        'signUrl' => $invoice->receiver_signed_at ? null : \Illuminate\Support\Facades\URL::temporarySignedRoute('invoice.sign', now()->addDay(), ['invoice' => $invoice->id] + (request('lang') === 'en' ? ['lang' => 'en'] : []))]);
})->middleware(['web', 'signed'])->name('invoice.shared');

// The customer signs the shared invoice (drawn on the page); the link above hands out a one-day signed form address.
Route::post('/i/{invoice}/sign', function (\App\Models\Invoice $invoice, \Illuminate\Http\Request $request) {
    try {
        app(\App\Services\Accounting\ReceiverSignature::class)->sign($invoice, (string) $request->input('signature'), (string) $request->input('name'), $request->ip());
    } catch (\App\Exceptions\AccountingException $e) {
        return back()->with('sign_error', $e->getMessage());
    }

    return back()->with('signed', true);
})->middleware(['web', 'signed', 'throttle:10,1'])->name('invoice.sign');

// Report PDF shared by WhatsApp: signed, expiring link to a generated file.
Route::get('/r/{file}', function (string $file) {
    abort_unless(preg_match('/^[0-9a-f-]{36}\.pdf$/', $file) && \Illuminate\Support\Facades\Storage::disk('local')->exists('shared-reports/'.$file), 404);

    return \Illuminate\Support\Facades\Storage::disk('local')->download('shared-reports/'.$file, \App\Support\Security\SafeFile::name((string) request('name', 'report.pdf'), 'report.pdf'), ['Content-Type' => 'application/pdf']);
})->middleware(['web', 'signed'])->name('report.shared');

// Report PDF opened in the browser to print: signed, short-lived link, shown inline.
Route::get('/rp/{file}', function (string $file) {
    abort_unless(preg_match('/^[0-9a-f-]{36}\.pdf$/', $file) && \Illuminate\Support\Facades\Storage::disk('local')->exists('print-reports/'.$file), 404);

    return response()->file(\Illuminate\Support\Facades\Storage::disk('local')->path('print-reports/'.$file), [
        'Content-Type' => 'application/pdf',
        'Content-Disposition' => 'inline; filename="'.\App\Support\Security\SafeFile::name((string) request('name', 'report.pdf'), 'report.pdf').'"',
    ]);
})->middleware(['web', 'signed'])->name('report.print');

// Asked by an open page after a long absence: is its session still signed in?
Route::get('/session/alive', fn () => response()->noContent(auth()->check() ? 204 : 401))->middleware('web')->name('session.alive');

Route::middleware(['web', 'auth', '2fa'])->group(function () {
    Route::get('/chat/file/{message}', function (\App\Models\ChatMessage $message) {
        abort_unless($message->file_path && app(\App\Services\Chat\ChatService::class)->canAccess(auth()->user(), $message->conversation), 403);
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        abort_unless($disk->exists($message->file_path), 404);

        return \App\Support\Security\SafeFile::serve($disk, $message->file_path, $message->file_name, $message->isImage());
    })->name('chat.file');

    Route::get('/notes/file/{note}', function (\App\Models\RecordNote $note) {
        abort_unless($note->file_path && auth()->user()->companies()->whereKey($note->company_id)->exists(), 403);
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        abort_unless($disk->exists($note->file_path), 404);

        return \App\Support\Security\SafeFile::serve($disk, $note->file_path, $note->file_name, $note->isImage());
    })->name('note.file');

    // Private copies of employee / vehicle / company documents and fine receipts (government relations).
    Route::get('/pro/{type}/{id}/file/{key}', function (string $type, int $id, string $key) {
        $model = ['employee' => \App\Models\Employee::class, 'vehicle' => \App\Models\Vehicle::class, 'charge' => \App\Models\ProCharge::class, 'document' => \App\Models\CompanyDocument::class, 'leave' => \App\Models\EmployeeLeave::class][$type] ?? abort(404);
        $record = $model::findOrFail($id);
        abort_unless(auth()->user()->canAccessTenant($record->company) && auth()->user()->can(\App\Support\Perm::PRO_VIEW), 403);
        $path = $record->files[$key] ?? null;
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        abort_unless(is_string($path) && $path !== '' && $disk->exists($path), 404);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return \App\Support\Security\SafeFile::serve($disk, $path, $type.'-'.$id.'-'.$key.'.'.$ext, in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true));
    })->whereIn('type', ['employee', 'vehicle', 'charge', 'document', 'leave'])->where('key', '[a-z_]+')->name('pro.file');

    // Payroll register and payslips, end-of-service settlement: printed from the browser.
    Route::get('/payroll/{run}/print', function (\App\Models\PayrollRun $run) {
        abort_unless(auth()->user()->canAccessTenant($run->company) && auth()->user()->can(\App\Support\Perm::PAYROLL_VIEW), 403);

        return view('print.payroll', ['run' => $run->load(['company', 'branch', 'lines.employee', 'creator', 'approver', 'journalEntry']), 'slips' => request()->boolean('slips'),
            'only' => request()->integer('employee') ?: null]);
    })->name('payroll.print');
    Route::get('/leaves/{leave}/print', function (\App\Models\EmployeeLeave $leave) {
        abort_unless(auth()->user()->canAccessTenant($leave->company) && auth()->user()->can(\App\Support\Perm::PRO_VIEW), 403);

        return view('print.leave', ['l' => $leave->load(['company', 'employee.branch', 'creator', 'approver'])]);
    })->name('leave.print');
    Route::get('/advances/{advance}/print', function (\App\Models\EmployeeAdvance $advance) {
        abort_unless(auth()->user()->canAccessTenant($advance->company) && auth()->user()->can(\App\Support\Perm::PRO_VIEW), 403);

        return view('print.advance', ['a' => $advance->load(['company', 'employee', 'creator', 'voucher'])]);
    })->name('advance.print');
    Route::get('/settlements/{settlement}/print', function (\App\Models\EmployeeSettlement $settlement) {
        abort_unless(auth()->user()->canAccessTenant($settlement->company) && auth()->user()->can(\App\Support\Perm::PAYROLL_VIEW), 403);

        return view('print.settlement', ['s' => $settlement->load(['company', 'employee', 'creator', 'journalEntry'])]);
    })->name('settlement.print');

    Route::get('/cheques/{voucher}/image', function (\App\Models\Voucher $voucher) {
        abort_unless(auth()->user()->canAccessTenant($voucher->company) && auth()->user()->can(\App\Support\Perm::VOUCHERS_VIEW), 403);
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        abort_unless($voucher->cheque_image_path && $disk->exists($voucher->cheque_image_path), 404);
        $ext = pathinfo($voucher->cheque_image_path, PATHINFO_EXTENSION);

        return \App\Support\Security\SafeFile::serve($disk, $voucher->cheque_image_path, 'cheque-'.$voucher->cheque_number.'.'.$ext, true);
    })->name('cheque.image');

    // The payment receipt attached to the government relations transaction a voucher pays.
    Route::get('/vouchers/{voucher}/receipt', function (\App\Models\Voucher $voucher) {
        abort_unless(auth()->user()->canAccessTenant($voucher->company) && auth()->user()->can(\App\Support\Perm::VOUCHERS_VIEW), 403);
        $path = $voucher->attachedReceipt();
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        abort_unless($path && $disk->exists($path), 404);
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return \App\Support\Security\SafeFile::serve($disk, $path, 'receipt-'.$voucher->id.'.'.$ext, in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true));
    })->name('voucher.receipt');

    // Invoice on pre-printed continuous paper (dot matrix): data only, or a preview over the form.
    Route::get('/invoices/{invoice}/continuous', function (\App\Models\Invoice $invoice) {
        abort_unless(auth()->user()->canAccessTenant($invoice->company) && auth()->user()->can(\App\Support\Perm::INVOICES_VIEW), 403);

        return view('print.invoice-continuous', ['inv' => $invoice->load(['company', 'branch', 'party', 'lines.taxCode', 'lines.item']), 'company' => $invoice->company,
            'lang' => request('lang'), 'mode' => request('mode', 'data')]);
    })->name('invoice.continuous');

    // The empty colored form, to send to the print shop.
    Route::get('/companies/{company}/invoice-form', function (\App\Models\Company $company) {
        abort_unless(auth()->user()->canAccessTenant($company) && auth()->user()->can(\App\Support\Perm::INVOICES_VIEW), 403);

        return view('print.invoice-continuous', ['inv' => null, 'company' => $company, 'lang' => 'ar', 'mode' => 'form']);
    })->name('invoice.form');

    Route::get('/invoices/{invoice}/print', function (\App\Models\Invoice $invoice) {
        abort_unless(auth()->user()->canAccessTenant($invoice->company) && auth()->user()->can(\App\Support\Perm::INVOICES_VIEW), 403);

        return view('print.invoice', ['inv' => $invoice->load(['company', 'branch', 'party', 'lines.taxCode', 'lines.item', 'original']), 'lang' => request('lang')]);
    })->name('invoice.print');

    Route::get('/invoices/{invoice}/pdf', function (\App\Models\Invoice $invoice) {
        abort_unless(auth()->user()->canAccessTenant($invoice->company) && auth()->user()->can(\App\Support\Perm::INVOICES_VIEW), 403);
        $lang = \App\Support\InvoiceText::lang(request('lang'));

        return response(\App\Services\Documents\InvoiceExport::invoicePdf($invoice, $lang), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.\App\Services\Documents\InvoiceExport::fileName($invoice, 'pdf', $lang).'"']);
    })->name('invoice.pdf');

    Route::get('/invoices/{invoice}/einvoice.{format}', function (\App\Models\Invoice $invoice, string $format) {
        abort_unless(auth()->user()->canAccessTenant($invoice->company) && auth()->user()->can(\App\Support\Perm::INVOICES_VIEW), 403);
        $svc = app(\App\Services\Accounting\EInvoiceService::class);
        try {
            $body = $format === 'xml' ? $svc->toUbl($invoice) : $svc->toJson($invoice);
        } catch (\App\Exceptions\AccountingException $e) {
            abort(422, $e->getMessage());
        }

        return response($body, 200, [
            'Content-Type' => $format === 'xml' ? 'application/xml' : 'application/json',
            'Content-Disposition' => 'attachment; filename="'.$invoice->number.'.'.$format.'"',
        ]);
    })->whereIn('format', ['xml', 'json'])->name('invoice.einvoice');
});
