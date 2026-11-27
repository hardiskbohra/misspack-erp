<?php

namespace App\Services\EInvoice;

use App\Models\SalesInvoice;
use App\Models\SalesInvoiceEInvoice;
use App\Models\User;
use App\Services\AuditTrail;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * The one writer of `sales_invoice_e_invoices`.
 *
 * The moving parts meet here and only here: the payload builder (what we ask),
 * the configured gateway (who completes it), the audit trail (who did it) and
 * the record itself (what the portal said). Controllers call these three
 * verbs — generate, record, cancel — and the UI never touches the gateway or
 * the schema directly, so the day the provider changes from `manual` to
 * `http`, only the gateway line under `gateway()` knows.
 */
final class EInvoiceRegistration
{
    public function __construct(private readonly AuditTrail $audit) {}

    /** The configured provider for this environment. */
    public function gateway(): EInvoiceGateway
    {
        $provider = (string) config('services.einvoice.provider', 'manual');

        return match ($provider) {
            'http' => new HttpGateway(
                (string) config('services.einvoice.endpoint'),
                config('services.einvoice.token'),
                (int) config('services.einvoice.timeout', 30),
            ),
            default => new ManualGateway(),
        };
    }

    /**
     * Build the payload and either register it (http) or park it pending the
     * portal's acknowledgement (manual). Returns the record; refuses with a
     * DomainException whose message lists every fixable reason when the
     * invoice is not e-registerable.
     */
    public function generate(SalesInvoice $invoice, User $actor): SalesInvoiceEInvoice
    {
        $gateway = $this->gateway();
        // A remote registration may succeed even when its response is lost.
        // Persist an in-flight marker before the call, so edits/deletion and a
        // second submission cannot race an unknown external outcome.
        $record = DB::transaction(function () use ($invoice, $actor, $gateway) {
            $current = SalesInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            $payload = (new EInvoicePayload($current))->build();
            $record = SalesInvoiceEInvoice::where('sales_invoice_id', $current->id)->lockForUpdate()->first()
                ?: new SalesInvoiceEInvoice(['sales_invoice_id' => $current->id]);
            if ($record->exists && ($record->isRegistered() || $record->status === SalesInvoiceEInvoice::STATUS_SUBMITTING)) {
                throw new DomainException('This invoice already has an active or unconfirmed registration. Check the portal before submitting again.');
            }
            $record->fill([
                'status' => $gateway->name() === 'http' ? SalesInvoiceEInvoice::STATUS_SUBMITTING : SalesInvoiceEInvoice::STATUS_PENDING,
                'provider' => $gateway->name(), 'request_payload' => $payload,
                'response_payload' => null, 'error' => null, 'gateway_finished_at' => null, 'irn' => null, 'ack_no' => null, 'ack_date' => null,
                'signed_invoice' => null, 'signed_qr_code' => null,
                'cancelled_at' => null, 'cancel_reason' => null, 'cancel_remark' => null,
            ])->save();
            $this->audit->requiredEvent('sales_invoice.einvoice.generated', [
                'auditable_type' => SalesInvoice::class, 'auditable_id' => $current->id,
                'actor_type' => 'office_user', 'actor_id' => $actor->id,
                'actor_name' => $actor->name, 'actor_identifier' => $actor->email,
                'context' => ['provider' => $gateway->name(), 'status' => $record->status],
            ]);
            return $record;
        });
        if ($gateway->name() !== 'http') return $record;

        try {
            $result = $gateway->register($record->request_payload);
        } catch (\Throwable $error) {
            // A timeout is not evidence of rejection by the GST network.
            $result = EInvoiceResult::failed('The gateway response was not confirmed. Check the GST portal before retrying or changing this invoice.');
        }
        return DB::transaction(function () use ($record, $actor, $result) {
            SalesInvoice::whereKey($record->sales_invoice_id)->lockForUpdate()->firstOrFail();
            $current = SalesInvoiceEInvoice::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== SalesInvoiceEInvoice::STATUS_SUBMITTING) {
                throw new DomainException('The registration state changed. Check the GST portal before retrying.');
            }
            // Only the worker that actually received (or timed out on) this
            // call may mark it finished. The result, marker and audit commit
            // together; a failed audit leaves the invoice protected.
            $current->gateway_finished_at = now();
            if ($result->ok && $result->irn && preg_match('/^[0-9A-Fa-f]{64}$/', $result->irn)) {
                $this->applyRegistration($current, $result, $actor->id);
            } else {
                // Even a provider error can follow an external submission.
                $current->error = ($result->error ?: 'The gateway did not confirm an IRN.').' Check the GST portal before retrying or changing this invoice.';
                $current->response_payload = $result->rawResponse;
            }
            $current->save();
            $this->audit->requiredEvent('sales_invoice.einvoice.gateway_result', [
                'auditable_type' => SalesInvoice::class, 'auditable_id' => $current->sales_invoice_id,
                'actor_type' => 'office_user', 'actor_id' => $actor->id,
                'actor_name' => $actor->name, 'actor_identifier' => $actor->email,
                'context' => ['provider' => 'http', 'status' => $current->status],
            ]);
            return $current;
        });
    }

    /**
     * Record the acknowledgement the portal handed back on the manual path
     * (IRN is the 64-character SHA-256 the portal prints; anything shorter is
     * not an IRN). Also used as the admin override when a gateway result was
     * captured off-band.
     */
    public function recordPortalAcknowledgement(SalesInvoiceEInvoice $record, array $data, User $actor): SalesInvoiceEInvoice
    {
        return DB::transaction(function () use ($record, $data, $actor) {
            SalesInvoice::whereKey($record->sales_invoice_id)->lockForUpdate()->firstOrFail();
            $record = SalesInvoiceEInvoice::whereKey($record->id)->lockForUpdate()->firstOrFail();
            return $this->recordLocked($record, $data, $actor);
        });
    }

    private function recordLocked(SalesInvoiceEInvoice $record, array $data, User $actor): SalesInvoiceEInvoice
    {
        if (! in_array($record->status, [SalesInvoiceEInvoice::STATUS_PENDING, SalesInvoiceEInvoice::STATUS_SUBMITTING], true) && ! $record->isRegistered()) {
            throw new DomainException('Only a pending registration can accept a portal acknowledgement.');
        }
        if ($record->status === SalesInvoiceEInvoice::STATUS_SUBMITTING && $record->provider === 'http' && ! $record->gateway_finished_at) {
            throw new DomainException('The ERP has not recorded the gateway call finishing. Wait for it to return; if the worker stopped, ask an administrator to reconcile it safely.');
        }

        $irn = strtoupper(trim($data['irn'] ?? ''));
        if (! preg_match('/^[0-9A-F]{64}$/', $irn)) {
            throw new DomainException('An IRN is exactly 64 hexadecimal characters — that value is not an IRN.');
        }
        if ($record->isRegistered() && strtoupper((string) $record->irn) !== $irn) {
            throw new DomainException('An active IRN cannot be replaced. Cancel it on the portal and record the confirmation first.');
        }

        $clashes = SalesInvoiceEInvoice::query()
            ->where('irn', $irn)->where('id', '!=', $record->id)->exists();
        if ($clashes) {
            throw new DomainException('That IRN is already recorded against another invoice.');
        }

        $ackDate = null;
        if (! empty($data['ack_date'])) {
            $ackDate = strtotime((string) $data['ack_date']);
            if ($ackDate === false) {
                throw new DomainException('The acknowledgement date could not be read.');
            }
        }

        $record->fill([
            'status' => SalesInvoiceEInvoice::STATUS_REGISTERED,
            'irn' => $irn,
            'ack_no' => $data['ack_no'] ?? null,
            'ack_date' => $ackDate ? now()->setTimestamp($ackDate) : now(),
            'signed_invoice' => $data['signed_invoice'] ?? null,
            'signed_qr_code' => $data['signed_qr_code'] ?? null,
            'registered_by' => $actor->id,
            'error' => null,
        ])->save();

        $this->audit->requiredEvent('sales_invoice.einvoice.registered', [
            'auditable_type' => SalesInvoice::class,
            'auditable_id' => $record->sales_invoice_id,
            'actor_type' => 'office_user', 'actor_id' => $actor->id,
            'actor_name' => $actor->name, 'actor_identifier' => $actor->email,
            'context' => ['irn_tail' => substr($irn, -8), 'provider' => $record->provider],
        ]);

        return $record;
    }

    /**
     * Reconcile an unknown HTTP outcome only after the gateway has had time
     * to finish and the operator has independently checked both portal and
     * provider. An assertion is not an API verification or a cancellation.
     */
    public function confirmNoIrn(SalesInvoiceEInvoice $record, string $reference, bool $confirmed, User $actor): SalesInvoiceEInvoice
    {
        return DB::transaction(function () use ($record, $reference, $confirmed, $actor) {
            SalesInvoice::whereKey($record->sales_invoice_id)->lockForUpdate()->firstOrFail();
            $record = SalesInvoiceEInvoice::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if ($record->status !== SalesInvoiceEInvoice::STATUS_SUBMITTING || $record->irn) {
                throw new DomainException('Only an unconfirmed submission without a recorded IRN can use this reconciliation.');
            }
            if (! $record->gateway_finished_at) {
                throw new DomainException('The ERP has not recorded the gateway call finishing. Wait for it to return; if the worker stopped, ask an administrator to reconcile it safely.');
            }
            $wait = max(300, (int) config('services.einvoice.timeout', 30) + 60);
            if ($record->gateway_finished_at->copy()->addSeconds($wait)->greaterThan(now())) {
                throw new DomainException('Wait at least five minutes after the gateway call finishes, then check the portal and GSP again.');
            }
            if (! $confirmed || mb_strlen(trim($reference)) < 8) {
                throw new DomainException('Confirm the portal and GSP check and provide its lookup reference.');
            }
            if (! \Illuminate\Support\Facades\Schema::hasTable('audit_logs')) {
                throw new DomainException('The audit register is required before reconciling an unconfirmed registration.');
            }
            $previousError = $record->error;
            $record->fill(['status' => SalesInvoiceEInvoice::STATUS_FAILED,
                'error' => 'An office operator confirmed that no IRN was found on the portal and GSP. This is not an automatic portal verification.'])->save();
            $this->audit->requiredEvent('sales_invoice.einvoice.no_irn_confirmed', [
                'auditable_type' => SalesInvoice::class, 'auditable_id' => $record->sales_invoice_id,
                'actor_type' => 'office_user', 'actor_id' => $actor->id,
                'actor_name' => $actor->name, 'actor_identifier' => $actor->email,
                'context' => ['provider' => $record->provider, 'lookup_reference' => trim($reference),
                    'previous_error' => $previousError, 'portal_checked_by_office' => true],
            ]);
            return $record;
        });
    }

    /** Record a cancellation that already occurred on the portal, even if observed later. */
    public function recordConfirmedCancellation(SalesInvoiceEInvoice $record, array $data, User $actor): SalesInvoiceEInvoice
    {
        return DB::transaction(function () use ($record, $data, $actor) {
            SalesInvoice::whereKey($record->sales_invoice_id)->lockForUpdate()->firstOrFail();
            $record = SalesInvoiceEInvoice::whereKey($record->id)->lockForUpdate()->firstOrFail();
            if (! $record->isRegistered() || ! $record->irn || $record->cancelled_at) {
                throw new DomainException('Only an active recorded IRN can have its external cancellation reconciled.');
            }
            $reference = trim((string) ($data['lookup_reference'] ?? ''));
            $reason = (string) ($data['cancel_reason'] ?? '');
            if (empty($data['portal_cancel_confirmed']) || mb_strlen($reference) < 8
                || ! array_key_exists($reason, SalesInvoiceEInvoice::CANCEL_REASONS) || empty($data['portal_cancelled_at'])) {
                throw new DomainException('Confirm the external cancellation and provide its portal evidence, date and reason.');
            }
            try {
                $cancelledAt = \Carbon\Carbon::parse($data['portal_cancelled_at']);
            } catch (\Throwable $error) {
                throw new DomainException('The portal cancellation date could not be read.');
            }
            if ($cancelledAt->isFuture() || ($record->ack_date && $cancelledAt->lessThan($record->ack_date))) {
                throw new DomainException('The cancellation time must be after the acknowledgement and not in the future.');
            }
            if (! \Illuminate\Support\Facades\Schema::hasTable('audit_logs')) {
                throw new DomainException('The audit register is required before recording a portal cancellation.');
            }
            $record->fill(['status' => SalesInvoiceEInvoice::STATUS_CANCELLED, 'cancelled_at' => $cancelledAt,
                'cancel_reason' => $reason, 'cancel_remark' => $data['cancel_remark'] ?? null])->save();
            $this->audit->requiredEvent('sales_invoice.einvoice.cancellation_confirmed', [
                'auditable_type' => SalesInvoice::class, 'auditable_id' => $record->sales_invoice_id,
                'actor_type' => 'office_user', 'actor_id' => $actor->id,
                'actor_name' => $actor->name, 'actor_identifier' => $actor->email,
                'context' => ['irn_tail' => substr($record->irn, -8), 'lookup_reference' => $reference,
                    'cancel_reason' => $reason, 'portal_cancelled_at' => $cancelledAt->toIso8601String(),
                    'portal_action_confirmed_by_office' => true],
            ]);
            return $record;
        });
    }

    /**
     * Cancel a registration. The portal's own rule — within twenty-four hours
     * of the acknowledgement — is enforced on every path, manual included,
     * because a cancelled IRN and an ERP that still shows it is a reconciliation
     * that never closes. Past the window the correct instrument is a credit note.
     */
    public function cancel(SalesInvoiceEInvoice $record, string $reason, ?string $remark, User $actor, bool $portalConfirmed = false): SalesInvoiceEInvoice
    {
        return DB::transaction(function () use ($record, $reason, $remark, $actor, $portalConfirmed) {
            SalesInvoice::whereKey($record->sales_invoice_id)->lockForUpdate()->firstOrFail();
            $record = SalesInvoiceEInvoice::whereKey($record->id)->lockForUpdate()->firstOrFail();
            return $this->cancelLocked($record, $reason, $remark, $actor, $portalConfirmed);
        });
    }

    private function cancelLocked(SalesInvoiceEInvoice $record, string $reason, ?string $remark, User $actor, bool $portalConfirmed): SalesInvoiceEInvoice
    {
        if (! $record->isRegistered() || $record->cancelled_at !== null) {
            throw new DomainException('Only a registered e-invoice can be cancelled.');
        }
        if (! array_key_exists($reason, SalesInvoiceEInvoice::CANCEL_REASONS)) {
            throw new DomainException('The cancel reason must be one of the portal codes 1–4.');
        }
        if (! $record->isCancellable()) {
            throw new DomainException('The portal accepts cancellations only within '
                . SalesInvoiceEInvoice::CANCEL_WINDOW_HOURS . ' hours of the acknowledgement — issue a credit note instead.');
        }

        $gateway = $this->gateway();
        if ($gateway->name() === 'manual' && ! $portalConfirmed) {
            throw new DomainException('Confirm that the GST portal has already cancelled this IRN before recording cancellation.');
        }
        // Do not contact the provider when the corresponding audit cannot be
        // written; a cancellation is an external action that cannot be rolled back.
        if (! \Illuminate\Support\Facades\Schema::hasTable('audit_logs')) {
            throw new DomainException('The audit register is required before requesting or recording cancellation.');
        }
        try {
            $result = $gateway->cancel($record, $reason, $remark);
        } catch (\Throwable $error) {
            throw new DomainException('The gateway did not confirm cancellation. Check the GST portal before recording it; the IRN remains protected.');
        }
        if (! $result->ok) {
            throw new DomainException($result->error ?? 'The provider refused the cancellation.');
        }

        $record->fill([
            'status' => SalesInvoiceEInvoice::STATUS_CANCELLED,
            'cancelled_at' => now(),
            'cancel_reason' => $reason,
            'cancel_remark' => $remark,
            'response_payload' => $result->rawResponse ?? $record->response_payload,
        ])->save();

        $this->audit->requiredEvent('sales_invoice.einvoice.cancelled', [
            'auditable_type' => SalesInvoice::class,
            'auditable_id' => $record->sales_invoice_id,
            'actor_type' => 'office_user', 'actor_id' => $actor->id,
            'actor_name' => $actor->name, 'actor_identifier' => $actor->email,
            'context' => ['cancel_reason' => $reason, 'provider' => $gateway->name(), 'portal_action_confirmed_by_office' => $gateway->name() === 'manual' && $portalConfirmed],
        ]);

        return $record;
    }

    private function applyRegistration(SalesInvoiceEInvoice $record, EInvoiceResult $result, int $actorId): void
    {
        if (! $result->ok) {
            $record->fill([
                'status' => SalesInvoiceEInvoice::STATUS_FAILED,
                'error' => $result->error ?? 'Registration failed.',
                'response_payload' => $result->rawResponse,
            ]);

            return;
        }

        if ($result->ok && ! $result->needsManualFinish && $result->irn) {
            $record->fill([
                'status' => SalesInvoiceEInvoice::STATUS_REGISTERED,
                'irn' => $result->irn,
                'ack_no' => $result->ackNo,
                'ack_date' => $result->ackDate ?? now(),
                'signed_invoice' => $result->signedInvoice,
                'signed_qr_code' => $result->signedQrCode,
                'registered_by' => $actorId,
                'response_payload' => $result->rawResponse,
            ]);

            return;
        }

        // needsManualFinish: payload parked, awaiting portal acknowledgement.
    }
}
