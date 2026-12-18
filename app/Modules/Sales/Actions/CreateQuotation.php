<?php

declare(strict_types=1);

namespace App\Modules\Sales\Actions;

use App\Exceptions\BusinessRuleException;
use App\Exceptions\NotFoundException;
use App\Models\Item;
use App\Models\NumberSequence;
use App\Models\Party;
use App\Models\Quotation;
use App\Models\QuotationLine;
use App\Models\TaxRuleVersion;
use App\Modules\Sales\Domain\DeliveryType;
use App\Modules\Sales\Domain\QuotationStatus;
use App\Shared\Audit\AuditWriter;
use App\Shared\Company\CompanyContext;
use App\Shared\Outbox\OutboxWriter;
use App\Shared\Permissions\PermissionChecker;
use App\Shared\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * POST /api/v1/quotations — create a quotation (any number of lines).
 */
final class CreateQuotation
{
    public function __construct(
        private readonly CompanyContext $companyContext,
        private readonly PermissionChecker $permissionChecker,
        private readonly AuditWriter $auditWriter,
        private readonly OutboxWriter $outboxWriter,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function execute(array $data): array
    {
        $actorId = $this->companyContext->userId();
        $this->permissionChecker->assertCan($actorId, 'sales.quotes.manage');

        $companyId = $this->companyContext->companyId();
        $customerId = (string) ($data['customerId'] ?? '');
        $quotationDate = (string) ($data['quotationDate'] ?? $data['date'] ?? '');
        $rawLines = $data['lines'] ?? [];

        if ($customerId === '') {
            throw new BusinessRuleException('customerId is required.');
        }
        if ($quotationDate === '' || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $quotationDate)) {
            throw new BusinessRuleException('quotationDate must be YYYY-MM-DD.');
        }
        if (! is_array($rawLines) || $rawLines === []) {
            throw new BusinessRuleException('At least one quotation line is required.');
        }

        $customer = Party::query()
            ->where('company_id', $companyId)
            ->where('id', $customerId)
            ->where('party_type', 'customer')
            ->where('is_active', true)
            ->first();
        if ($customer === null) {
            throw new NotFoundException('Customer not found.');
        }

        $currency = strtoupper((string) ($data['currency'] ?? $customer->currency ?? 'GHS'));
        $discountPercent = isset($data['discountPercent']) ? (float) $data['discountPercent'] : 0.0;
        if ($discountPercent < 0 || $discountPercent > 100) {
            throw new BusinessRuleException('discountPercent must be between 0 and 100.');
        }

        $channel = isset($data['salesChannel']) ? strtolower((string) $data['salesChannel']) : null;
        if ($channel !== null && ! in_array($channel, ['wholesale', 'retail', 'walk_in'], true)) {
            throw new BusinessRuleException('salesChannel must be wholesale, retail or walk_in.');
        }
        if ($channel === null) {
            $customer = \App\Models\Party::query()->find($customerId);
            $channel = $customer?->sales_channel;
        }
        $validUntil = isset($data['validUntil']) ? (string) $data['validUntil'] : null;
        if ($validUntil === null || $validUntil === '') {
            $validUntil = date('Y-m-d', strtotime($quotationDate.' +30 days'));
        }
        $terms = isset($data['termsAndConditions']) ? trim((string) $data['termsAndConditions']) : null;
        $memo = isset($data['memo']) ? trim((string) $data['memo']) : null;
        $deliveryType = DeliveryType::normalise(isset($data['deliveryType']) ? (string) $data['deliveryType'] : null);
        if (! DeliveryType::isKnown($deliveryType)) {
            throw new BusinessRuleException('deliveryType must be one of: '.implode(', ', DeliveryType::ALL).'.');
        }
        $deliveryLocation = isset($data['deliveryLocation']) ? trim((string) $data['deliveryLocation']) : null;
        $supplierQuoteRef = isset($data['supplierQuoteRef']) ? trim((string) $data['supplierQuoteRef']) : null;
        if ($supplierQuoteRef === null || $supplierQuoteRef === '') {
            $supplierQuoteRef = $this->nextNumber($companyId, $quotationDate, 'supplier_quote');
        }
        $requestId = $this->companyContext->requestId();
        $resolved = $this->resolveTaxRates($companyId, $quotationDate);
        $taxRates = $resolved['rates'];
        $taxRates['versionId'] = $resolved['versionId'];
        $taxRates['effectiveFrom'] = $resolved['effectiveFrom'];
        $taxRates['missing'] = $resolved['missing'];
        $combinedTaxRate = $taxRates['vat'] + $taxRates['nhil'] + $taxRates['getfund'];

        return DB::transaction(function () use (
            $companyId,
            $customerId,
            $quotationDate,
            $validUntil,
            $rawLines,
            $currency,
            $discountPercent,
            $memo,
            $terms,
            $deliveryLocation,
            $deliveryType,
            $supplierQuoteRef,
            $actorId,
            $requestId,
            $combinedTaxRate,
            $taxRates,
            $resolved,
            $channel,
        ) {
            $quotationId = Uuid::v7();
            $quotationNo = $this->nextNumber($companyId, $quotationDate, 'quotation');

            $headerNet = 0;
            $headerTax = 0;
            $lineRows = [];

            foreach ($rawLines as $index => $raw) {
                if (! is_array($raw)) {
                    throw new BusinessRuleException("Line {$index} is invalid.");
                }
                $itemId = isset($raw['itemId']) ? (string) $raw['itemId'] : null;
                $description = trim((string) ($raw['description'] ?? ''));
                $qty = (string) ($raw['qty'] ?? '');
                $unitPrice = (int) ($raw['unitPriceMinor'] ?? $raw['unit_price_minor'] ?? 0);
                if ($unitPrice === 0 && $itemId) {
                    $item = \App\Models\Item::query()->find($itemId);
                    if ($item !== null) {
                        $unitPrice = match ($channel) {
                            'wholesale' => (int) ($item->wholesale_price_minor ?? $item->list_price_minor),
                            'retail' => (int) ($item->retail_price_minor ?? $item->list_price_minor),
                            default => (int) $item->list_price_minor,
                        };
                    }
                }
                $unit = (string) ($raw['unit'] ?? 'pcs');

                if ($qty === '' || ! is_numeric($qty) || (float) $qty <= 0) {
                    throw new BusinessRuleException("Line {$index}: qty must be positive.");
                }
                if ($unitPrice < 0) {
                    throw new BusinessRuleException("Line {$index}: unitPriceMinor cannot be negative.");
                }

                if ($itemId !== null && $itemId !== '') {
                    $item = Item::query()
                        ->where('company_id', $companyId)
                        ->where('id', $itemId)
                        ->where('is_active', true)
                        ->first();
                    if ($item === null) {
                        throw new NotFoundException("Item not found for line {$index}.");
                    }
                    if ($description === '') {
                        $description = (string) $item->name;
                    }
                } elseif ($description === '') {
                    throw new BusinessRuleException("Line {$index}: description is required when itemId is omitted.");
                }

                $lineDiscount = (float) ($raw['discountPercent'] ?? $raw['discount_percent'] ?? 0);
                if ($lineDiscount < 0 || $lineDiscount > 100) {
                    throw new BusinessRuleException("Line {$index}: discountPercent must be between 0 and 100.");
                }

                $isWalkIn = $channel === 'walk_in';
                if ($isWalkIn) {
                    // Tax-inclusive: unit price already contains tax.
                    $gross = (int) round((float) $qty * $unitPrice * (1 - $lineDiscount / 100));
                    $net = $combinedTaxRate > 0
                        ? (int) round($gross / (1 + $combinedTaxRate))
                        : $gross;
                    $tax = $gross - $net;
                } else {
                    $net = (int) round((float) $qty * $unitPrice * (1 - $lineDiscount / 100));
                    $tax = (int) round($net * $combinedTaxRate);
                    $gross = $net + $tax;
                }
                $headerNet += $net;
                $headerTax += $tax;

                $lineRows[] = [
                    'id' => Uuid::v7(),
                    'company_id' => $companyId,
                    'quotation_id' => $quotationId,
                    'line_no' => $index + 1,
                    'item_id' => $itemId ?: null,
                    'to_order' => (bool) ($raw['toOrder'] ?? ($itemId === null || $itemId === '')),
                    'description' => $description,
                    'qty' => $qty,
                    'unit' => $unit,
                    'unit_price_minor' => $unitPrice,
                    'discount_percent' => $lineDiscount,
                    'net_minor' => $net,
                    'tax_minor' => $tax,
                    'gross_minor' => $gross,
                ];
            }

            $isWalkIn = $channel === 'walk_in';
            if ($isWalkIn) {
                $discountedGross = (int) round($headerNet + $headerTax) * (1 - $discountPercent / 100);
                $discountedNet = $combinedTaxRate > 0
                    ? (int) round($discountedGross / (1 + $combinedTaxRate))
                    : (int) $discountedGross;
                $discountedTax = (int) $discountedGross - $discountedNet;
                $discountedGross = $discountedNet + $discountedTax;
            } else {
                $discountedNet = (int) round($headerNet * (1 - $discountPercent / 100));
                $discountedTax = (int) round($discountedNet * $combinedTaxRate);
                $discountedGross = $discountedNet + $discountedTax;
            }

            $quotation = new Quotation;
            $quotation->fill([
                'id' => $quotationId,
                'company_id' => $companyId,
                'quotation_no' => $quotationNo,
                'customer_id' => $customerId,
                'sales_channel' => $channel,
                'quotation_date' => $quotationDate,
                'valid_until' => $validUntil,
                'currency' => $currency,
                'discount_percent' => $discountPercent,
                'discount_status' => $discountPercent > 0 ? 'pending' : 'none',
                'status' => QuotationStatus::DRAFT,
                'net_minor' => $discountedNet,
                'tax_total_minor' => $discountedTax,
                'gross_minor' => $discountedGross,
                'tax_rule_version_id' => $resolved['versionId'],
                'tax_snapshot' => $taxRates,
                'memo' => $memo,
                'terms_and_conditions' => $terms !== '' ? $terms : null,
                'delivery_location' => $deliveryLocation !== '' ? $deliveryLocation : null,
                'delivery_type' => $deliveryType,
                'supplier_quote_ref' => $supplierQuoteRef !== '' ? $supplierQuoteRef : null,
                'created_by' => $actorId,
                'request_id' => $requestId,
            ]);
            $quotation->save();

            foreach ($lineRows as $row) {
                $line = new QuotationLine;
                $line->fill($row);
                $line->save();
            }

            $this->auditWriter->write(
                action: 'quotation.created',
                entityType: 'quotation',
                entityId: $quotationId,
                detail: [
                    'quotationNo' => $quotationNo,
                    'customerId' => $customerId,
                    'discountPercent' => $discountPercent,
                    'grossMinor' => $discountedGross,
                    'lineCount' => count($lineRows),
                ],
                actorId: $actorId,
            );

            $this->outboxWriter->record([
                'aggregate_type' => 'quotation',
                'aggregate_id' => $quotationId,
                'event_type' => 'quotation.created',
                'payload' => [
                    'quotationId' => $quotationId,
                    'quotationNo' => $quotationNo,
                    'customerId' => $customerId,
                ],
            ]);

            return $this->toArray(Quotation::query()->with('lines.item')->findOrFail($quotationId));
        });
    }

