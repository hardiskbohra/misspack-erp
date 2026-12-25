<?php

namespace Tests\Feature;

use App\Models\SalesInvoice;
use App\Models\SalesInvoiceEInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * IT-TAX-001…006 — the e-invoice lifecycle: pre-flight refusal, payload
 * generation in portal schema shape, the manual acknowledgement flow,
 * the portal's 24-hour cancellation window, and the HTTP gateway's contract.
 *
 * Fixtures pin *valid-but-fictitious* GSTINs so the checksum gate cannot be
 * bypassed by accident: `24AATCM8816E1Z5` (the seeded organisation), buyer
 * `24ABCDE1234F1Z6`.
 */
class EInvoiceFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'cache.default' => 'array', 'session.driver' => 'array',
            'app.key' => 'base64:' . base64_encode(str_repeat('t', 32))]);
        DB::purge('sqlite');
        foreach ([
            '0001_01_01_000000_create_users_table',
            '2024_01_02_000001_add_extra_fields_to_users_table',
            '2026_10_03_030000_add_employment_profile_to_users_table',
            '2026_10_19_110000_create_permissions_and_audit_log',
            '2026_08_26_010000_create_sales_invoices_table',
            '2026_08_26_010100_create_sales_invoice_items_table',
            '2026_10_26_010100_create_sales_invoice_e_invoices_table',
            '2026_11_05_123000_track_einvoice_gateway_completion',
        ] as $migration) {
            (require database_path('migrations/' . $migration . '.php'))->up();
        }
    }

    private function office(): User
    {
        $user = User::create(['name' => 'Accounts officer', 'email' => 'accounts@example.test',
            'password' => 'password', 'role' => 'admin']);
        $this->actingAs($user);

        return $user;
    }

    private function invoice(array $overrides = [], array $items = []): SalesInvoice
    {
        $invoice = SalesInvoice::create(array_merge([
            'invoice_number' => 'INV-TEST-0001', 'invoice_type' => 'tax', 'status' => 'issued',
            'public_token' => 'tok-' . bin2hex(random_bytes(4)),
            'invoice_date' => '2026-10-20', 'due_date' => '2026-11-20', 'currency' => 'INR',
            'gst_type' => 'intra_state', 'place_of_supply' => '24',
            'seller_company_name' => 'MissPack India Pvt Ltd', 'seller_gstin' => '24AATCM8816E1Z5',
            'seller_address' => 'Ring Road, Ahmedabad', 'seller_city' => 'Ahmedabad', 'seller_pincode' => '380015',
            'client_id' => null, 'client_company_name' => 'Acme Consumer Ltd',
            'client_gstin' => '24ABCDE1234F1Z6', 'billing_address' => '1 MG Road',
            'billing_city' => 'Ahmedabad', 'billing_pincode' => '380001',
            'subtotal' => 1000, 'taxable_amount' => 1000,
            'cgst_amount' => 90, 'sgst_amount' => 90, 'igst_amount' => 0,
            'total_amount' => 1180, 'balance_amount' => 1180,
        ], $overrides));

        foreach ($items ?: [[
            'product_name' => 'Printed carton 12x8x6', 'hsn_sac' => '4819',
            'quantity' => 100, 'unit' => 'pcs', 'unit_price' => 10,
            'gross_amount' => 1000, 'taxable_amount' => 1000, 'gst_percent' => 18,
            'cgst_amount' => 90, 'sgst_amount' => 90, 'igst_amount' => 0, 'line_total' => 1180,
        ]] as $item) {
            SalesInvoiceItem::create($item + ['sales_invoice_id' => $invoice->id]);
        }

        return $invoice->fresh();
    }

    public function test_a_proforma_is_refused_before_any_record_exists(): void
    {
        $this->office();
        $invoice = $this->invoice(['invoice_type' => 'proforma']);

        $this->post(route('sales-invoices.einvoice.generate', $invoice))
            ->assertRedirect()->assertSessionHas('error');

        $this->assertNull($invoice->fresh()->eInvoice);
    }

    public function test_a_line_without_hsn_is_named_in_the_refusal(): void
    {
        $this->office();
        $invoice = $this->invoice([], [[
            'product_name' => 'Mystery item', 'hsn_sac' => null,
            'quantity' => 1, 'unit_price' => 1000, 'gross_amount' => 1000,
            'taxable_amount' => 1000, 'gst_percent' => 18,
            'cgst_amount' => 90, 'sgst_amount' => 90, 'line_total' => 1180,
        ]]);

        $this->post(route('sales-invoices.einvoice.generate', $invoice))
            ->assertRedirect();
        $this->assertStringContainsString('HSN', (string) session('error'));
        $this->assertNull($invoice->fresh()->eInvoice);
    }

    public function test_generate_builds_the_portal_schema_and_parks_it_pending(): void
    {
        $this->office();
        $invoice = $this->invoice();

        $this->post(route('sales-invoices.einvoice.generate', $invoice))->assertRedirect();

        $record = $invoice->fresh()->eInvoice;
        $this->assertNotNull($record);
        $this->assertSame(SalesInvoiceEInvoice::STATUS_PENDING, $record->status);

        $payload = $record->request_payload;
        $this->assertSame('GST', $payload['TranDtls']['TaxSch']);
        $this->assertSame('B2B', $payload['TranDtls']['SupTyp']);
        $this->assertSame('INV', $payload['DocDtls']['Typ']);
        $this->assertSame('20/10/2026', $payload['DocDtls']['Dt']);
        $this->assertSame('24AATCM8816E1Z5', $payload['SellerDtls']['Gstin']);
        $this->assertSame('24ABCDE1234F1Z6', $payload['BuyerDtls']['Gstin']);
        $this->assertSame('24', $payload['BuyerDtls']['Pos']);
        $this->assertSame('4819', $payload['ItemList'][0]['HsnCd']);
        $this->assertEqualsWithDelta(18.0, (float) $payload['ItemList'][0]['GstRt'], 0.0001);
        $this->assertEqualsWithDelta(1000.0, (float) $payload['ValDtls']['AssVal'], 0.0001);
        $this->assertEqualsWithDelta(1180.0, (float) $payload['ValDtls']['TotInvVal'], 0.0001);
    }

    public function test_the_acknowledgement_accepts_only_a_real_irn_and_marks_registration(): void
    {
        $office = $this->office();
        $invoice = $this->invoice();
        $this->post(route('sales-invoices.einvoice.generate', $invoice));
        $record = $invoice->fresh()->eInvoice;

        $this->post(route('sales-invoices.einvoice.record', $invoice), ['irn' => 'NOT-AN-IRN'])
            ->assertSessionHasErrors(['irn']);

        /* The domain check itself: full-length but not hexadecimal. */
        $this->post(route('sales-invoices.einvoice.record', $invoice),
            ['irn' => str_repeat('Z', 64)])
            ->assertRedirect();
        $this->assertStringContainsString('64 hexadecimal', (string) session('error'));
        $this->assertSame(SalesInvoiceEInvoice::STATUS_PENDING, $record->fresh()->status);

        $irn = strtoupper(hash('sha256', 'INV-TEST-0001'));
        $this->post(route('sales-invoices.einvoice.record', $invoice), [
            'irn' => $irn, 'ack_no' => '162510000123456', 'ack_date' => now()->format('Y-m-d\TH:i'),
            'signed_qr_code' => 'eyJhbGciOiJSUzI1NiJ9.payload.signature',
        ])->assertRedirect();

        $record = $record->fresh();
        $this->assertTrue($record->isRegistered());
        $this->assertSame($irn, $record->irn);
        $this->assertSame('162510000123456', $record->ack_no);
        $this->assertSame($office->id, $record->registered_by);
        $this->assertDatabaseHas('audit_logs', ['event' => 'sales_invoice.einvoice.registered']);
    }

    public function test_the_cancel_window_is_the_portals_twenty_four_hours_not_ours(): void
    {
        $this->office();
        $invoice = $this->invoice();
        $this->post(route('sales-invoices.einvoice.generate', $invoice));
        $record = $invoice->fresh()->eInvoice;
        $record->update([
            'status' => SalesInvoiceEInvoice::STATUS_REGISTERED,
            'irn' => strtoupper(hash('sha256', 'late-irn')),
            'ack_date' => now()->subHours(30), 'registered_by' => 1,
        ]);

        $this->post(route('sales-invoices.einvoice.cancel', $invoice), ['cancel_reason' => '2', 'portal_cancel_confirmed' => 1])
            ->assertRedirect();
        $this->assertStringContainsString('24 hours', (string) session('error'));
        $this->assertNull($record->fresh()->cancelled_at);

        // Inside the window the manual gateway accepts the portal-side cancel.
        $record->update(['ack_date' => now()->subHours(2)]);
        $this->post(route('sales-invoices.einvoice.cancel', $invoice), ['cancel_reason' => '2', 'cancel_remark' => 'Typo', 'portal_cancel_confirmed' => 1])
            ->assertRedirect();
        $this->assertSame(SalesInvoiceEInvoice::STATUS_CANCELLED, $record->fresh()->status);
    }

    public function test_the_http_gateway_registers_from_the_endpoints_answer(): void
    {
        config([
            'services.einvoice.provider' => 'http',
            'services.einvoice.endpoint' => 'https://gsp.example.test/einvoice',
            'services.einvoice.token' => 'token-123',
        ]);
        Http::fake([
            'gsp.example.test/*' => Http::response([
                'Irn' => strtoupper(hash('sha256', 'gsp-irn')),
                'AckNo' => '1625', 'AckDt' => '26/10/2026 11:20:00',
                'SignedInvoice' => 'c2lnbmVkLWludm9pY2U=',
                'SignedQRCode' => 'eyJhbGciOiJSUzI1NiJ9.qr.signature',
            ]),
        ]);

        $this->office();
        $invoice = $this->invoice();
        $this->post(route('sales-invoices.einvoice.generate', $invoice))->assertRedirect();

        $record = $invoice->fresh()->eInvoice;
        $this->assertTrue($record->isRegistered());
        $this->assertSame('http', $record->provider);
        $this->assertSame(strtoupper(hash('sha256', 'gsp-irn')), $record->irn);
        $this->assertSame('eyJhbGciOiJSUzI1NiJ9.qr.signature', $record->signed_qr_code);

        Http::assertSent(function ($request) {
            return $request->hasHeader('Authorization', 'Bearer token-123')
                && $request['Version'] === '1.1'
                && $request['TranDtls']['SupTyp'] === 'B2B';
        });
    }

    public function test_ambiguous_gateway_timeout_does_not_allow_invoice_mutation_or_silent_retry(): void
    {
        $this->office();
        $invoice = $this->invoice();
        config(['services.einvoice.provider' => 'http', 'services.einvoice.endpoint' => 'https://example.test/irn']);
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new \Illuminate\Http\Client\ConnectionException('timeout after send');
        });
        $this->post(route('sales-invoices.einvoice.generate', $invoice))->assertRedirect()->assertSessionHas('error');
        $record = $invoice->fresh()->eInvoice;
        $this->assertSame('submitting', $record->status);
        $this->assertStringContainsString('portal', strtolower((string) $record->error));
        $this->assertTrue(app(\App\Services\SalesInvoiceAdjustment::class)->isLocked($invoice->fresh()));
        $this->post(route('sales-invoices.einvoice.generate', $invoice))->assertRedirect()->assertSessionHas('error');
        $this->assertSame(1, $attempts);
    }


    public function test_manual_cancellation_requires_confirmation_of_the_external_portal_action(): void
    {
        $this->office();
        $invoice = $this->invoice();
        $this->post(route('sales-invoices.einvoice.generate', $invoice));
        $record = $invoice->fresh()->eInvoice;
        $record->update(['status' => 'registered', 'irn' => str_repeat('A', 64), 'ack_date' => now()]);
        $this->post(route('sales-invoices.einvoice.cancel', $invoice), ['cancel_reason' => '2'])
            ->assertSessionHasErrors('portal_cancel_confirmed');
        $this->assertTrue($record->fresh()->isRegistered());
        $this->post(route('sales-invoices.einvoice.cancel', $invoice), [
            'cancel_reason' => '2', 'portal_cancel_confirmed' => 1,
        ])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $record->fresh()->status);
    }


    public function test_unconfirmed_http_submission_needs_a_wait_and_an_audited_portal_lookup_to_unlock(): void
    {
        $operator = $this->office();
        $invoice = $this->invoice();
        config(['services.einvoice.provider' => 'http', 'services.einvoice.endpoint' => 'https://example.test/irn']);
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timeout after send'));
        $this->post(route('sales-invoices.einvoice.generate', $invoice))->assertSessionHas('error');
        $record = $invoice->fresh()->eInvoice;
        $url = '/sales-invoices/'.$invoice->id.'/e-invoice/confirm-no-irn';
        $this->post($url, [])->assertSessionHasErrors(['portal_no_irn_confirmed', 'lookup_reference']);
        $this->post($url, ['portal_no_irn_confirmed' => 1, 'lookup_reference' => 'Portal and GSP lookup 123'])
            ->assertSessionHas('error');
        $this->assertSame('submitting', $record->fresh()->status);
        $this->travel(6)->minutes();
        $this->post($url, ['portal_no_irn_confirmed' => 1, 'lookup_reference' => 'Portal and GSP lookup 123'])
            ->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame('failed', $record->fresh()->status);
        $this->assertFalse(app(\App\Services\SalesInvoiceAdjustment::class)->isLocked($invoice->fresh()));
        $audit = \App\Models\AuditLog::where('event', 'sales_invoice.einvoice.no_irn_confirmed')->firstOrFail();
        $this->assertSame($operator->id, $audit->actor_id);
        $this->assertSame('Portal and GSP lookup 123', $audit->context['lookup_reference']);
        $this->assertSame($invoice->id, $audit->auditable_id);
        $this->travelBack();
    }

    public function test_no_irn_confirmation_cannot_clear_a_recorded_irn(): void
    {
        $this->office();
        $invoice = $this->invoice();
        $this->post(route('sales-invoices.einvoice.generate', $invoice));
        $record = $invoice->fresh()->eInvoice;
        $record->update(['status' => 'registered', 'irn' => str_repeat('B', 64), 'ack_date' => now()]);
        $this->travel(6)->minutes();
        $this->post('/sales-invoices/'.$invoice->id.'/e-invoice/confirm-no-irn', [
            'portal_no_irn_confirmed' => 1, 'lookup_reference' => 'Portal lookup 456',
        ])->assertSessionHas('error');
        $this->assertTrue($record->fresh()->isRegistered());
        $this->travelBack();
    }


    public function test_gateway_response_with_invalid_irn_remains_unconfirmed(): void
    {
        $this->office();
        $invoice = $this->invoice();
        config(['services.einvoice.provider' => 'http', 'services.einvoice.endpoint' => 'https://example.test/irn']);
        Http::fake(['example.test/*' => Http::response(['Irn' => 'invalid'], 200)]);
        $this->post(route('sales-invoices.einvoice.generate', $invoice))->assertSessionHas('error');
        $this->assertSame('submitting', $invoice->fresh()->eInvoice->status);
        $this->assertTrue(app(\App\Services\SalesInvoiceAdjustment::class)->isLocked($invoice->fresh()));
    }


    public function test_http_cancellation_requires_positive_gateway_confirmation(): void
    {
        $this->office();
        $invoice = $this->invoice();
        $this->post(route('sales-invoices.einvoice.generate', $invoice));
        $record = $invoice->fresh()->eInvoice;
        $record->update(['status' => 'registered', 'irn' => str_repeat('E', 64), 'ack_date' => now()]);
        config(['services.einvoice.provider' => 'http', 'services.einvoice.endpoint' => 'https://example.test/irn']);
        $confirmed = false;
        Http::fake(function () use (&$confirmed) {
            return Http::response($confirmed
                ? ['status' => 'cancelled', 'irn' => str_repeat('E', 64)]
                : ['error' => 'Not cancelled'], 200);
        });
        $this->post(route('sales-invoices.einvoice.cancel', $invoice), ['cancel_reason' => '2'])
            ->assertSessionHas('error');
        $this->assertTrue($record->fresh()->isRegistered());
        $confirmed = true;
        $this->post(route('sales-invoices.einvoice.cancel', $invoice), ['cancel_reason' => '2'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $record->fresh()->status);
    }

    public function test_already_cancelled_irn_can_be_reconciled_after_window_without_calling_gateway(): void
    {
        $this->office();
        $invoice = $this->invoice();
        $this->post(route('sales-invoices.einvoice.generate', $invoice));
        $record = $invoice->fresh()->eInvoice;
        $record->update(['status' => 'registered', 'irn' => str_repeat('F', 64), 'ack_date' => now()->subHours(30)]);
        config(['services.einvoice.provider' => 'http', 'services.einvoice.endpoint' => 'https://example.test/irn']);
        Http::fake();
        $data = ['portal_cancel_confirmed' => 1, 'lookup_reference' => 'GST portal cancellation 555',
            'portal_cancelled_at' => now()->subHours(28)->format('Y-m-d H:i:s'), 'cancel_reason' => '2'];
        $url = '/sales-invoices/'.$invoice->id.'/e-invoice/confirmed-cancellation';
        $this->post($url, [])->assertSessionHasErrors(['portal_cancel_confirmed', 'lookup_reference', 'portal_cancelled_at', 'cancel_reason']);
        $this->post($url, $data)->assertSessionHasNoErrors()->assertSessionHas('status');
        $this->assertSame('cancelled', $record->fresh()->status);
        $this->assertFalse(app(\App\Services\SalesInvoiceAdjustment::class)->isLocked($invoice->fresh()));
        $audit = \App\Models\AuditLog::where('event', 'sales_invoice.einvoice.cancellation_confirmed')->firstOrFail();
        $this->assertSame($data['lookup_reference'], $audit->context['lookup_reference']);
        Http::assertNothingSent();
    }

    public function test_inflight_gateway_cannot_be_cleared_by_a_late_no_irn_assertion(): void
    {
        $actor = $this->office();
        $invoice = $this->invoice();
        config(['services.einvoice.provider' => 'http', 'services.einvoice.endpoint' => 'https://example.test/irn']);
        $blocked = false;
        Http::fake(function () use ($actor, $invoice, &$blocked) {
            // Simulate a worker paused inside the provider call, longer than the
            // configured timeout and the old five-minute reconciliation wait.
            $this->travel(6)->minutes();
            try {
                app(\App\Services\EInvoice\EInvoiceRegistration::class)->confirmNoIrn(
                    $invoice->fresh()->eInvoice, 'Checked portal and provider 123', true, $actor);
            } catch (\DomainException $error) {
                $blocked = true;
            }
            return Http::response(['Irn' => str_repeat('A', 64)]);
        });
        $this->post(route('sales-invoices.einvoice.generate', $invoice))->assertRedirect();
        $this->assertTrue($blocked, 'A still-running gateway call must not be cleared as no IRN.');
        $this->assertTrue($invoice->fresh()->eInvoice->isRegistered());
        $this->assertTrue(app(\App\Services\SalesInvoiceAdjustment::class)->isLocked($invoice->fresh()));
        $this->travelBack();
    }

    public function test_inflight_gateway_cannot_accept_off_band_acknowledgement_before_its_response(): void
    {
        $actor = $this->office();
        $invoice = $this->invoice();
        config(['services.einvoice.provider' => 'http', 'services.einvoice.endpoint' => 'https://example.test/irn']);
        $blocked = false;
        Http::fake(function () use ($actor, $invoice, &$blocked) {
            $this->travel(6)->minutes();
            try {
                app(\App\Services\EInvoice\EInvoiceRegistration::class)->recordPortalAcknowledgement(
                    $invoice->fresh()->eInvoice, ['irn' => str_repeat('B', 64)], $actor);
            } catch (\DomainException $error) {
                $blocked = true;
            }
            return Http::response(['Irn' => str_repeat('C', 64)]);
        });
        $this->post(route('sales-invoices.einvoice.generate', $invoice))->assertRedirect();
        $this->assertTrue($blocked, 'A concurrent acknowledgement could hide a different late gateway IRN.');
        $this->assertSame(str_repeat('C', 64), $invoice->fresh()->eInvoice->irn);
        $this->assertTrue(app(\App\Services\SalesInvoiceAdjustment::class)->isLocked($invoice->fresh()));
        $this->travelBack();
    }

    public function test_gateway_result_and_completion_marker_roll_back_together_if_the_audit_write_fails(): void
    {
        $actor = $this->office();
        $invoice = $this->invoice();
        config(['services.einvoice.provider' => 'http', 'services.einvoice.endpoint' => 'https://example.test/irn']);
        Http::fake(['example.test/*' => Http::response(['error' => 'uncertain'], 200)]);
        \App\Models\AuditLog::creating(function ($log) {
            if ($log->event === 'sales_invoice.einvoice.gateway_result') throw new \RuntimeException('Simulated audit failure');
        });
        try {
            try {
                app(\App\Services\EInvoice\EInvoiceRegistration::class)->generate($invoice, $actor);
                $this->fail('The audit failure must abort the result transaction.');
            } catch (\RuntimeException $error) {
                $this->assertSame('Simulated audit failure', $error->getMessage());
            }
            $record = $invoice->fresh()->eInvoice;
            $this->assertSame('submitting', $record->status);
            $this->assertNull($record->gateway_finished_at);
            $this->assertTrue(app(\App\Services\SalesInvoiceAdjustment::class)->isLocked($invoice->fresh()));
            $this->travel(6)->minutes();
            try {
                app(\App\Services\EInvoice\EInvoiceRegistration::class)->confirmNoIrn($record, 'Portal lookup 456', true, $actor);
                $this->fail('An uncommitted gateway result must not be treated as finished.');
            } catch (\DomainException $error) {
                $this->assertStringContainsString('not recorded', $error->getMessage());
            }
        } finally {
            \App\Models\AuditLog::flushEventListeners();
            $this->travelBack();
        }
    }

    public function test_missing_audit_register_prevents_any_http_registration_or_cancellation_attempt(): void
    {
        $this->office();
        $invoice = $this->invoice();
        config(['services.einvoice.provider' => 'http', 'services.einvoice.endpoint' => 'https://example.test/irn']);
        Http::fake();
        \Illuminate\Support\Facades\Schema::drop('audit_logs');
        $this->post(route('sales-invoices.einvoice.generate', $invoice))->assertSessionHas('error');
        $this->assertNull($invoice->fresh()->eInvoice);
        Http::assertNothingSent();
        $record = SalesInvoiceEInvoice::create(['sales_invoice_id' => $invoice->id, 'status' => 'registered',
            'provider' => 'http', 'irn' => str_repeat('F', 64), 'ack_date' => now()]);
        $this->post(route('sales-invoices.einvoice.cancel', $invoice), ['cancel_reason' => '2'])->assertSessionHas('error');
        $this->assertTrue($record->fresh()->isRegistered());
        Http::assertNothingSent();
    }

    public function test_rejected_audit_insert_rolls_back_the_gateway_completion_marker(): void
    {
        $actor = $this->office();
        $invoice = $this->invoice();
        config(['services.einvoice.provider' => 'http', 'services.einvoice.endpoint' => 'https://example.test/irn']);
        Http::fake(['example.test/*' => Http::response(['error' => 'uncertain'], 200)]);
        \App\Models\AuditLog::creating(fn ($log) => $log->event === 'sales_invoice.einvoice.gateway_result' ? false : null);
        try {
            $failure = null;
            try {
                app(\App\Services\EInvoice\EInvoiceRegistration::class)->generate($invoice, $actor);
            } catch (\RuntimeException $error) {
                $failure = $error;
            }
            $this->assertNotNull($failure, 'A rejected audit insert must abort the result transaction.');
            $this->assertStringContainsString('audit', strtolower($failure->getMessage()));
            $record = $invoice->fresh()->eInvoice;
            $this->assertSame('submitting', $record->status);
            $this->assertNull($record->gateway_finished_at);
        } finally {
            \App\Models\AuditLog::flushEventListeners();
        }
    }

}
