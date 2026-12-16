<?php

namespace Tests\Feature;

use App\Services\Commercial\FinancialSettings;
use App\Services\Commercial\Phase7Gates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Phase7Schema;
use Tests\TestCase;

/**
 * Phase 7 must be deployable before any of it is approved: every setting falls back to the value the
 * pre-Phase-7 code already used, and a gate that is switched on without its approval refuses to run rather
 * than inventing a supplier identity, a currency or a numbering scheme.
 */
class Phase7FinancialSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate();
    }

    public function test_values_fall_back_to_the_configuration_the_system_already_used(): void
    {
        config([
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.invoice_issuer' => [
                'registered_office' => "C/O Cwa Lockkeepers Cottage,\nLondon, EN9 1FJ.",
                'company_number' => '13810836',
                'vat_number' => 'GB768987T',
            ],
        ]);

        $settings = new FinancialSettings();

        self::assertSame('Motonos Ltd', $settings->get('supplier.legal_name'));
        self::assertSame('13810836', $settings->get('supplier.company_number'));
        self::assertSame('GB768987T', $settings->get('supplier.vat_number'));
        self::assertSame('GBP', $settings->currency());
        self::assertSame('tax_exclusive', $settings->pricingMode());
        self::assertSame('manual', $settings->taxMode());
        self::assertSame('INV-{Y}-{SEQ:6}', $settings->numberPattern('invoice'));
        self::assertTrue($settings->vatRegistered());
    }

    public function test_a_saved_setting_wins_over_the_configuration_default(): void
    {
        config(['commercial_billing.merchant_name' => 'Motonos Ltd']);
        $settings = new FinancialSettings();

        $settings->put('supplier', ['legal_name' => 'Motonos Commercial Ltd', 'currency' => 'gbp'], 1, 'Approved at the December board review');

        self::assertSame('Motonos Commercial Ltd', $settings->get('supplier.legal_name'));
        self::assertSame('Motonos Ltd', $settings->get('supplier.trading_name'));
        self::assertSame('GBP', $settings->currency());
        self::assertSame(1, (int) DB::table('commercial_financial_settings')->where('key', 'supplier')->value('updated_by'));
        self::assertSame(1, DB::table('commercial_financial_settings')->count(), 'one row per group, not per key');
    }

    public function test_the_supplier_block_is_copied_onto_a_document_as_a_snapshot(): void
    {
        config([
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.invoice_issuer.vat_number' => null,
        ]);

        $snapshot = (new FinancialSettings())->supplierSnapshot();

        self::assertArrayHasKey('legal_name', $snapshot);
        self::assertArrayHasKey('vat_number', $snapshot);
        self::assertArrayHasKey('registered_address', $snapshot);
        self::assertSame('GBP', $snapshot['currency']);
        self::assertFalse($snapshot['vat_registered'], 'no VAT number has been approved yet');
        self::assertNull($snapshot['vat_number']);
    }

    public function test_a_vat_number_on_file_makes_the_supplier_look_registered(): void
    {
        config(['commercial_billing.invoice_issuer.vat_number' => 'GB768987T']);

        self::assertTrue((new FinancialSettings())->vatRegistered());
    }

    public function test_a_gate_stays_closed_until_its_approval_is_recorded(): void
    {
        config(['commercial_billing.phase7.documents' => true, 'commercial_billing.phase7.tax_enabled' => true]);
        $gates = new Phase7Gates(new FinancialSettings());

        // Numbering has defaults, so the documents gate can open without any saved row.
        self::assertTrue($gates->open('documents'));

        // Tax cannot open on its own: applying a rate is a decision, not a default.
        self::assertFalse($gates->open('tax_enabled'));
        self::assertContains('tax_policy.tax_configuration_approved', $gates->missing('tax_enabled'));

        try {
            $gates->require('tax_enabled', 'invoice INV-2026-000001');
            self::fail('An unapproved tax configuration must block VAT calculation.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertStringContainsString('tax_policy.tax_configuration_approved', $exception->getMessage());
            self::assertStringContainsString('invoice INV-2026-000001', $exception->getMessage());
        }
    }

    public function test_a_disabled_gate_reports_the_env_flag_instead_of_an_approval(): void
    {
        config(['commercial_billing.phase7.settlement_ledger' => false]);
        $gates = new Phase7Gates(new FinancialSettings());

        try {
            $gates->require('settlement_ledger', 'a Connect settlement');
            self::fail('A disabled gate must refuse to run.');
        } catch (HttpException $exception) {
            self::assertSame(503, $exception->getStatusCode());
            self::assertStringContainsString('COMMERCIAL_P7_SETTLEMENTS', $exception->getMessage());
        }
    }

    public function test_live_execution_never_happens_while_the_application_is_in_test_mode(): void
    {
        config(['commercial_billing.mode' => 'test', 'commercial_billing.enabled' => true]);
        $gates = new Phase7Gates(new FinancialSettings());

        $this->expectException(HttpException::class);
        $gates->requireLive('charging an invoice');
    }

    public function test_the_settings_table_can_be_created_without_touching_existing_data(): void
    {
        self::assertTrue(Schema::hasTable('commercial_financial_settings'));
        self::assertSame(0, DB::table('commercial_financial_settings')->count());
        self::assertSame([], (new FinancialSettings())->group('supplier'));
    }
}
