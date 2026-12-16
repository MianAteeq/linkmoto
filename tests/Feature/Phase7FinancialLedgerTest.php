<?php

namespace Tests\Feature;

use App\Services\Commercial\FinancialLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * The ledger is the proof behind every Phase 7 number, so these tests pin the four properties the rest of
 * the system relies on: a gate must be open to write, a replay posts once, a document cannot be pushed below
 * zero, and nothing can edit or delete what has already been posted.
 */
class Phase7FinancialLedgerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Phase7Schema::migrate();

        config([
            'commercial_billing.mode' => 'test',
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.phase7.invoice_ledger' => true,
        ]);
    }

    /** @return array<string, mixed> */
    private function invoiceIssuedGroup(int $invoiceId, int $businessId, int $net, int $vat): array
    {
        return [
            [
                'idempotency_key' => "invoice:{$invoiceId}:issued:receivable",
                'business_id' => $businessId,
                'invoice_id' => $invoiceId,
                'document_type' => 'invoice',
                'document_id' => $invoiceId,
                'account' => 'receivable',
                'sign' => 1,
                'amount_minor' => $net + $vat,
            ],
            [
                'idempotency_key' => "invoice:{$invoiceId}:issued:revenue",
                'business_id' => $businessId,
                'invoice_id' => $invoiceId,
                'document_type' => 'invoice',
                'document_id' => $invoiceId,
                'account' => 'subscription_revenue',
                'sign' => 1,
                'amount_minor' => $net,
            ],
            [
                'idempotency_key' => "invoice:{$invoiceId}:issued:vat",
                'business_id' => $businessId,
                'invoice_id' => $invoiceId,
                'document_type' => 'invoice',
                'document_id' => $invoiceId,
                'account' => 'vat_control',
                'sign' => 1,
                'amount_minor' => $vat,
                'tax_classification' => 'standard',
                'tax_rate_bps' => 2000,
            ],
        ];
    }

    private function paymentGroup(int $invoiceId, int $businessId, int $amount, string $suffix = 'paid'): array
    {
        return [
            'idempotency_key' => "invoice:{$invoiceId}:{$suffix}:receivable",
            'business_id' => $businessId,
            'invoice_id' => $invoiceId,
            'document_type' => 'payment',
            'document_id' => 1,
            'account' => 'receivable',
            'sign' => -1,
            'amount_minor' => $amount,
        ];
    }

    public function test_movement_is_refused_while_the_ledger_gate_is_off(): void
    {
        config(['commercial_billing.phase7.invoice_ledger' => false]);

        try {
            app(FinancialLedgerService::class)->postGroup('invoice:9:issued', $this->invoiceIssuedGroup(9, 3, 10000, 2000));
            self::fail('A closed gate must not allow a ledger movement.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertStringContainsString('invoice_ledger', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_financial_ledger')->count());
    }

    public function test_refusal_names_the_approval_that_is_still_outstanding(): void
    {
        config(['commercial_billing.merchant_name' => null]);

        try {
            app(FinancialLedgerService::class)->postGroup('invoice:9:issued', $this->invoiceIssuedGroup(9, 3, 10000, 2000));
            self::fail('An unapproved supplier identity must block the gate.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertStringContainsString('supplier.legal_name', $exception->getMessage());
        }
    }

    public function test_an_invoice_posts_one_balanced_movement_and_a_replay_adds_nothing(): void
    {
        $ledger = app(FinancialLedgerService::class);
        $group = $this->invoiceIssuedGroup(11, 3, 10000, 2000);

        $first = $ledger->postGroup('invoice:11:issued', $group);
        self::assertCount(3, $first);
        self::assertTrue($first[0]['created']);
        self::assertSame(3, DB::table('commercial_financial_ledger')->count());

        // The same document being processed again (webhook replay, retried job) must be a no-op.
        $second = $ledger->postGroup('invoice:11:issued', $group);
        self::assertCount(3, $second);
        self::assertFalse($second[0]['created']);
        self::assertSame(3, DB::table('commercial_financial_ledger')->count());
        self::assertSame(12000, $ledger->balance(3, 'receivable'));
        self::assertSame(10000, $ledger->balance(3, 'subscription_revenue'));
        self::assertSame(2000, $ledger->balance(3, 'vat_control'));
    }

    public function test_a_document_can_be_settled_to_zero_but_never_below(): void
    {
        $ledger = app(FinancialLedgerService::class);
        $ledger->postGroup('invoice:12:issued', $this->invoiceIssuedGroup(12, 4, 10000, 2000));

        $ledger->postGroup('invoice:12:paid', [$this->paymentGroup(12, 4, 12000)]);
        self::assertSame(0, $ledger->balance(4, 'receivable'));

        try {
            $ledger->postGroup('invoice:12:paid-again', [$this->paymentGroup(12, 4, 100, 'second')]);
            self::fail('An over-applied payment must be rejected.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('negative amount', $exception->getMessage());
        }

        // The rejected group wrote nothing, not even its leading entries.
        self::assertSame(4, DB::table('commercial_financial_ledger')->count());
    }

    public function test_amounts_are_unsigned_and_direction_only_lives_in_the_sign(): void
    {
        $ledger = app(FinancialLedgerService::class);
        $ledger->postGroup('invoice:13:issued', $this->invoiceIssuedGroup(13, 5, 5000, 1000));
        $ledger->postGroup('invoice:13:partial', [$this->paymentGroup(13, 5, 2000, 'partial')]);

        $entry = DB::table('commercial_financial_ledger')
            ->where('idempotency_key', 'invoice:13:partial:receivable')->first();

        self::assertSame(2000, (int) $entry->amount_minor);
        self::assertSame(-1, (int) $entry->sign);
        self::assertSame(-2000, (int) $entry->amount_minor * (int) $entry->sign);

        $this->expectException(\InvalidArgumentException::class);
        $ledger->postGroup('invoice:13:negative', [[
            'business_id' => 5,
            'invoice_id' => 13,
            'document_type' => 'payment',
            'account' => 'receivable',
            'amount_minor' => -2000,
        ]]);
    }

    public function test_the_ledger_exposes_no_way_to_edit_or_delete_history(): void
    {
        self::assertFalse(Schema::hasColumn('commercial_financial_ledger', 'updated_at'));

        $writable = array_map(
            fn (\ReflectionMethod $method) => strtolower($method->getName()),
            (new ReflectionClass(FinancialLedgerService::class))->getMethods()
        );

        foreach (['update', 'delete', 'remove', 'void', 'edit', 'truncate', 'revert'] as $forbidden) {
            self::assertNotContains($forbidden, $writable, "The ledger service must not offer {$forbidden}().");
        }

        $ledger = app(FinancialLedgerService::class);
        $ledger->postGroup('invoice:14:issued', $this->invoiceIssuedGroup(14, 6, 1000, 200));
        $before = DB::table('commercial_financial_ledger')->orderBy('id')->pluck('id')->all();

        $ledger->postGroup('invoice:14:correction', [[
            'idempotency_key' => 'invoice:14:correction:receivable',
            'business_id' => 6,
            'invoice_id' => 14,
            'document_type' => 'credit_note',
            'document_id' => 1,
            'account' => 'receivable',
            'sign' => -1,
            'amount_minor' => 1200,
        ]]);

        // A correction is an opposing entry: the original rows are untouched and still present.
        $after = DB::table('commercial_financial_ledger')->orderBy('id')->pluck('id')->all();
        self::assertSame($before, array_slice($after, 0, count($before)));
        self::assertSame(4, count($after));
    }
}
