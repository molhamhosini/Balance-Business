<?php

namespace App\Support;

use App\Models\Invoice;

/** Printed-invoice wording in one language (ar or en), so a document never mixes the two. */
class InvoiceText
{
    public const LANGS = ['ar' => 'العربية', 'en' => 'English'];

    private const T = [
        'no' => ['الرقم', 'No.'], 'po_no' => ['رقم الطلب', 'PO No.'], 'date' => ['التاريخ', 'Date'], 'valid' => ['صالح حتى', 'Valid until'],
        'delivery' => ['التسليم المتوقع', 'Expected delivery'], 'due' => ['تاريخ الاستحقاق', 'Due date'], 'payment' => ['طريقة الدفع', 'Payment'],
        'cash' => ['نقدي', 'Cash'], 'credit' => ['آجل', 'Credit'], 'original' => ['الفاتورة الأصلية', 'Original invoice'], 'supplier_ref' => ['رقم فاتورة المورد', 'Supplier ref.'],
        'bill_to' => ['العميل', 'Bill to'], 'supplier' => ['المورد', 'Supplier'], 'details' => ['التفاصيل', 'Details'], 'branch' => ['الفرع', 'Branch'],
        'currency' => ['العملة', 'Currency'], 'note' => ['البيان', 'Note'], 'tel' => ['هاتف', 'Tel'], 'trn' => ['الرقم الضريبي', 'TRN'],
        'description' => ['الوصف', 'Description'], 'qty' => ['الكمية', 'Qty'], 'unit_price' => ['سعر الوحدة', 'Unit price'], 'net' => ['قبل الضريبة', 'Net'],
        'rate' => ['النسبة', 'Rate'], 'vat' => ['الضريبة', 'VAT'], 'line_total' => ['الإجمالي', 'Total'],
        'subtotal' => ['الإجمالي قبل الضريبة', 'Total excl. VAT'], 'vat_total' => ['ضريبة القيمة المضافة', 'VAT'], 'total' => ['الإجمالي شامل الضريبة', 'Total incl. VAT'],
        'reverse' => ['الاحتساب العكسي مطبق', 'Reverse charge applies'], 'received_by' => ['توقيع المستلم', 'Received by'], 'sign_here' => ['وقّع هنا لتأكيد الاستلام', 'Sign here to confirm receipt'], 'your_name' => ['اسمك', 'Your name'], 'clear' => ['مسح', 'Clear'], 'sign' => ['توقيع', 'Sign'], 'signed_ok' => ['شكراً، تم حفظ توقيعك.', 'Thank you, your signature was saved.'], 'signed_on' => ['وُقّع في', 'Signed on'], 'issued_by' => ['توقيع البائع', 'Issued by'],
        'approved_by' => ['المعتمد', 'Approved by'], 'cancelled' => ['ملغاة', 'CANCELLED'], 'draft' => ['مسودة — ليست فاتورة ضريبية', 'DRAFT — not a tax invoice'],
        'printed_by' => ['طُبعت بواسطة', 'Printed by'],
        'print' => ['طباعة', 'Print'], 'view_link' => ['عرض وطباعة المستند', 'View and print the document'],
        'attached' => ['المستند مرفق أيضاً بصيغة PDF. الرابط صالح لمدة :d يوماً.', 'The document is also attached as a PDF. The link is valid for :d days.'],
    ];

    /** "Printed by: name (role) · date time" for the signed-in user, in the document's language. */
    public static function printedBy(string $lang): string
    {
        $user = auth()->user();
        if (! $user) {
            return '';
        }
        $lang = static::lang($lang);
        $role = static::roleLabel($user, $lang);

        $name = method_exists($user, 'displayName') ? $user->displayName($lang) : $user->name;

        return static::labels($lang)['printed_by'].': '.$name.($role && $role !== $name ? ' ('.$role.')' : '').' · '.now()->format('Y-m-d H:i');
    }

    /**
     * Who issued the document (its creator) with their signature and the company stamp, for the
     * signature box. Images only on issued documents, never on drafts or cancelled ones.
     *
     * @return array{name: string, role: string, signature: ?string, stamp: ?string}|null
     */
    public static function signer(Invoice $inv, string $lang): ?array
    {
        $user = $inv->creator;
        if (! $user) {
            return null;
        }
        $lang = static::lang($lang);
        $issued = ! in_array($inv->status, ['draft', 'cancelled'], true);
        $name = method_exists($user, 'displayName') ? $user->displayName($lang) : $user->name;
        $role = static::roleLabel($user, $lang);

        return [
            'name' => $name, 'role' => $role !== $name ? $role : '',
            'signature' => $issued ? \App\Support\DocImage::dataUri($user->signature_path) : null,
            'stamp' => $issued ? \App\Support\DocImage::dataUri($inv->company->stamp_path) : null,
        ];
    }

