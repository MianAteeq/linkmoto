<?php

namespace Tests\Support;

use BadMethodCallException;
use stdClass;
use Stripe\StripeClient;

/**
 * A Stripe stand-in for Phase 7 tests: no network, no live mode, no paid call.
 *
 * It is deliberately not a mirror of the Stripe API. It models the handful of behaviours Phase 7 depends on,
 * and it models them *independently* of the services under test: totals are computed from the lines that were
 * attached, using Stripe's own arithmetic (line amount plus percentage of the line's tax rates), so a service
 * cannot pass its own verification by asserting the numbers it chose. If Motonos attaches the wrong amount, the
 * fake's total differs and the sync is reported as failed, exactly as it would be in production.
 *
 * It extends the real client only so it can be handed to code that types against StripeClient; every request
 * path is local, and an unimplemented service or object fails the test loudly instead of reaching the network.
 * Objects are returned as stdClass with nested stdClass, matching the shapes of Stripe API 2024-06-20.
 */
class FakeStripeClient extends StripeClient
{
    /** Services a test may seed and the code under test may only read back. */
    private const READ_ONLY = [
        'customers' => 'customer',
        'paymentIntents' => 'payment_intent',
        'charges' => 'charge',
        'transfers' => 'transfer',
        'applicationFees' => 'application_fee',
    ];

    /** The id prefixes Stripe actually uses, so a test can assert on a realistic reference. */
    private const PREFIXES = [
        'credit_note' => 'cn', 'refund' => 're', 'customer' => 'cus', 'payment_intent' => 'pi',
        'charge' => 'ch', 'transfer' => 'tr', 'application_fee' => 'fee',
        'customer_balance_transaction' => 'cbtxn',
    ];

    /** @var array<string, array<string, mixed>> stripe invoice id => record */
    public array $invoiceStore = [];

    /** @var array<string, array<int, array<string, mixed>>> stripe invoice id => its lines */
    public array $lineStore = [];

    /** @var array<string, array<string, array<string, mixed>>> object type => id => attributes */
    public array $objectStore = [];

    /** @var array<string, array<string, mixed>> idempotency key => the result it produced */
    public array $idempotent = [];

    /** @var array<string, int> stripe invoice id => amount credited by notes that were not out-of-band */
    private array $credited = [];

    /** @var array<int, string> objects a test deleted on purpose, which must fail the way Stripe fails for them */
    public array $vanished = [];

    /** @var array<int, array{method: string, path: string, params: array<string, mixed>, key: string|null}> */
    public array $writes = [];

    /** Stripe's own numbering is switched off in the Phase 7 setup, so a draft normally has no number. */
    public bool $stripeNumbering = false;

    /** Simulates Stripe computing a different VAT figure than the one Motonos expected. */
    public int $taxAdjustment = 0;

    /** Simulates a line whose amount Stripe changed after it was attached. */
    public int $subtotalAdjustment = 0;

    /** What a Stripe tax rate id is worth in basis points, so a line can be taxed the way Stripe would. */
    public array $taxRates = [];

    /**
     * Hand invoices back as real Stripe\Invoice models. The pre-Phase-7 collection path types its parameters
     * against Stripe\Invoice, so a test that drives it needs the object rather than a plain record; Phase 7 code
     * only ever reads properties, so it is unaffected by either shape.
     */
    public bool $stripeModels = false;

    private int $counter = 0;

    public function __construct()
    {
        // A syntactically valid test key: nothing here ever sends it anywhere.
        parent::__construct(['api_key' => 'sk_test_fakemode', 'stripe_version' => '2024-06-20']);
    }

    /**
     * Seed a Stripe object of a read-only type (refund, credit note, charge, ...) so a webhook or settlement
     * projection has something to retrieve. `expand` is ignored: a test that needs a nested relation seeds it.
     *
     * @param array<string, mixed> $attributes
     */
    public function seedObject(string $type, array $attributes): stdClass
    {
        $id = $attributes['id'] ?? $this->reference(self::PREFIXES[$type] ?? substr($type, 0, 2));
        $this->objectStore[$type][$id] = array_merge(['id' => $id, 'object' => $type, 'created' => time()], $attributes);

        return $this->cast($this->objectStore[$type][$id]);
    }

    /**
     * Seed a Stripe object the way the existing collection path or a webhook would have left it.
     *
     * @param array<string, mixed> $attributes
     */
    public function seedInvoice(array $attributes = []): object
    {
        $id = $attributes['id'] ?? $this->reference('in');
        $this->invoiceStore[$id] = array_merge($this->blankInvoice($id), $attributes);
        $this->lineStore[$id] = [];

        foreach ((array) ($attributes['lines'] ?? []) as $line) {
            $this->addLine($id, $line);
        }

        return $this->invoice($id);
    }

