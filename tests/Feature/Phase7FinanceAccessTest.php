<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Phase7Schema;
use Tests\TestCase;
use Throwable;

/**
 * Who may reach the Phase 7 money surface, and who may not.
 *
 * Six properties are protected here, and all of them are the kind that fail silently in production: an unauthenticated
 * request that renders a page instead of redirecting; a permission that lets someone read a register but not act on
 * it, and the reverse (holding the approval permission but not the request permission, so the queue is invisible);
 * requesting an adjustment being mistaken for approving one; a business account reaching the admin panel at all; one
 * business reading another business's invoice, credit note, debit note, refund or receipt; and a business-side surface
 * that could quietly change a document.
 *
 * Nothing here asserts a rendered figure - that is `Phase7AdminPagesTest`. This file is about status codes, because a
 * permission defect is exactly that: a number that should be 403, 404 or 503 and is not.
 */
class Phase7FinanceAccessTest extends TestCase
{
    private const MINE = 714;
    private const OTHER = 715;
    private const ADMIN = 1;

    /** The permission every admin finance route is gated on, taken from the routing table itself. */
    private const ROUTES = [
        'admin.finance.overview' => 'Finance Overview',
        'admin.finance.invoices.index' => 'Commercial Invoices',
        'admin.finance.payments.index' => 'Payments',
        'admin.finance.statements.index' => 'Statements',
        'admin.finance.credit-notes.index' => 'Credit Notes',
        'admin.finance.debit-notes.index' => 'Debit Notes',
        'admin.finance.refunds.index' => 'Refunds',
        'admin.finance.adjustments' => 'Adjustment Request',
        'admin.finance.vat-reports' => 'VAT Configuration',
        'admin.finance.settings' => 'VAT Configuration',
        'admin.finance.reconciliation' => 'Reconciliation',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Phase7Schema::migrate();

        config([
            'commercial_billing.merchant_name' => 'Motonos Ltd',
            'commercial_billing.mode' => 'test',
            'commercial_billing.enabled' => false,
            // Every gate starts closed here: this file is about who may ask, not about what is approved yet.
            'commercial_billing.phase7.invoice_ledger' => false,
            'commercial_billing.phase7.tax_enabled' => false,
            'commercial_billing.phase7.documents' => false,
            'commercial_billing.phase7.settlement_ledger' => false,
            'commercial_billing.phase7.auto_collect' => false,
            'commercial_billing.phase7.mid_period_prorate' => false,
        ]);

        Schema::create('admins', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });
        Schema::create('permissions', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('roles', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name');
            $table->string('guard_name');
            $table->timestamps();
        });
        Schema::create('model_has_permissions', function (Blueprint $table) {
            $table->unsignedInteger('permission_id');
            $table->string('model_type');
            $table->unsignedInteger('model_id');
        });
        Schema::create('model_has_roles', function (Blueprint $table) {
            $table->unsignedInteger('role_id');
            $table->string('model_type');
            $table->unsignedInteger('model_id');
        });
        Schema::create('role_has_permissions', function (Blueprint $table) {
            $table->unsignedInteger('permission_id');
            $table->unsignedInteger('role_id');
        });

