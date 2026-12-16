<?php

namespace Tests\Unit;

use App\Models\Commercial\FinancialLedgerEntry;
use App\Services\Commercial\FinancialLedgerService;
use Illuminate\Support\Facades\DB;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * One sign convention for every Phase 7 document: the receivable account is positive while a business owes
 * money and negative as it is settled, reversed or credited. Income, VAT and credit accounts are positive
 * when they grow. A sign error is the easiest way to make a statement disagree with a payment, so the
 * convention is asserted for each document type rather than left to the reader.
 */
class DocumentSignConventionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Phase7Schema::migrate();

        config([
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.phase7.invoice_ledger' => true,
        ]);
    }

    private function postMovement(string $key, string $account, int $sign, int $amount, string $documentType = 'invoice'): void
    {
        app(FinancialLedgerService::class)->postGroup($key, [[
            'idempotency_key' => $key,
            'business_id' => 40,
            'document_type' => $documentType,
            'document_id' => 1,
            'account' => $account,
            'sign' => $sign,
            'amount_minor' => $amount,
        ]]);
    }

    public function test_the_document_directions_follow_one_convention(): void
    {
        $expectations = [
            // group => [account, sign]
            'invoice:issued' => ['receivable', 1],
            'invoice:payment' => ['receivable', -1],
            'invoice:refund' => ['receivable', 1],
            'invoice:write_off' => ['receivable', -1],
            'credit_note:issued' => ['customer_credit', 1],
            'credit_note:applied' => ['receivable', -1],
            'debit_note:issued' => ['receivable', 1],
            'settlement:received' => ['settlement', 1],
            'adjustment:reversal' => ['subscription_revenue', -1],
        ];

        foreach ($expectations as $group => [$account, $sign]) {
            $this->postMovement($group, $account, $sign, 1000, explode(':', $group)[0]);
        }

        foreach ($expectations as $group => [$account, $sign]) {
            $row = DB::table('commercial_financial_ledger')->where('idempotency_key', $group)->first();
            self::assertNotFalse($row, "Missing movement for {$group}");
            self::assertSame($account, $row->account);
            self::assertSame($sign, (int) $row->sign, "{$group} must use sign {$sign}");
            self::assertSame(1000, (int) $row->amount_minor, 'amounts stay unsigned');
        }
    }

    public function test_an_entry_can_only_be_read_back_with_its_direction_applied(): void
    {
        $this->postMovement('invoice:45:issued', 'receivable', 1, 9000);
        $this->postMovement('invoice:45:settled', 'receivable', -1, 9000, 'payment');

        $entries = FinancialLedgerEntry::query()->orderBy('id')->get();

        self::assertSame(9000, $entries[0]->signedAmount());
        self::assertSame(-9000, $entries[1]->signedAmount());
        self::assertSame(0, array_sum(array_map(fn ($entry) => $entry->signedAmount(), $entries->all())));
        self::assertSame(0, app(FinancialLedgerService::class)->balance(40, 'receivable'));
    }
}