    /** The stored invoice with its computed totals, in whichever object shape the caller needs. */
    private function invoice(string $id): object
    {
        $record = $this->compute($id);

        return $this->stripeModels ? \Stripe\Invoice::constructFrom($record) : $this->cast($record);
    }

    /**
     * Place a line on an invoice without going through invoiceItems, which is how a Stripe-generated recurring
     * subscription line appears.
     *
     * @param array<string, mixed> $attributes
     */
    public function addLine(string $invoiceId, array $attributes): stdClass
    {
        $amount = (int) ($attributes['amount'] ?? ($attributes['unit_amount'] ?? 0) * max(1, (int) ($attributes['quantity'] ?? 1)));
        $discount = (int) ($attributes['discount_amount'] ?? 0);

        $line = array_merge([
            'id' => $this->reference('il'),
            'object' => 'line_item',
            'type' => 'invoiceitem',
            'proration' => false,
            'amount' => $amount - $discount,
            'amount_excluding_tax' => $amount - $discount,
            'discount_amount' => $discount,
            'unit_amount' => (int) ($attributes['unit_amount'] ?? $amount),
            'quantity' => max(1, (int) ($attributes['quantity'] ?? 1)),
            'description' => $attributes['description'] ?? '',
            'metadata' => $attributes['metadata'] ?? [],
            'price' => $attributes['price'] ?? null,
            'subscription' => $attributes['subscription'] ?? null,
            'discountable' => true,
            'discounts' => [],
            'discount_amounts' => $discount ? [['amount' => $discount]] : [],
            'tax_rates' => $attributes['default_tax_rates'] ?? $attributes['tax_rates'] ?? [],
        ], $attributes);

        $this->lineStore[$invoiceId][] = $line;

        return $this->cast($line);
    }

    public function __get($name)
    {
        if (isset(self::READ_ONLY[$name])) {
            return $this->readStore(self::READ_ONLY[$name]);
        }

        return match ($name) {
            'invoices' => new class($this) {
                public function __construct(private readonly FakeStripeClient $client)
                {
                }

                /** @param array<string, mixed> $params */
                public function create(array $params = [], array $options = []): object
                {
                    return $this->client->createInvoice($params, $options);
                }

                /** @param array<string, mixed> $options */
                public function retrieve(string $id, array $options = []): object
                {
                    return $this->client->retrieveInvoice($id);
                }

                /** @param array<string, mixed> $params */
                public function update(string $id, array $params, array $options = []): object
                {
                    return $this->client->updateInvoice($id, $params, $options['idempotency_key'] ?? null);
                }

                /** @param array<string, mixed> $params */
                public function finalizeInvoice(string $id, array $params = [], array $options = []): object
                {
                    return $this->client->finalize($id, $params, $options['idempotency_key'] ?? null);
                }

                /** @param array<string, mixed> $params */
                public function allLines(string $id, array $params = []): object
                {
                    return $this->client->collection($id);
                }

                /** @param array<string, mixed> $params */
                public function all(array $params = [], array $options = []): stdClass
                {
                    return $this->client->listInvoices($params);
                }
            },
            'invoiceItems' => new class($this) {
                public function __construct(private readonly FakeStripeClient $client)
                {
                }

                /** @param array<string, mixed> $params */
                public function create(array $params = [], array $options = []): stdClass
                {
                    return $this->client->createItem($params, $options['idempotency_key'] ?? null);
                }
            },
            // Credit notes, refunds and customer balance movements are the write side of slice 5: they are faked
            // with Stripe's own ceilings, so a service cannot over-credit an invoice or over-refund a charge and
            // then pass a test that only looks at what it wrote locally.
            'creditNotes' => new class($this) {
                public function __construct(private readonly FakeStripeClient $client)
                {
                }

                /** @param array<string, mixed> $params */
                public function create(array $params = [], array $options = []): stdClass
                {
                    return $this->client->createCreditNote($params, $options['idempotency_key'] ?? null);
                }

                /** @param array<string, mixed> $options */
                public function retrieve($id, $options = []): stdClass
                {
                    return $this->client->retrieveObject('credit_note', (string) $id);
                }

                public function voidCreditNote(string $id, array $params = [], array $options = []): stdClass
                {
                    return $this->client->voidCreditNote($id);
                }
            },
            'refunds' => new class($this) {
                public function __construct(private readonly FakeStripeClient $client)
                {
                }

                /** @param array<string, mixed> $params */
                public function create(array $params = [], array $options = []): stdClass
                {
                    return $this->client->createRefund($params, $options['idempotency_key'] ?? null);
                }

                /** @param array<string, mixed> $options */
                public function retrieve($id, $options = []): stdClass
                {
                    return $this->client->retrieveObject('refund', (string) $id);
                }
            },
            'customerBalanceTransactions' => new class($this) {
                public function __construct(private readonly FakeStripeClient $client)
                {
                }

                /** @param array<string, mixed> $params */
                public function create(array $params = [], array $options = []): stdClass
                {
                    return $this->client->createBalanceTransaction($params, $options['idempotency_key'] ?? null);
                }
            },
            default => throw new BadMethodCallException('FakeStripeClient does not fake [' . $name . ']. Call the test author rather than adding behaviour here.'),
        };
    }

