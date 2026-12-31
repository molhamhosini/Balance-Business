<?php

namespace App\Filament\Admin\Resources\Base\InvoicePages;

use App\Exceptions\AccountingException;
use App\Models\Invoice;
use App\Services\Accounting\InvoiceService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Halt;

/**
 * Saving an invoice (or return) posts it at once, without a separate confirmation step. "Save as draft"
 * stays available. Quotations and purchase orders are never posted.
 */
trait PostsOnSave
{
    protected bool $asDraft = false;

    protected bool $postedOnSave = false;

    protected function isOffer(): bool
    {
        return in_array($this->data['kind'] ?? null, Invoice::OFFER_KINDS, true);
    }

    /** Save the draft and post it, or keep the form open with the reason when it is refused. */
    protected function storeInvoice(Invoice $inv, array $lines): Invoice
    {
        $svc = app(InvoiceService::class);
        $post = ! $this->asDraft && ! $inv->isQuotation();
        try {
            $saved = $post ? $svc->saveAndPost($inv, $lines, auth()->user()) : $svc->saveDraft($inv, $lines, auth()->user());
        } catch (AccountingException $e) {
            $this->rejected($e);
        }
        $this->postedOnSave = $post;
        foreach ($post ? $svc->warnings : [] as $w) {
            Notification::make()->warning()->title(__('Warning'))->body($w)->persistent()->send();
        }

        return $saved;
    }

    protected function rejected(AccountingException $e): never
    {
        Notification::make()->danger()->title(__('Rejected'))->body($e->getMessage())->persistent()->send();
        throw new Halt;
    }

    protected function draftAction(string $method): Action
    {
        return Action::make($method)->label(__('Save as draft'))->color('gray')->action($method)->visible(fn () => ! $this->isOffer());
    }
}