    /**
     * @return array{vat: float, nhil: float, getfund: float}
     */
    private function resolveTaxRates(string $companyId, string $date): array
    {
        $defaults = ['vat' => 0.15, 'nhil' => 0.025, 'getfund' => 0.025];
        $rule = TaxRuleVersion::query()
            ->where('company_id', $companyId)
            ->where('effective_from', '<=', $date)
            ->where('is_active', true)
            ->orderByDesc('effective_from')
            ->first();

        if ($rule === null) {
            return $defaults;
        }

        $components = is_array($rule->components) ? $rule->components : [];
        $pick = static function (array $c, string $key, float $fallback): float {
            if (isset($c[$key]) && is_numeric($c[$key])) {
                $v = (float) $c[$key];

                return $v > 1 ? $v / 100.0 : $v;
            }

            return $fallback;
        };

        // COVID levy is no longer applicable. Omit it from the snapshot.
        return [
            'vat' => $pick($components, 'vat', $defaults['vat']),
            'nhil' => $pick($components, 'nhil', $defaults['nhil']),
            'getfund' => $pick($components, 'getfund', $defaults['getfund']),
        ];
    }

    /**
     * @return array{versionId: ?string, effectiveFrom: ?string, rates: array{vat: float, nhil: float, getfund: float}, missing: bool}
     */
    private function resolveTaxRates(string $companyId, string $date): array
    {
        $defaults = ['vat' => 0.15, 'nhil' => 0.025, 'getfund' => 0.025];
        $rule = \App\Models\TaxRuleVersion::query()
            ->where('company_id', $companyId)
            ->where('effective_from', '<=', $date)
            ->where('is_active', true)
            ->orderByDesc('effective_from')
            ->first();

        if ($rule === null) {
            return [
                'versionId' => null,
                'effectiveFrom' => null,
                'rates' => $defaults,
                'missing' => true,
            ];
        }

        $components = is_array($rule->components) ? $rule->components : [];
        $pick = static function (array $c, string $key, float $fallback): float {
            if (isset($c[$key]) && is_numeric($c[$key])) {
                $v = (float) $c[$key];

                return $v > 1 ? $v / 100.0 : $v;
            }

            return $fallback;
        };

        return [
            'versionId' => (string) $rule->id,
            'effectiveFrom' => $rule->effective_from?->format('Y-m-d'),
            'rates' => [
                'vat' => $pick($components, 'vat', $defaults['vat']),
                'nhil' => $pick($components, 'nhil', $defaults['nhil']),
                'getfund' => $pick($components, 'getfund', $defaults['getfund']),
            ],
            'missing' => false,
        ];
    }