    /** A service that only ever hands back what the test seeded, which is all a projection needs to re-read. */
    private function readStore(string $type): object
    {
        return new class($this, $type) {
            public function __construct(private readonly FakeStripeClient $client, private readonly string $type)
            {
            }

            /** @param array<string, mixed> $params */
            public function retrieve($id, $params = [], $opts = []): stdClass
            {
                return $this->client->retrieveObject($this->type, (string) $id);
            }
        };
    }

    public function retrieveObject(string $type, string $id): stdClass
    {
        if (in_array($type . ':' . $id, $this->vanished, true)) {
            throw \Stripe\Exception\InvalidRequestException::factory('No such ' . $type . ': ' . $id, 404);
        }

        if (!isset($this->objectStore[$type][$id])) {
            throw new \RuntimeException('Fake Stripe has no ' . $type . ' ' . $id . '; the test must seed it first.');
        }

        return $this->cast($this->objectStore[$type][$id]);
    }

    /**
     * Delete an object that a test had seeded, so a reader sees Stripe's real "no such object" answer rather than
     * the loud test-authoring error. Reconciliation has to tell a vanished document apart from an unreachable one,
     * and only a 404 makes that distinction testable.
     */
    public function vanish(string $type, string $id): void
    {
        unset($this->invoiceStore[$id], $this->lineStore[$id], $this->objectStore[$type][$id]);
        $this->vanished[] = $type . ':' . $id;
    }

    /**
     * The list endpoint, filtered the way the Phase 7 readers use it. Stripe returns a page with `data`; only the
     * filters the code actually sends are honoured, so a test cannot accidentally rely on a query it never makes.
     *
     * @param array<string, mixed> $params
     */
    public function listInvoices(array $params): stdClass
    {
        $rows = [];
        foreach (array_keys($this->invoiceStore) as $id) {
            $record = $this->compute($id);
            foreach (['customer', 'subscription', 'status'] as $filter) {
                if (isset($params[$filter]) && (string) ($record[$filter] ?? '') !== (string) $params[$filter]) {
                    continue 2;
                }
            }
            $rows[] = $this->cast($record);
            if (isset($params['limit']) && count($rows) >= (int) $params['limit']) {
                break;
            }
        }

        return $this->cast(['object' => 'list', 'data' => $rows, 'has_more' => false]);
    }

    /** Every line of an invoice across all its pages, as Stripe's auto-paging helper would give them. */
    public function collection(string $invoiceId): object
    {
        $lines = array_map(fn (array $line) => $this->cast($line), $this->lineStore[$invoiceId] ?? []);

        return new class($lines) {
            /** @param array<int, stdClass> $lines */
            public function __construct(private readonly array $lines)
            {
            }

            public function autoPagingIterator(): \Iterator
            {
                return new \ArrayIterator($this->lines);
            }
        };
    }

    /** @param array<string, mixed> $params */
    public function createInvoice(array $params, array $options = []): object
    {
        $key = $options['idempotency_key'] ?? null;
        if ($key !== null && isset($this->idempotent[$key])) {
            return $this->cast($this->idempotent[$key]);
        }

        $id = $this->reference('in');
        $this->invoiceStore[$id] = array_merge($this->blankInvoice($id), [
            'customer' => $params['customer'] ?? null,
            'currency' => $params['currency'] ?? 'gbp',
            'subscription' => $params['subscription'] ?? null,
            'number' => $this->stripeNumbering ? $this->reference('MOT') : null,
            'auto_advance' => (bool) ($params['auto_advance'] ?? true),
            'metadata' => $params['metadata'] ?? [],
            'due_date' => $params['days_until_due'] ?? null ? time() + 86400 * (int) $params['days_until_due'] : null,
        ]);
        $this->lineStore[$id] = [];
        $this->record('post', '/v1/invoices', $params, $key);

        return $this->retrieveInvoice($id);
    }

    public function retrieveInvoice(string $id): object
    {
        if (in_array('invoice:' . $id, $this->vanished, true)) {
            throw \Stripe\Exception\InvalidRequestException::factory('No such invoice: ' . $id, 404);
        }

        if (!isset($this->invoiceStore[$id])) {
            throw new \RuntimeException('Fake Stripe has no invoice ' . $id . '; tests must seed or create it first.');
        }

        return $this->invoice($id);
    }

