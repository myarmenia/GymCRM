<?php

namespace App\Services\Reports;

use App\Models\Gym;
use App\Models\GymInvoiceProfile;
use App\Models\Partner;
use App\Models\PartnerInvoiceProfile;
use App\Models\SaleContractSetting;
use App\Models\User;
use App\Repositories\Reports\PartnerMembershipSalesReportRepository;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PartnerMembershipInvoiceService
{
    public const FORM_FIELDS = [
        'document' => [
            'issued_on' => ['date', 0], 'series' => ['text', 20], 'number' => ['text', 50],
            'service_date' => ['date', 0], 'contract_date' => ['date', 0], 'contract_number' => ['text', 100],
            'corrected_series' => ['text', 20], 'corrected_number' => ['text', 50], 'corrected_issued_on' => ['date', 0],
            'additional_info' => ['textarea', 500], 'hdm_receipt_number' => ['text', 100],
            'transaction_type' => ['text', 100],
        ],
        'supplier' => [
            'supplier_name' => ['text', 300], 'supplier_tax_number' => ['tax', 8], 'supplier_vat_number' => ['text', 30],
            'supplier_bank_name' => ['text', 100], 'supplier_account_number' => ['text', 100], 'supplier_address' => ['textarea', 300],
            'supplier_additional_info' => ['text', 200], 'supplier_representative' => ['text', 150], 'supplier_signature_at' => ['datetime-local', 0],
        ],
        'recipient' => [
            'recipient_name' => ['text', 300], 'recipient_tax_number' => ['tax', 8], 'recipient_vat_number' => ['vat', 10],
            'recipient_bank_name' => ['text', 100], 'recipient_account_number' => ['text', 100], 'recipient_address' => ['textarea', 300],
            'recipient_additional_info' => ['text', 200], 'via_name' => ['text', 150], 'power_number' => ['text', 100], 'power_date' => ['date', 0],
            'recipient_representative' => ['text', 150], 'recipient_signature_at' => ['datetime-local', 0],
        ],
    ];

    public function __construct(private readonly PartnerMembershipSalesReportRepository $repository) {}

    public static function supplierProfileFields(): array
    {
        return [...array_diff(array_keys(self::FORM_FIELDS['supplier']), ['supplier_signature_at']),
            'series', 'transaction_type'];
    }

    public static function recipientProfileFields(): array
    {
        return [...array_diff(array_keys(self::FORM_FIELDS['recipient']), ['recipient_signature_at', 'power_date']), 'contract_number'];
    }

    public static function profileValidationRules(): array
    {
        $rules = array_intersect_key(self::validationRules(), array_flip([
            'partner_id', ...self::supplierProfileFields(), ...self::recipientProfileFields(),
        ]));
        $rules['end_date'] = ['nullable', 'date_format:Y-m-d'];

        return $rules;
    }

    public function saveProfile(User $user, array $input): void
    {
        $access = app(\App\Services\Access\SectionAccessService::class);
        $user = $access->reportActor($user, 'partner_invoice_settings');
        $partner = Partner::withTrashed()
            ->when(! $access->isOwner($user), fn ($query) => $query->where('gym_id', $user->gym_id))
            ->findOrFail($input['partner_id']);

        DB::transaction(function () use ($partner, $input): void {
            Gym::whereKey($partner->gym_id)->lockForUpdate()->firstOrFail();
            foreach ([
                [GymInvoiceProfile::class, 'gym_id', $partner->gym_id, self::supplierProfileFields()],
                [PartnerInvoiceProfile::class, 'partner_id', $partner->id, self::recipientProfileFields()],
            ] as [$model, $key, $id, $fields]) {
                $changes = array_intersect_key($input, array_flip($fields));
                if ($changes === []) {
                    continue;
                }
                $profile = $model::firstOrNew([$key => $id]);
                $profile->details = array_replace($profile->details ?? [], array_map(fn ($value) => $value ?? '', $changes));
                $profile->save();
            }
        });
    }

    public static function validationRules(): array
    {
        $rules = [
            'partner_id' => ['required', 'integer', 'min:1'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ];
        foreach (self::FORM_FIELDS as $fields) {
            foreach ($fields as $key => [$type, $max]) {
                $rules[$key] = match ($type) {
                    'date' => ['nullable', 'date_format:Y-m-d'],
                    'datetime-local' => ['nullable', 'date_format:Y-m-d\TH:i'],
                    'tax' => ['nullable', 'string', 'regex:/^[0-9]{8}$/'],
                    'vat' => ['nullable', 'string', 'max:10', 'regex:/^[0-9\/-]+$/'],
                    default => ['nullable', 'string', 'max:'.$max],
                };
            }
        }

        return $rules;
    }

    public static function validationAttributes(): array
    {
        $attributes = [];
        foreach (self::FORM_FIELDS as $fields) {
            foreach (array_keys($fields) as $key) {
                $attributes[$key] = __('partner_sales.invoice_field_'.$key);
            }
        }

        return $attributes;
    }

    public function form(User $user, array $filters): array
    {
        $access = app(\App\Services\Access\SectionAccessService::class);
        $user = $access->reportActor($user, 'partner_reports');
        $partners = Partner::withTrashed()->with('gym')
            ->when(! $access->isOwner($user), fn ($query) => $query->where('gym_id', $user->gym_id))
            ->orderBy('name')->get();
        $settings = SaleContractSetting::whereIn('gym_id', $partners->pluck('gym_id'))->get()->keyBy('gym_id');
        $supplierProfiles = GymInvoiceProfile::whereIn('gym_id', $partners->pluck('gym_id'))->get()->keyBy('gym_id');
        $recipientProfiles = PartnerInvoiceProfile::whereIn('partner_id', $partners->pluck('id'))->get()->keyBy('partner_id');
        $groups = [];
        foreach (self::FORM_FIELDS as $group => $fields) {
            $groups[] = [
                'key' => $group, 'title' => __('partner_sales.invoice_group_'.$group),
                'fields' => collect($fields)->map(fn ($definition, $key) => [
                    'key' => $key, 'label' => __('partner_sales.invoice_field_'.$key),
                    'type' => in_array($definition[0], ['tax', 'vat'], true) ? 'text' : $definition[0],
                    'max' => $definition[1] ?: null,
                    'pattern' => $definition[0] === 'tax' ? '[0-9]{8}' : null,
                ])->values()->all(),
            ];
        }

        return [
            'groups' => $groups,
            'persistentFields' => [...self::supplierProfileFields(), ...self::recipientProfileFields()],
            'defaults' => $this->defaults(null, null, $filters['end_date']),
            'partners' => $partners->map(fn ($partner) => [
                'id' => $partner->id, 'name' => $partner->name, 'gym_id' => $partner->gym_id,
                'defaults' => $this->defaults($partner, $settings->get($partner->gym_id), $filters['end_date'],
                    $supplierProfiles->get($partner->gym_id)?->details ?? [], $recipientProfiles->get($partner->id)?->details ?? []),
                'warnings' => $this->formWarnings($settings->get($partner->gym_id), $supplierProfiles->get($partner->gym_id)?->details ?? []),
            ])->all(),
        ];
    }

    private function defaults(?Partner $partner, ?SaleContractSetting $settings, string $endDate, array $supplier = [], array $recipient = []): array
    {
        $defaults = array_fill_keys(array_merge(...array_values(array_map('array_keys', self::FORM_FIELDS))), '');

        return array_replace($defaults, [
            'issued_on' => now()->toDateString(), 'service_date' => $endDate,
            'contract_number' => $partner?->contract_number ?? '',
            'supplier_name' => $settings?->legal_name ?: $partner?->gym?->name,
            'supplier_tax_number' => preg_match('/^[0-9]{8}$/', trim($settings?->tax_number ?? '')) ? trim($settings->tax_number) : '',
            'supplier_address' => $settings?->legal_address ?: $partner?->gym?->address,
            'supplier_account_number' => $settings?->bank_details ?? '',
            'supplier_representative' => $settings?->director_name ?? '',
            'recipient_name' => $partner?->name ?? '', 'recipient_address' => $partner?->address ?? '',
            'recipient_account_number' => $partner?->account_number ?? '',
            'recipient_representative' => $partner?->contact_full_name ?? '',
        ], array_intersect_key($supplier, array_flip(self::supplierProfileFields())),
            array_intersect_key($recipient, array_flip(self::recipientProfileFields())));
    }

    private function formWarnings(?SaleContractSetting $settings, array $supplier = []): array
    {
        if (array_key_exists('supplier_tax_number', $supplier)) {
            return [];
        }
        $taxNumber = trim($settings?->tax_number ?? '');

        return $taxNumber !== '' && ! preg_match('/^[0-9]{8}$/', $taxNumber)
            ? [__('partner_sales.invoice_invalid_saved_tax_number')]
            : [];
    }

    public function data(User $user, array $filters): array
    {
        $access = app(\App\Services\Access\SectionAccessService::class);
        $user = $access->reportActor($user, 'partner_reports');
        $partner = Partner::withTrashed()->with('gym')
            ->when(! $access->isOwner($user), fn ($query) => $query->where('gym_id', $user->gym_id))
            ->findOrFail($filters['partner_id']);

        // An invoice has its own recipient and period; report search/status filters do not apply.
        $sales = $this->repository->queryForInvoice($user, [
            'partner_id' => $partner->id,
            'gym_id' => $partner->gym_id,
            'start_date' => $filters['start_date'],
            'end_date' => $filters['end_date'],
        ])->where('gym_id', $partner->gym_id)->orderBy('id')->get();

        $lines = [];
        foreach ($sales as $sale) {
            $cents = 0;
            foreach ($sale->payments as $payment) {
                if ($payment->type === 'payment' && $payment->paymentMethod?->slug === 'transfer') {
                    $cents += (int) round((float) $payment->amount * 100);
                }
            }
            if ($cents <= 0) {
                continue;
            }

            $useMainPrices = $sale->is_hdm === false
                && $sale->main_total_price !== null && $sale->main_final_price !== null;
            $baseCents = max(0, (int) round((float) ($useMainPrices ? $sale->main_total_price : $sale->total_price) * 100));
            $finalCents = max(0, (int) round((float) ($useMainPrices ? $sale->main_final_price : $sale->final_price) * 100));
            // Use the sale's frozen prices, including every discount actually applied at sale time.
            $discountCents = max($baseCents - $finalCents, 0);
            $discountPercent = $baseCents > 0 ? round($discountCents / $baseCents * 100, 6) : 0.0;
            $key = implode(':', [$sale->membership_plan_id, $cents, $baseCents, $finalCents]);
            if (! isset($lines[$key])) {
                $lines[$key] = [
                    'name' => $sale->membershipPlan?->name ?: '#'.$sale->membership_plan_id,
                    'quantity' => 0,
                    'unit_price_cents' => $discountCents > 0 ? $baseCents : $cents,
                    'discount_percent' => $discountPercent,
                    'amount_cents' => 0,
                ];
            }
            $lines[$key]['quantity']++;
            $lines[$key]['amount_cents'] += $cents;
        }

        if ($lines === []) {
            throw ValidationException::withMessages(['partner_id' => __('partner_sales.invoice_no_sales')]);
        }

        $settings = SaleContractSetting::where('gym_id', $partner->gym_id)->first();
        $defaults = $this->defaults($partner, $settings, $filters['end_date'],
            GymInvoiceProfile::find($partner->gym_id)?->details ?? [], PartnerInvoiceProfile::find($partner->id)?->details ?? []);
        $fields = array_replace($defaults, array_intersect_key($filters, $defaults));
        $fields['issued_on'] = $fields['issued_on'] ?: now()->toDateString();
        $fields['service_date'] = $fields['service_date'] ?: $filters['end_date'];

        return [
            'issued_on' => $fields['issued_on'],
            'fields' => $fields,
            'start_date' => $filters['start_date'],
            'end_date' => $filters['end_date'],
            'supplier' => [
                'name' => $fields['supplier_name'], 'tax_number' => $fields['supplier_tax_number'],
                'address' => $fields['supplier_address'], 'bank_details' => $fields['supplier_account_number'],
                'representative' => $fields['supplier_representative'],
            ],
            'recipient' => [
                'name' => $fields['recipient_name'], 'tax_number' => $fields['recipient_tax_number'],
                'address' => $fields['recipient_address'], 'bank_details' => $fields['recipient_account_number'],
                'representative' => $fields['recipient_representative'],
            ],
            'contract_number' => $fields['contract_number'],
            'lines' => array_values($lines),
            'total_cents' => array_sum(array_column($lines, 'amount_cents')),
            'filename' => 'partner-invoice-'.$partner->id.'-'.$filters['start_date'].'-'.$filters['end_date'].'.pdf',
        ];
    }

    public function download(array $invoice): Response
    {
        $options = new Options;
        $options->set('defaultFont', 'DejaVu Sans');
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $pdf = new Dompdf($options);
        $pdf->loadHtml(view('reports.partner-membership-invoice', ['invoice' => $invoice, 'fontMetrics' => $pdf->getFontMetrics()])->render(), 'UTF-8');
        $pdf->setPaper([0, 0, 595, 842]);
        $pdf->render();
        if ($pdf->getCanvas()->get_page_count() > 1) {
            $pdf->getCanvas()->page_text(280, 820, '{PAGE_NUM} / {PAGE_COUNT}', $pdf->getFontMetrics()->getFont('DejaVu Sans'), 7, [0.35, 0.35, 0.35]);
        }

        return response($pdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$invoice['filename'].'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
