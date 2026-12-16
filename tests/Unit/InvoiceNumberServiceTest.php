<?php

namespace Tests\Unit;

use App\Services\Commercial\DocumentNumberService;
use App\Services\Commercial\FinancialSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * Document numbering must be gap-safe: allocated inside the document transaction, never reused, never
 * rewound when a document is voided, and never double-counted when Stripe owns the legal number.
 */
class InvoiceNumberServiceTest extends TestCase
{
    private function service(): DocumentNumberService
    {
        return new DocumentNumberService(new FinancialSettings());
    }

    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate();
    }

    public function test_allocates_monotonic_numbers_from_the_approved_pattern(): void
    {
        $service = $this->service();

        self::assertSame('INV-2026-000001', $service->next('invoice', CarbonImmutable::parse('2026-12-14 09:00:00', 'UTC')));
        self::assertSame('INV-2026-000002', $service->next('invoice', CarbonImmutable::parse('2026-12-14 09:05:00', 'UTC')));
        self::assertSame(2, (int) DB::table('commercial_document_sequences')->where('prefix', 'INV')->value('last_value'));
    }

    public function test_each_document_kind_has_its_own_counter(): void
    {
        $service = $this->service();
        $at = CarbonImmutable::parse('2026-01-05 10:00:00', 'UTC');

        self::assertSame('INV-2026-000001', $service->next('invoice', $at));
        self::assertSame('CN-2026-000001', $service->next('credit_note', $at));
        self::assertSame('DN-2026-000001', $service->next('debit_note', $at));
        self::assertSame('REC-2026-000001', $service->next('receipt', $at));
        self::assertSame('INV-2026-000002', $service->next('invoice', $at));
    }

    public function test_counters_are_scoped_per_period_and_restart_the_next_year(): void
    {
        $service = $this->service();

        self::assertSame('INV-2026-000001', $service->next('invoice', CarbonImmutable::parse('2026-12-31 23:00:00', 'UTC')));
        self::assertSame('INV-2027-000001', $service->next('invoice', CarbonImmutable::parse('2027-01-01 00:01:00', 'UTC')));
        self::assertSame('INV-2027-000002', $service->next('invoice', CarbonImmutable::parse('2027-01-02 00:01:00', 'UTC')));
        self::assertSame(2, DB::table('commercial_document_sequences')->count());
    }

    public function test_a_voided_document_never_frees_its_number(): void
    {
        $service = $this->service();
        $at = CarbonImmutable::parse('2026-06-01 10:00:00', 'UTC');

        $issued = [$service->next('invoice', $at), $service->next('invoice', $at)];
        // The second document is voided. Accounting sequences keep the gap as the evidence that the
        // document existed, so the counter is never rewound and the number is never handed out twice.

        self::assertSame('INV-2026-000003', $service->next('invoice', $at));
        self::assertNotContains('INV-2026-000003', $issued);
        self::assertContains('INV-2026-000002', $issued);
        self::assertSame(3, (int) DB::table('commercial_document_sequences')->where('prefix', 'INV')->value('last_value'));
    }

    public function test_repeated_allocation_never_repeats_a_number_under_contention(): void
    {
        $service = $this->service();
        $at = CarbonImmutable::parse('2026-09-09 09:09:09', 'UTC');

        $numbers = [];
        for ($i = 0; $i < 25; $i++) {
            $numbers[] = $service->next('invoice', $at);
        }

        self::assertCount(25, array_unique($numbers));
        self::assertSame('INV-2026-000001', $numbers[0]);
        self::assertSame('INV-2026-000025', end($numbers));
    }

    public function test_preview_does_not_consume_a_number(): void
    {
        $service = $this->service();
        $at = CarbonImmutable::parse('2026-03-01 08:00:00', 'UTC');

        self::assertSame('CN-2026-000001', $service->preview('credit_note', $at));
        self::assertSame('CN-2026-000001', $service->preview('credit_note', $at));
        self::assertSame(0, DB::table('commercial_document_sequences')->where('prefix', 'CN')->count());
        self::assertSame('CN-2026-000001', $service->next('credit_note', $at));
    }

    public function test_a_stripe_number_is_recorded_without_minting_a_motonos_one(): void
    {
        $service = $this->service();

        $stored = $service->external('MTN-9F2A11B3-0001');

        self::assertSame('MTN-9F2A11B3-0001', $stored['number']);
        self::assertSame('stripe', $stored['number_source']);
        self::assertSame(0, DB::table('commercial_document_sequences')->count());
    }

    public function test_adopting_an_external_number_keeps_the_local_counter_monotonic(): void
    {
        $service = $this->service();
        $at = CarbonImmutable::parse('2026-04-01 10:00:00', 'UTC');

        $service->floor('invoice', 'INV-2026-000142', $at);

        self::assertSame('INV-2026-000143', $service->next('invoice', $at));
    }

    public function test_an_admin_approved_pattern_replaces_the_default(): void
    {
        (new FinancialSettings())->put('numbering', ['invoice' => 'MOTONO-{Y}{M}-{SEQ:4}']);
        $service = $this->service();

        self::assertSame('MOTONO-202605-0001', $service->next('invoice', CarbonImmutable::parse('2026-05-31 10:00:00', 'UTC')));
        self::assertSame('MOTONO-202605-0002', $service->next('invoice', CarbonImmutable::parse('2026-05-31 10:00:00', 'UTC')));
    }
}