    /** @param array<string, mixed> $params */
    public function updateInvoice(string $id, array $params, ?string $key): object
    {
        if (($this->invoiceStore[$id]['status'] ?? '') !== 'draft') {
            throw new \RuntimeException('Only a draft invoice may be updated.');
        }

        foreach (['default_tax_rates', 'metadata', 'auto_advance', 'due_date', 'days_until_due'] as $field) {
            if (array_key_exists($field, $params)) {
                $this->invoiceStore[$id][$field] = $params[$field];
            }
        }
        $this->record('post', '/v1/invoices/' . $id, $params, $key);

        return $this->retrieveInvoice($id);
    }

    /**
     * Move a stored field on an invoice the test already created, as Stripe's dashboard or a later API version would.
     * Reconciliation needs to introduce exactly one disagreement into an otherwise agreeing document, and the money
     * columns are derived from the lines here just as they are on Stripe - so those are changed through the lines or
     * through the adjustment knobs above, never by writing a total directly.
     *
     * @param array<string, mixed> $attributes
     */
    public function patchInvoice(string $id, array $attributes): object
    {
        if (!isset($this->invoiceStore[$id])) {
            throw new \RuntimeException('Fake Stripe has no invoice ' . $id . ' to patch; the test must create it first.');
        }

        $computed = ['subtotal', 'total_excluding_tax', 'total', 'tax', 'total_tax_amounts', 'amount_remaining', 'lines'];
        foreach ($attributes as $field => $value) {
            if (in_array($field, $computed, true)) {
                throw new \RuntimeException($field . ' is derived by the fake from the invoice lines; change the lines, '
                    . 'set subtotalAdjustment/taxAdjustment, or patch amount_paid instead.');
            }
            $this->invoiceStore[$id][$field] = $value;
        }

        return $this->retrieveInvoice($id);
    }

    /** @param array<string, mixed> $params */
    public function finalize(string $id, array $params, ?string $key): object
    {
        if (($this->invoiceStore[$id]['status'] ?? '') !== 'draft') {
            throw new \RuntimeException('Fake Stripe refuses to finalize an invoice that is not a draft.');
        }

        $this->invoiceStore[$id]['auto_advance'] = (bool) ($params['auto_advance'] ?? $this->invoiceStore[$id]['auto_advance']);
        $totals = $this->totals($id);

        // A zero-amount invoice settles itself; anything else waits for collection, and with auto_advance off
        // only the scheduler may attempt the payment.
        $this->invoiceStore[$id]['status'] = $totals['total'] === 0 ? 'paid' : 'open';
        $this->invoiceStore[$id]['number'] ??= $this->stripeNumbering ? $this->reference('MOT') : null;
        $this->invoiceStore[$id]['hosted_invoice_url'] = 'https://invoice.stripe.test/' . $id;
        $this->invoiceStore[$id]['invoice_pdf'] = 'https://invoice.stripe.test/' . $id . '.pdf';
        $this->invoiceStore[$id]['period_start'] ??= time();
        $this->invoiceStore[$id]['period_end'] ??= time();
        $this->invoiceStore[$id]['status_transitions']['finalized_at'] = time();
        if ($this->invoiceStore[$id]['status'] === 'paid') {
            $this->invoiceStore[$id]['amount_paid'] = 0;
            $this->invoiceStore[$id]['status_transitions']['paid_at'] = time();
        }
        $this->record('post', '/v1/invoices/' . $id . '/finalize', $params, $key);

        return $this->retrieveInvoice($id);
    }

    /**
     * Attach a charge to a draft invoice, exactly as the real endpoint does: an item cannot be created without a
     * customer, a negative amount only arrives through the `amount` field, and only a draft accepts new lines.
     *
     * @param array<string, mixed> $params
     */
    public function createItem(array $params, ?string $key): stdClass
    {
        if ($key !== null && isset($this->idempotent[$key])) {
            return $this->cast($this->idempotent[$key]);
        }

        $invoiceId = $params['invoice'] ?? null;
        if ($invoiceId !== null && ($this->invoiceStore[$invoiceId]['status'] ?? '') !== 'draft') {
            throw new \RuntimeException('Fake Stripe will not add an item to a finalized invoice.');
        }

        if (isset($params['amount'])) {
            $unit = (int) $params['amount'];
            $quantity = 1;
        } else {
            $unit = (int) ($params['unit_amount'] ?? $params['unit_amount_decimal'] ?? 0);
            $quantity = max(1, (int) ($params['quantity'] ?? 1));
        }

        $line = [
            'amount' => $unit * $quantity,
            'amount_excluding_tax' => $unit * $quantity,
            'unit_amount' => $unit,
            'quantity' => $quantity,
            'type' => 'invoiceitem',
            'description' => $params['description'] ?? '',
            'metadata' => $params['metadata'] ?? [],
            'tax_rates' => array_map(fn ($rate) => is_array($rate) ? $rate : ['id' => (string) $rate], $params['default_tax_rates'] ?? []),
            'discountable' => true,
        ];
        $item = $this->cast($line + ['id' => $this->reference('si'), 'object' => 'invoiceitem']);

        $this->record('post', '/v1/invoice_items', $params, $key);
        $this->idempotent[$key ?? ('item:' . count($this->idempotent))] = $line;

        if ($invoiceId !== null) {
            $this->addLine($invoiceId, $line);
        }

        return $item;
    }