    /** The user's main role (system admin only when it is the sole role), translated. */
    public static function roleLabel(object $user, string $lang): string
    {
        $names = method_exists($user, 'getRoleNames') ? $user->getRoleNames()->all() : [];
        $ordered = array_values(array_filter(array_keys(Perm::ROLES), fn ($r) => in_array($r, $names, true) && $r !== 'system_admin'));
        $role = $ordered[0] ?? ($names[0] ?? null);
        if (! $role) {
            return '';
        }
        $label = Perm::ROLES[$role]['label'] ?? $role;

        return (string) trans($label, [], static::lang($lang));
    }

    public static function lang(?string $lang): string
    {
        return array_key_exists((string) $lang, self::LANGS) ? $lang : 'ar';
    }

    /** @return array<string,string> */
    public static function labels(string $lang): array
    {
        $i = $lang === 'en' ? 1 : 0;

        return array_map(fn ($pair) => $pair[$i], self::T);
    }

    /** True when a line carries VAT: not when lines have no VAT code or only exempt / out-of-scope codes. */
    public static function taxable(Invoice $inv): bool
    {
        return $inv->lines->contains(fn ($l) => $l->tax_code_id && ! in_array($l->taxCode?->type, ['exempt', 'out_of_scope'], true));
    }

    public static function title(Invoice $inv, string $lang): string
    {
        $trn = (bool) $inv->party?->trn;
        // not a tax document when no line is taxable (exempt customer): a delivery order
        if (! self::taxable($inv) && in_array($inv->kind, ['sale', 'sale_return'], true)) {
            return ($inv->kind === 'sale' ? ['أمر تسليم', 'Delivery Order'] : ['إشعار دائن', 'Credit Note'])[$lang === 'en' ? 1 : 0];
        }
        $t = match ($inv->kind) {
            'sale' => $trn ? ['فاتورة ضريبية', 'Tax Invoice'] : ['فاتورة ضريبية مبسطة', 'Simplified Tax Invoice'],
            'sale_return' => ['إشعار دائن ضريبي', 'Tax Credit Note'], 'quotation' => ['عرض سعر', 'Quotation'],
            'purchase_order' => ['طلب شراء', 'Purchase Order'], 'purchase' => ['فاتورة شراء', 'Purchase Bill'], default => ['إشعار مدين', 'Debit Note'],
        };

        return $t[$lang === 'en' ? 1 : 0];
    }

    /** Arabic or English name of a company / party, falling back to the other one. */
    /** A line that kept the item's Arabic name prints the item's English name on English copies. */
    public static function lineDescription(object $line, string $lang): string
    {
        $item = $line->item ?? null;
        if ($lang === 'en' && $item && $item->name_en && trim((string) $line->description) === trim((string) $item->name_ar)) {
            return $item->name_en;
        }

        return (string) $line->description;
    }

    /** English and Arabic description in one: "English / Arabic" when the item has an English name, else as entered. */
    public static function lineDescriptionBoth(object $line): string
    {
        $item = $line->item ?? null;
        $ar = trim((string) $line->description);
        $en = trim((string) ($item?->name_en ?? ''));
        if ($en === '' || $en === $ar) {
            return $ar;
        }

        return $ar === '' ? $en : $en.' / '.$ar;
    }

    /** Common Arabic unit names, written in English on English copies; any other unit prints as entered. */
    private const UNITS_EN = [
        'كغ' => 'kg', 'كيلو' => 'kg', 'كيلوغرام' => 'kg', 'كجم' => 'kg', 'غرام' => 'g', 'غ' => 'g', 'طن' => 'ton',
        'كرتونة' => 'carton', 'كرتون' => 'carton', 'علبة' => 'box', 'صندوق' => 'box', 'كيس' => 'bag', 'ربطة' => 'bundle',
        'حبة' => 'pc', 'قطعة' => 'pc', 'عدد' => 'pc', 'رأس' => 'head', 'راس' => 'head', 'ذبيحة' => 'carcass',
        'لتر' => 'L', 'ليتر' => 'L', 'متر' => 'm', 'ساعة' => 'hr', 'يوم' => 'day', 'شهر' => 'month', 'خدمة' => 'service',
        'طبق' => 'dish', 'وجبة' => 'meal', 'صحن' => 'plate', 'سيخ' => 'skewer', 'دزينة' => 'dozen',
    ];

    public static function unit(?string $unit, string $lang): string
    {
        $u = trim((string) $unit);

        return $lang === 'en' ? (self::UNITS_EN[$u] ?? $u) : $u;
    }

    public static function name(?object $model, string $lang): string
    {
        if (! $model) {
            return '';
        }

        return (string) ($lang === 'en' ? ($model->name_en ?: $model->name_ar) : ($model->name_ar ?: $model->name_en));
    }
}