    private function nextNumber(string $companyId, string $date, string $docType): string
    {
        $year = substr($date, 0, 4);
        $seq = NumberSequence::query()
            ->where('company_id', $companyId)
            ->where('doc_type', $docType)
            ->where('fiscal_year', $year)
            ->lockForUpdate()
            ->first();

        if ($seq === null) {
            $seq = new NumberSequence;
            $seq->id = Uuid::v7();
            $seq->company_id = $companyId;
            $seq->doc_type = $docType;
            $seq->fiscal_year = $year;
            $seq->next_value = 1;
            $seq->prefix = $docType === 'supplier_quote' ? 'SUP' : 'QT';
            $seq->save();
        }

        $value = $seq->next_value;
        $seq->next_value = $value + 1;
        $seq->save();

        $prefix = $seq->prefix ?: ($docType === 'supplier_quote' ? 'SUP' : 'QT');

        return sprintf('%s-%s-%05d', $prefix, $year, $value);
    }

    /**
     * @return array<string, mixed>
     */
    private function toArray(Quotation $quotation): array
    {
        return [
            'id' => $quotation->id,
            'quotationNo' => $quotation->quotation_no,
            'customerId' => $quotation->customer_id,
            'salesChannel' => $quotation->sales_channel,
            'quotationDate' => $quotation->quotation_date?->format('Y-m-d'),
            'validUntil' => $quotation->valid_until?->format('Y-m-d'),
            'currency' => $quotation->currency,
            'status' => $quotation->status,
            'discountPercent' => (float) $quotation->discount_percent,
            'taxVersionId' => $quotation->tax_rule_version_id,
            'taxSnapshot' => $quotation->tax_snapshot,
            'netMinor' => $quotation->net_minor,
            'taxTotalMinor' => $quotation->tax_total_minor,
            'grossMinor' => $quotation->gross_minor,
            'memo' => $quotation->memo,
            'termsAndConditions' => $quotation->terms_and_conditions,
            'deliveryLocation' => $quotation->delivery_location,
            'deliveryType' => $quotation->delivery_type,
            'supplierQuoteRef' => $quotation->supplier_quote_ref,
            'convertedSalesOrderId' => $quotation->converted_sales_order_id,
            'lines' => $quotation->lines->map(static fn (QuotationLine $l) => [
                'id' => $l->id,
                'lineNo' => $l->line_no,
                'itemId' => $l->item_id,
                'sku' => $l->item?->sku,
                'imageUrl' => $l->item?->image_url,
                'toOrder' => (bool) $l->to_order,
                'description' => $l->description,
                'qty' => (string) $l->qty,
                'unit' => $l->unit,
                'unitPriceMinor' => $l->unit_price_minor,
                'netMinor' => $l->net_minor,
                'taxMinor' => $l->tax_minor,
                'grossMinor' => $l->gross_minor,
            ])->all(),
            'createdAt' => $quotation->created_at?->toIso8601String(),
        ];
    }
}