    /**
     * Raise a credit note, with Stripe's own ceilings applied independently of the code under test: no more than
     * what is left on each line, and no more than what is left on the invoice. `out_of_band` notes leave the
     * amount due alone, which is how Motonos keeps credit and refunds it performs itself from being applied twice.
     *
     * @param array<string, mixed> $params
     */
    public function createCreditNote(array $params, ?string $key): stdClass
    {
        if ($key !== null && isset($this->idempotent[$key])) {
            return $this->cast($this->objectStore['credit_note'][$this->idempotent[$key]]);
        }

        $invoiceId = (string) ($params['invoice'] ?? '');
        if (!isset($this->invoiceStore[$invoiceId])) {
            throw new \RuntimeException('Fake Stripe has no invoice ' . $invoiceId . ' to credit.');
        }

        if (in_array($this->invoiceStore[$invoiceId]['status'] ?? '', ['draft', 'void'], true)) {
            throw new \RuntimeException('Fake Stripe will not credit a ' . $this->invoiceStore[$invoiceId]['status'] . ' invoice.');
        }

        $totals = $this->totals($invoiceId);
        $lines = [];
        $subtotal = $tax = $requested = 0;

        if (!empty($params['lines'])) {
            foreach ($params['lines'] as $requestedLine) {
                $requested += (int) ($requestedLine['amount'] ?? 0);
            }

            if ($requested > $totals['total'] - $this->creditedForInvoice($invoiceId)) {
                throw new \RuntimeException(
                    'Fake Stripe will not credit ' . $requested . ' on ' . $invoiceId . '; ' . $this->creditedForInvoice($invoiceId) . ' of ' . $totals['total'] . ' is already credited.'
                );
            }

            foreach ($params['lines'] as $requestedLine) {
                $lineId = (string) ($requestedLine['invoice_line'] ?? '');
                $amount = (int) ($requestedLine['amount'] ?? 0);
                $line = $this->findLine($invoiceId, $lineId);

                if ($amount <= 0) {
                    throw new \RuntimeException('A credit note line needs a positive amount.');
                }

                // What is left on a line is its own billed total minus everything the earlier notes took from it.
                $lineFull = (int) $line['amount'] + $this->lineTax($invoiceId, $line);
                $creditable = $lineFull - $this->creditedForLine($lineId);

                if ($amount > $creditable) {
                    throw new \RuntimeException(
                        'Fake Stripe refuses ' . $amount . ' against line ' . $lineId . '; only ' . $creditable . ' is still creditable.'
                    );
                }

                // The line's own rates decide the split, the same way Stripe's would.
                $lineTax = self::proportion($amount, $this->lineTax($invoiceId, $line), $lineFull);

                $subtotal += $amount - $lineTax;
                $tax += $lineTax;
                $lines[] = ['id' => $this->reference('il'), 'invoice_line' => $lineId, 'amount' => $amount, 'type' => 'invoice_line'];
            }
        } else {
            $amount = (int) ($params['amount'] ?? 0);
            if ($amount <= 0) {
                throw new \RuntimeException('A credit note needs lines or an amount.');
            }
            if ($amount > $totals['total'] - $this->creditedForInvoice($invoiceId)) {
                throw new \RuntimeException(
                    'Fake Stripe will not credit ' . $amount . ' on ' . $invoiceId . '; ' . $this->creditedForInvoice($invoiceId) . ' of ' . $totals['total'] . ' is already credited.'
                );
            }

            $subtotal = $amount;
            $lines[] = ['id' => $this->reference('il'), 'amount' => $amount, 'type' => 'pre_payment_credit'];
        }

        $id = $this->reference('cn');
        $outOfBand = (bool) ($params['out_of_band'] ?? false);
        $record = [
            'id' => $id,
            'object' => 'credit_note',
            'invoice' => $invoiceId,
            'customer' => $this->invoiceStore[$invoiceId]['customer'],
            'number' => $this->stripeNumbering ? $this->reference('CN') : null,
            'status' => 'issued',
            'reason' => $params['reason'] ?? null,
            'memo' => $params['memo'] ?? null,
            'out_of_band' => $outOfBand,
            'clear_invoice' => (bool) ($params['clear_invoice'] ?? false),
            'settlement_status' => $outOfBand ? 'credited' : (($params['clear_invoice'] ?? false) ? 'credited' : 'available'),
            'amount' => $subtotal + $tax,
            'amount_subtotal' => $subtotal,
            'amount_tax' => $tax,
            'amount_total' => $subtotal + $tax,
            'currency' => $this->invoiceStore[$invoiceId]['currency'],
            'created' => time(),
            'lines' => ['data' => $lines],
            'metadata' => $params['metadata'] ?? [],
        ];

        $this->objectStore['credit_note'][$id] = $record;
        $this->record('post', '/v1/credit_notes', $params, $key);
        if ($key !== null) {
            $this->idempotent[$key] = $id;
        }

        if (!$outOfBand) {
            $this->credited[$invoiceId] = ($this->credited[$invoiceId] ?? 0) + $record['amount_total'];
            if (($params['clear_invoice'] ?? false) && $this->remaining($invoiceId) <= 0) {
                $this->invoiceStore[$invoiceId]['status'] = 'paid';
                $this->invoiceStore[$invoiceId]['status_transitions']['paid_at'] = time();
            }
        }

        return $this->cast($record);
    }