        // The two columns StripeBilling::approvedOwner() reads, which the Phase 7 helper does not need.
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('vender_id')->default(0);
            $table->string('application_status')->default('ACCEPTED');
        });

        DB::table('admins')->insert([
            'id' => self::ADMIN, 'name' => 'Finance Admin', 'email' => 'admin@example.test',
            'password' => 'secret', 'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([self::MINE, self::OTHER] as $id) {
            DB::table('users')->insert([
                'id' => $id, 'name' => 'Business ' . $id, 'email' => 'b' . $id . '@example.test',
                'vender_id' => 0, 'application_status' => 'ACCEPTED', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    // ---------------------------------------------------------------- helpers

    /** @param array<int, string> $names */
    private function grant(array $names): void
    {
        foreach ($names as $name) {
            $id = DB::table('permissions')->where('name', $name)->where('guard_name', 'admin')->value('id');
            if ($id === null) {
                $id = DB::table('permissions')->insertGetId([
                    'name' => $name, 'guard_name' => 'admin', 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            DB::table('model_has_permissions')->insertOrIgnore([
                'permission_id' => (int) $id, 'model_type' => Admin::class, 'model_id' => self::ADMIN,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function actingAsAdmin(): void
    {
        // Always a fresh instance: actingAs() binds one model object for the whole test and Spatie memoises the
        // permissions relation on it, so a grant or revoke made after the first request would stay invisible.
        $this->actingAs(Admin::find(self::ADMIN), 'admin');
    }

    /** Strip every grant, so the next assertion proves the permission did the work and not the previous one. */
    private function revoke(): void
    {
        DB::table('model_has_permissions')->where('model_id', self::ADMIN)->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** The message behind an aborted response. A 503 page renders Laravel's generic text, never the abort reason. */
    private function abortMessage($response): string
    {
        $exception = $response->exception instanceof Throwable ? $response->exception : null;

        return (string) ($exception ? $exception->getMessage() : '');
    }

    /** A document row owned by one business. Only the ownership matters to these tests. */
    private function owned(string $table, int $business, array $overrides = []): int
    {
        // Numbers and Stripe identifiers carry unique constraints, so every inserted row needs its own reference.
        $tag = uniqid('p7', true);
        $columns = [
            'commercial_subscription_invoices' => [
                'business_subscription_id' => 1, 'business_id' => $business, 'stripe_invoice_id' => 'in_' . $tag,
                'number' => 'MTN-' . $table . '-' . $business . '-' . $tag, 'currency' => 'GBP', 'subtotal_minor' => 11600,
                'tax_minor' => 2320, 'total_minor' => 13920, 'paid_minor' => 0, 'remaining_minor' => 13920, 'status' => 'open',
            ],
            'commercial_credit_notes' => [
                'business_id' => $business, 'number' => 'CN-' . $tag, 'reason' => 'adjustment', 'currency' => 'GBP',
                'net_minor' => 1600, 'tax_minor' => 320, 'total_minor' => 1920, 'status' => 'issued', 'settlement_method' => 'provide_credit',
            ],
            'commercial_debit_notes' => [
                'business_id' => $business, 'number' => 'DN-' . $tag, 'reason' => 'incorrect_charge', 'currency' => 'GBP',
                'net_minor' => 2500, 'tax_minor' => 500, 'total_minor' => 3000, 'status' => 'issued',
            ],
            'commercial_payment_transactions' => [
                'business_id' => $business, 'transaction_type' => 'payment', 'number' => 'RC-' . $tag, 'status' => 'succeeded',
                'currency' => 'GBP', 'amount_minor' => 9600, 'stripe_charge_id' => 'ch_' . $tag, 'processed_at' => now(),
            ],
        ][$table];

        // Overrides first: PHP's array union keeps the left operand, and every caller here exists to change the default status.
        return (int) DB::table($table)->insertGetId($overrides + $columns + ['created_at' => now(), 'updated_at' => now()]);
    }

    // ---------------------------------------------------------------- 1. authentication

    public function test_anonymous_visitor_is_sent_to_the_admin_login_from_every_finance_page(): void
    {
        foreach (self::ROUTES as $route => $permission) {
            $this->get(route($route))->assertRedirect(route('admin.login'));
        }

        // The write routes behave the same way; nobody reaches a POST by guessing a URL while logged out.
        $this->post(route('admin.finance.adjustments.decide'), ['type' => 'credit_note', 'id' => 1, 'action' => 'approve'])
            ->assertRedirect(route('admin.login'));
        $this->get(route('admin.finance.invoices.export'))->assertRedirect(route('admin.login'));
    }

    // ---------------------------------------------------------------- 2. one permission per surface

    public function test_each_finance_surface_needs_its_own_permission(): void
    {
        $this->actingAsAdmin();
        // Authenticated, but entitled to nothing: every page is a 403 rather than an empty page or a 500.
        foreach (self::ROUTES as $route => $permission) {
            $this->get(route($route))->assertForbidden();
        }

        foreach (self::ROUTES as $route => $permission) {
            $this->revoke();
            $this->grant([$permission]);
            $this->actingAsAdmin();

            // 503 is allowed: a page may render and then admit that a gate is closed. What it may not do is answer
            // someone who was never entitled to ask.
            $status = $this->get(route($route))->getStatusCode();
            $this->assertTrue(in_array($status, [200, 503], true), "{$route} answered {$status} to an admin holding only '{$permission}'");

            // One permission does not open the section: a neighbour is still closed.
            $neighbour = $permission === 'Finance Overview' ? 'admin.finance.settings' : 'admin.finance.overview';
            $this->get(route($neighbour))->assertForbidden();
        }

        $this->revoke();
    }

    // ---------------------------------------------------------------- 3. request is not approve

    public function test_asking_for_an_adjustment_does_not_authorise_approving_one(): void
    {
        $this->actingAsAdmin();
        $this->grant(['Adjustment Request', 'Credit Notes']);
        $this->actingAsAdmin();

        // Raised by a second account (admin #2, who need not exist for this row) so the self-approval guard stays
        // silent and the refusal under test is the missing permission, not the same-account rule.
        $note = $this->owned('commercial_credit_notes', self::MINE, ['status' => 'pending_approval', 'requested_by' => 2]);

        // The queue is readable with the request permission, and the approval is refused by the controller rather
        // than by the route, because both decisions are posted from the same page.
        $this->get(route('admin.finance.adjustments'))->assertOk();
        $this->from(route('admin.finance.adjustments'))
            ->post(route('admin.finance.adjustments.decide'), [
                'type' => 'credit_note', 'id' => $note, 'action' => 'approve', 'reason' => 'Approved by the raiser.',
            ])
            ->assertForbidden();

        // The reverse: the approval permission alone cannot even open the queue it is meant to work through.
        $this->revoke();
        $this->grant(['Adjustment Approve']);
        $this->actingAsAdmin();
        $this->get(route('admin.finance.adjustments'))->assertForbidden();

        // And a document page refuses an approver who never held the request half either. 'Credit Notes' is what the
        // route asks for; the refusal under test comes from the actor, one layer deeper. The documents gate is opened
        // here on purpose: the service checks the gate before it checks the person, so a closed gate would answer 503
        // and this assertion would prove nothing about permissions. The revoke is what clears block 2's 'Adjustment
        // Approve'; without it the same account would still hold the approval right and the POST would legitimately succeed.
        config(['commercial_billing.phase7.documents' => true]);
        $this->revoke();
        $this->grant(['Adjustment Request', 'Credit Notes']);
        $this->actingAsAdmin();
        $this->from(route('admin.finance.credit-notes.show', $note))
            ->post(route('admin.finance.credit-notes.approve', $note), ['reason' => 'Second try.'])
            ->assertRedirect(route('admin.finance.credit-notes.show', $note))
            ->assertSessionHas('error', fn ($message) => str_contains((string) $message, "may not 'Adjustment Approve' a credit_note"));
    }

    public function test_a_closed_gate_refusal_names_the_flag_an_operator_has_to_set(): void
    {
        $this->actingAsAdmin();
        $this->grant(['Adjustment Request', 'Adjustment Approve', 'Credit Notes', 'Financial Reports', 'Statements']);
        $this->actingAsAdmin();

        $note = $this->owned('commercial_credit_notes', self::MINE, ['status' => 'pending_approval', 'requested_by' => self::ADMIN]);
        $this->from(route('admin.finance.adjustments'))
            ->post(route('admin.finance.adjustments.decide'), [
                'type' => 'credit_note', 'id' => $note, 'action' => 'approve', 'reason' => 'Gate is closed.',
            ])
            ->assertRedirect(route('admin.finance.adjustments'))
            ->assertSessionHas('error', fn ($message) => str_contains((string) $message, 'COMMERCIAL_P7_DOCUMENTS'));

        // An empty refusal would send the operator to the wrong screen, so the sentence must not be blank.
        $this->assertStringNotContainsString('Missing approval: .', (string) session('error'));

        // The business side refuses the same way: a 503 that says what is missing. The flag travels with the
        // HttpException rather than with the generic error page Laravel renders for it.
        app('auth')->forgetGuards();
        $this->actingAs(User::find(self::MINE), 'web');
        $refused = $this->get(route('vender.commercial.statement.pdf'));
        $refused->assertStatus(503);
        $this->assertStringContainsString('COMMERCIAL_P7_DOCUMENTS', $this->abortMessage($refused));
    }

    // ---------------------------------------------------------------- 4. guards do not mix

    public function test_a_signed_in_business_is_not_an_admin(): void
    {
        $this->grant(['Finance Overview', 'Commercial Invoices', 'Statements']);
        $this->actingAs(User::find(self::MINE), 'web');

        // The business account holds no admin permission, and the admin guard has no user: it is redirected to the
        // admin login rather than being shown a 403 that leaks the shape of the panel.
        foreach (self::ROUTES as $route => $permission) {
            $this->get(route($route))->assertRedirect(route('admin.login'));
        }

        // The other direction still works: an admin is not a business, and cannot read a portal statement. The
        // guards are dropped first, or the business session from the previous half of this test would answer.
        app('auth')->forgetGuards();
        $this->actingAsAdmin();
        $this->get(route('vender.commercial.statement.index'))->assertRedirect(route('website.vendor.login'));
    }

    // ---------------------------------------------------------------- 5. ownership

    public function test_one_business_cannot_read_another_business_document(): void
    {
        $invoice = $this->owned('commercial_subscription_invoices', self::OTHER);
        $credit = $this->owned('commercial_credit_notes', self::OTHER);
        $debit = $this->owned('commercial_debit_notes', self::OTHER);
        $refund = $this->owned('commercial_payment_transactions', self::OTHER, ['transaction_type' => 'refund', 'stripe_charge_id' => 'ch_refund_other']);
        $receipt = $this->owned('commercial_payment_transactions', self::OTHER);
        $foreignInvoice = $this->owned('commercial_subscription_invoices', self::OTHER, ['stripe_invoice_id' => 'in_second', 'number' => 'MTN-SECOND']);

        $this->actingAs(User::find(self::MINE), 'web');

        $this->get(route('vender.commercial.documents.show', ['type' => 'invoice', 'document' => $invoice]))->assertNotFound();
        $this->get(route('vender.commercial.documents.show', ['type' => 'credit_note', 'document' => $credit]))->assertNotFound();
        $this->get(route('vender.commercial.documents.show', ['type' => 'debit_note', 'document' => $debit]))->assertNotFound();
        $this->get(route('vender.commercial.documents.show', ['type' => 'refund', 'document' => $refund]))->assertNotFound();
        $this->get(route('vender.commercial.invoice.show', $foreignInvoice))->assertNotFound();
        $this->get(route('vender.commercial.invoice.receipt', $receipt))->assertNotFound();

        // An unrecognised document type is a 404 as well, not a page rendered from the wrong model.
        $this->get(route('vender.commercial.documents.show', ['type' => 'payment', 'document' => $receipt]))->assertNotFound();

        // The same ids owned by the signed-in business are not refused for ownership reasons.
        $mine = $this->owned('commercial_subscription_invoices', self::MINE, ['stripe_invoice_id' => 'in_mine', 'number' => 'MTN-MINE']);
        $status = $this->get(route('vender.commercial.documents.show', ['type' => 'invoice', 'document' => $mine]))->getStatusCode();
        $this->assertNotSame(404, $status, 'a document that belongs to the signed-in business must not read as absent');
    }

    // ---------------------------------------------------------------- 6. no business write path

    public function test_the_business_side_has_no_route_that_can_change_a_financial_document(): void
    {
        // Two halves make the rule: a verb that changes state, applied to a money document. A business may cancel its
        // own subscription - that is the customer's right and the state machine owns it - but nothing on this side of
        // the wall may approve, issue, void or delete an invoice, note, refund, receipt or statement.
        $verbs = ['approve', 'reject', 'issue', 'void', 'cancel', 'delete', 'refund', 'adjust'];
        $nouns = ['invoice', 'credit', 'debit', 'refund', 'adjustment', 'statement', 'receipt', 'document'];
        $found = [];

        foreach (Route::getRoutes() as $route) {
            $name = (string) $route->getName();
            if (! str_starts_with($name, 'vender.commercial.') || ! in_array('POST', $route->methods(), true)) {
                continue;
            }
            $haystack = strtolower($name . ' ' . $route->uri());
            $about = array_filter($nouns, fn ($word) => str_contains($haystack, $word));
            $mutates = array_filter($verbs, fn ($word) => str_contains($haystack, $word));
            if ($about && $mutates) {
                $found[] = $name . ' -> ' . $route->uri();
            }
        }

        $this->assertSame([], $found, 'the business portal must stay read-only for money documents; the approver cannot be the party affected.');

        // The admin side is where those verbs live, and every finance route carries its own permission gate.
        $finance = array_filter(Route::getRoutes()->getRoutes(), fn ($route) => str_starts_with((string) $route->getName(), 'admin.finance.'));
        $this->assertGreaterThan(40, count($finance), 'the finance section is expected to route more pages than this');
        foreach ($finance as $route) {
            $gates = array_filter((array) $route->getAction('middleware'), fn ($item) => is_string($item) && str_starts_with($item, 'can:'));
            $this->assertNotCount(0, $gates, "admin finance route {$route->getName()} has no permission gate");
        }
    }

    public function test_the_routed_permissions_are_the_ones_the_finance_section_documents(): void
    {
        $missing = [];

        foreach (self::ROUTES as $route => $permission) {
            $this->assertTrue(Route::has($route), "route {$route} is gone");
            $found = null;
            foreach (Route::getRoutes() as $candidate) {
                if ((string) $candidate->getName() === $route) {
                    $found = (array) $candidate->getAction('middleware');
                }
            }
            if (! in_array('can:' . $permission, $found, true)) {
                $missing[] = $route . ' expected can:' . $permission . ' but has ' . implode(', ', $found);
            }
        }

        $this->assertSame([], $missing, 'a finance route whose gate differs from its permission list is a page someone can reach by accident.');
    }
}