    /** @return array<string, mixed> one of an invoice's stored lines by id */
    private function findLine(string $invoiceId, string $lineId): array
    {
        foreach ($this->lineStore[$invoiceId] ?? [] as $line) {
            if ($line['id'] === $lineId) {
                return $line;
            }
        }

        throw new \RuntimeException('Fake Stripe invoice ' . $invoiceId . ' has no line ' . $lineId . ' to credit.');
    }

    /** What a line's own tax rates would add, which is the figure a credit note is capped against. */
    public function lineTax(string $invoiceId, array $line): int
    {
        $rates = $line['tax_rates'] ?: ($this->invoiceStore[$invoiceId]['default_tax_rates'] ?? []);
        $tax = 0;

        foreach ((array) $rates as $rate) {
            $bps = $this->basisPoints($rate);
            $tax += $bps > 0 ? self::halfUpPercentage((int) $line['amount'], $bps) : 0;
        }

        return $tax;
    }

    /** Everything already credited against one line by the notes this fake has accepted. */
    private function creditedForLine(string $lineId): int
    {
        $credited = 0;

        foreach ($this->objectStore['credit_note'] ?? [] as $note) {
            if ((string) ($note['status'] ?? '') === 'void') {
                continue;
            }

            foreach ($note['lines']['data'] ?? [] as $line) {
                if (($line['invoice_line'] ?? null) === $lineId) {
                    $credited += (int) $line['amount'];
                }
            }
        }

        return $credited;
    }

    /**
     * Everything already credited against an invoice, which is the ceiling Stripe applies to the note as a whole.
     * An out-of-band note still counts here: it may not move the amount due, but it is credit against the document.
     */
    private function creditedForInvoice(string $invoiceId): int
    {
        $credited = 0;

        foreach ($this->objectStore['credit_note'] ?? [] as $note) {
            if ((string) ($note['invoice'] ?? '') === $invoiceId && (string) ($note['status'] ?? '') !== 'void') {
                $credited += (int) ($note['amount_total'] ?? $note['amount'] ?? 0);
            }
        }

        return $credited;
    }

    /** What a customer still owes on an invoice once the credit notes that reduce it are taken off. */
    private function remaining(string $invoiceId): int
    {
        $totals = $this->totals($invoiceId);

        return max(0, $totals['total'] - (int) ($this->invoiceStore[$invoiceId]['amount_paid'] ?? 0) - ($this->credited[$invoiceId] ?? 0));
    }

    /** Void a note Stripe already issued. Stripe refuses to un-void one, and this fake refuses to pretend it can. */
    public function voidCreditNote(string $id): stdClass
    {
        if (!isset($this->objectStore['credit_note'][$id])) {
            throw new \RuntimeException('Fake Stripe has no credit note ' . $id . '; the test must let Motonos create it or seed it.');
        }

        $note = $this->objectStore['credit_note'][$id];
        if ((string) $note['status'] === 'void') {
            throw new \RuntimeException('Fake Stripe will not void credit note ' . $id . ' twice.');
        }

        $this->objectStore['credit_note'][$id]['status'] = 'void';
        $this->record('post', '/v1/credit_notes/' . $id . '/void', [], null);

        if (empty($note['out_of_band'])) {
            $invoiceId = (string) $note['invoice'];
            $this->credited[$invoiceId] = max(0, ($this->credited[$invoiceId] ?? 0) - (int) $note['amount_total']);
        }

        return $this->cast($this->objectStore['credit_note'][$id]);
    }

    /**
     * Refund a charge, capped at what Stripe says is still refundable. The fee and transfer flags are echoed back
     * so a test can prove a Connect-only parameter was never sent on an ordinary Motonos payment.
     *
     * @param array<string, mixed> $params
     */
    public function createRefund(array $params, ?string $key): stdClass
    {
        if ($key !== null && isset($this->idempotent[$key])) {
            return $this->cast($this->objectStore['refund'][$this->idempotent[$key]]);
        }

        $amount = (int) ($params['amount'] ?? 0);
        $chargeId = $params['charge'] ?? null;
        $charge = $chargeId ? ($this->objectStore['charge'][(string) $chargeId] ?? null) : null;

        if ($charge === null) {
            throw new \RuntimeException('Fake Stripe can only refund a charge the test has seeded (charge ' . ($chargeId ?: 'none') . ').');
        }

        $refundable = (int) ($charge['amount_captured'] ?? $charge['amount'] ?? 0) - (int) ($charge['amount_refunded'] ?? 0);
        if ($amount <= 0 || $amount > $refundable) {
            throw new \RuntimeException('Fake Stripe will not refund ' . $amount . ' of charge ' . $charge['id'] . '; ' . $refundable . ' is refundable.');
        }

        $id = $this->reference('re');
        $record = [
            'id' => $id,
            'object' => 'refund',
            'charge' => $charge['id'],
            'payment_intent' => $charge['payment_intent'] ?? null,
            'amount' => $amount,
            'currency' => $charge['currency'] ?? 'gbp',
            'status' => 'succeeded',
            'reason' => $params['reason'] ?? null,
            'created' => time(),
            'metadata' => $params['metadata'] ?? [],
            'refund_application_fee' => (bool) ($params['refund_application_fee'] ?? false),
            'reverse_transfer' => (bool) ($params['reverse_transfer'] ?? false),
        ];

        $this->objectStore['refund'][$id] = $record;
        $this->objectStore['charge'][$charge['id']]['amount_refunded'] = (int) ($charge['amount_refunded'] ?? 0) + $amount;
        $this->record('post', '/v1/refunds', $params, $key);
        if ($key !== null) {
            $this->idempotent[$key] = $id;
        }

        return $this->cast($record);
    }

    /**
     * Move a customer's balance. Stripe's convention is kept: a negative amount is money the platform owes the
     * customer, which is what makes a credit visible in `customers->retrieve()->balance`.
     *
     * @param array<string, mixed> $params
     */
    public function createBalanceTransaction(array $params, ?string $key): stdClass
    {
        if ($key !== null && isset($this->idempotent[$key])) {
            return $this->cast($this->objectStore['customer_balance_transaction'][$this->idempotent[$key]]);
        }

        $customerId = (string) ($params['customer'] ?? '');
        if (!isset($this->objectStore['customer'][$customerId])) {
            throw new \RuntimeException('Fake Stripe has no customer ' . $customerId . ' to give a balance transaction.');
        }

        $id = $this->reference('cbtxn');
        $record = [
            'id' => $id,
            'object' => 'customer_balance_transaction',
            'customer' => $customerId,
            'amount' => (int) ($params['amount'] ?? 0),
            'currency' => $params['currency'] ?? ($this->objectStore['customer'][$customerId]['currency'] ?? 'gbp'),
            'description' => $params['description'] ?? null,
            'type' => 'credit',
            'created' => time(),
            'metadata' => $params['metadata'] ?? [],
        ];

        $this->objectStore['customer_balance_transaction'][$id] = $record;
        $this->objectStore['customer'][$customerId]['balance'] = (int) ($this->objectStore['customer'][$customerId]['balance'] ?? 0) + $record['amount'];
        $this->record('post', '/v1/customers/' . $customerId . '/balance_transactions', $params, $key);
        if ($key !== null) {
            $this->idempotent[$key] = $id;
        }

        return $this->cast($record);
    }

    /** Minimal raw request support, enough for the line-discount patch the renewal path uses. */
    public function request($method, $path, $params = [], $opts = []): stdClass
    {
        $this->record($method, $path, $params, $opts['idempotency_key'] ?? null);

        if (preg_match('#^/v1/invoices/([^/]+)/lines/([^/]+)$#', $path, $matches)) {
            foreach ($this->lineStore[$matches[1]] as $index => $line) {
                if ($line['id'] === $matches[2]) {
                    $discount = (int) ($params['discounts'][0]['percent'] ?? 0) > 0
                        ? intdiv((int) $line['amount_excluding_tax'] * (int) $params['discounts'][0]['percent'], 10000)
                        : (int) ($params['discount_amount'] ?? 0);
                    $this->lineStore[$matches[1]][$index]['discount_amount'] = $discount;
                    $this->lineStore[$matches[1]][$index]['amount'] = (int) $line['amount_excluding_tax'] - $discount;
                    $this->lineStore[$matches[1]][$index]['discounts'] = $params['discounts'] ?? [];
                    $this->lineStore[$matches[1]][$index]['discount_amounts'] = $discount ? [['amount' => $discount]] : [];
                    $this->lineStore[$matches[1]][$index]['metadata'] = array_merge(
                        (array) $line['metadata'],
                        (array) ($params['metadata'] ?? [])
                    );

                    return $this->cast($this->lineStore[$matches[1]][$index]);
                }
            }
        }

        throw new BadMethodCallException('FakeStripeClient does not fake ' . strtoupper($method) . ' ' . $path . '.');
    }

    /** The count of times a write reached Stripe, which is how a test proves an idempotent retry did nothing. */
    public function writeCount(string $pathFragment): int
    {
        return count(array_filter($this->writes, fn (array $write) => str_contains($write['path'], $pathFragment)));
    }

    /** @return array<string, int> */
    public function totals(string $invoiceId): array
    {
        $subtotal = $tax = 0;

        foreach ($this->lineStore[$invoiceId] ?? [] as $line) {
            $amount = (int) $line['amount'];
            $subtotal += $amount;

            // A line with its own rates is taxed by them; otherwise the invoice default applies, which is the
            // precedence Stripe actually uses.
            $rates = $line['tax_rates'] ?: ($this->invoiceStore[$invoiceId]['default_tax_rates'] ?? []);
            foreach ((array) $rates as $rate) {
                $bps = $this->basisPoints($rate);
                $tax += $bps > 0 ? self::halfUpPercentage($amount, $bps) : 0;
            }
        }

        return [
            'subtotal' => $subtotal + $this->subtotalAdjustment,
            'tax' => max(0, $tax + $this->taxAdjustment),
            'total' => $subtotal + $this->subtotalAdjustment + max(0, $tax + $this->taxAdjustment),
        ];
    }

    /** Stripe's own half-up rounding of a proportion, mirrored here rather than borrowed from the code under test. */
    public static function proportion(int $amount, int $numerator, int $denominator): int
    {
        if ($denominator <= 0 || $numerator === 0 || $amount === 0) {
            return 0;
        }

        $scaled = abs($amount) * abs($numerator);
        $sign = ($amount < 0) xor ($numerator < 0) ? -1 : 1;
        $quotient = intdiv($scaled, $denominator);

        if (($scaled % $denominator) * 2 >= $denominator) {
            $quotient++;
        }

        return $sign * $quotient;
    }

    /** The same half-up rule the production rounding uses, so the fake cannot flatter the code under test. */
    public static function halfUpPercentage(int $minor, int $bps): int
    {
        $scaled = $minor * $bps;

        return intdiv($scaled, 10000) + (int) ($scaled % 10000 >= 5000);
    }

    /** Stripe sends a tax rate either inline with its percentage or as a bare id. */
    private function basisPoints(mixed $rate): int
    {
        if (is_array($rate)) {
            if (isset($rate['percentage'])) {
                return (int) ((float) $rate['percentage'] * 100);
            }

            return $this->taxRates[(string) ($rate['id'] ?? '')] ?? 0;
        }

        return $this->taxRates[(string) $rate] ?? 0;
    }

    /** @return array<string, mixed> */
    private function compute(string $invoiceId): array
    {
        $totals = $this->totals($invoiceId);
        $record = $this->invoiceStore[$invoiceId];
        $paid = (int) $record['amount_paid'];

        return $record + [
            'subtotal' => $totals['subtotal'],
            'total_excluding_tax' => $totals['subtotal'],
            'tax' => $totals['tax'],
            'total_tax_amounts' => $totals['tax'] > 0 ? [['amount' => $totals['tax']]] : [],
            'total' => $totals['total'],
            'amount_remaining' => max(0, $totals['total'] - $paid - ($this->credited[$invoiceId] ?? 0)),
            'lines' => $this->lineStore[$invoiceId] ?? [],
        ];
    }

    /** @return array<string, mixed> the fields an invoice object carries before anything happens to it */
    private function blankInvoice(string $id): array
    {
        return [
            'id' => $id,
            'object' => 'invoice',
            'status' => 'draft',
            'customer' => 'cus_fake_1',
            'currency' => 'gbp',
            'subscription' => null,
            'number' => null,
            'created' => time(),
            'period_start' => null,
            'period_end' => null,
            'due_date' => null,
            'auto_advance' => false,
            'default_tax_rates' => [],
            'metadata' => [],
            'hosted_invoice_url' => null,
            'invoice_pdf' => null,
            'amount_paid' => 0,
            // What the projection and the existing collection path read to decide a lane or a retry.
            'livemode' => false,
            'billing_reason' => null,
            'collection_method' => 'send_invoice',
            'attempted' => false,
            'attempt_count' => 0,
            'payment_intent' => null,
            'charges' => ['data' => []],
            'status_transitions' => ['finalized_at' => null, 'paid_at' => null, 'voided_at' => null],
        ];
    }

    private function reference(string $prefix): string
    {
        return $prefix . '_fake_' . ++$this->counter;
    }

    /** @param array<string, mixed> $params */
    private function record(string $method, string $path, array $params, ?string $key): void
    {
        $this->writes[] = ['method' => $method, 'path' => $path, 'params' => $params, 'key' => $key];
    }

    /** @param array<string, mixed> $value */
    private function cast(array $value): stdClass
    {
        $object = new stdClass();
        foreach ($value as $key => $item) {
            $object->{is_int($key) ? $key : $key} = is_array($item) ? $this->cast($item) : $item;
        }

        return $object;
    }
}
