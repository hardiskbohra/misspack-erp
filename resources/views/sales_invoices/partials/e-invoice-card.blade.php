{{--
    The e-invoice (IRN/QR) card on a tax invoice's record page.

    Four states, one card:
      - no record        → pre-flight reasons (if any) or the generate button
      - pending          → the payload to copy out, plus the form that records
                           the portal's IRN/Ack/QR back (the manual provider)
      - registered       → IRN, acknowledgement and the QR; cancel inside the
                           portal's 24-hour window
      - failed/cancelled → what happened and the only honest next step

    `$eInvoiceIssues` is computed by the controller; `$invoice->eInvoice` is
    the registration row or null. Renders only for tax invoices — the caller
    guards that, so nothing here re-asks "is this taxable".
--}}
@php
    /* Passed by the controller after a hasTable guard — a test database that
       predates the table must still open this page. */
    $eInv = $eInvoice ?? null;
    $cancelReasons = \App\Models\SalesInvoiceEInvoice::CANCEL_REASONS;
    $manualCancellation = config('services.einvoice.provider', 'manual') !== 'http';
@endphp

<section class="master-card master-section" id="eInvoiceCard" aria-labelledby="eInvoiceTitle">
    <div class="master-section-head">
        <div>
            <h2 class="master-section-title" id="eInvoiceTitle"><i class="fas fa-qrcode" aria-hidden="true"></i> E-invoice (IRN/QR)</h2>
            <p class="master-sub">GST-network registration: the Invoice Reference Number and signed QR the law
                expects on a tax invoice when turnover crosses the e-invoice threshold.</p>
        </div>
        @if ($eInv)
            <span class="master-chip si-status-{{ $eInv->status === 'registered' ? 'positive' : ($eInv->status === 'cancelled' ? 'neutral' : 'warning') }}">
                {{ ucfirst($eInv->status) }}@if ($eInv->provider) · via {{ $eInv->provider }} @endif
            </span>
        @endif
    </div>

    @unless ($eInv)
        @if ($eInvoiceIssues)
            <div class="master-alert master-alert-danger"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                <span><strong>Not registerable yet:</strong>
                    <ul style="margin:6px 0 0 18px;">@foreach ($eInvoiceIssues as $issue)<li>{{ $issue }}</li>@endforeach</ul>
                </span>
            </div>
        @else
            <p class="master-help">The invoice passes every pre-check (seller/buyer GSTIN, HSN on every line, place
                of supply). Generating builds the NIC-schema JSON and, on the manual path, holds it here for you to
                register on the e-invoice portal.</p>
            <form method="POST" action="{{ route('sales-invoices.einvoice.generate', $invoice) }}">
                @csrf
                <button type="submit" class="master-btn master-btn-primary"><i class="fas fa-bolt" aria-hidden="true"></i> Generate e-invoice payload</button>
            </form>
        @endif
    @else
        @if ($eInv->status === \App\Models\SalesInvoiceEInvoice::STATUS_FAILED)
            <div class="master-alert master-alert-danger"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                <span><strong>Registration failed:</strong> {{ $eInv->error }}</span></div>
            <form method="POST" action="{{ route('sales-invoices.einvoice.generate', $invoice) }}">
                @csrf
                <button type="submit" class="master-btn master-btn-primary"><i class="fas fa-rotate" aria-hidden="true"></i> Try again</button>
            </form>
        @elseif ($eInv->isRegistered())
            <div class="master-grid-2">
                <div class="master-field"><span class="master-label">IRN</span>
                    <code class="set-hsn-code" style="word-break: break-all;">{{ $eInv->irn }}</code></div>
                <div class="master-field"><span class="master-label">Acknowledgement</span>
                    <p>{{ $eInv->ack_no ?: '—' }}@if ($eInv->ack_date) · {{ $eInv->ack_date->format('d M Y H:i') }} @endif</p></div>
            </div>
            @if ($eInv->signed_qr_code)
                <div class="si-einvoice-qr" data-einvoice-qr>{{ $eInv->signed_qr_code }}</div>
                <p class="master-help">This QR verifies the invoice offline with the IRN: verify apps. It also prints
                    on the invoice document.</p>
            @endif

            @if ($eInv->isCancellable())
                <details class="si-details">
                    <summary class="master-btn master-btn-light master-btn-sm"><i class="fas fa-ban" aria-hidden="true"></i> {{ $manualCancellation ? 'Record portal cancellation' : 'Cancel this IRN' }}</summary>
                    <form method="POST" action="{{ route('sales-invoices.einvoice.cancel', $invoice) }}" class="master-form"
                        onsubmit="return confirm('{{ $manualCancellation ? 'Record that this IRN has already been cancelled on the GST portal?' : 'Request IRN cancellation through the configured gateway?' }}');">
                        @csrf
                        <div class="master-form-grid is-two">
                            <div class="master-field">
                                <label class="master-label" for="cancelReason">Reason (portal codes)</label>
                                <select class="master-select" id="cancelReason" name="cancel_reason">
                                    @foreach ($cancelReasons as $code => $label)
                                        <option value="{{ $code }}">{{ $code }} — {{ $label }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="master-field">
                                <label class="master-label" for="cancelRemark">Remark (optional, ≤100 chars)</label>
                                <input class="master-input" id="cancelRemark" name="cancel_remark" maxlength="100">
                            </div>
                        </div>
                        @if ($manualCancellation)
                            <p class="master-help">Cancel the IRN on the GST portal first. This form records your confirmation; it does not contact the portal.</p>
                            <label><input type="checkbox" name="portal_cancel_confirmed" value="1" required> I have confirmed the IRN was cancelled on the GST portal.</label>
                            <p class="master-field-error">@error('portal_cancel_confirmed'){{ $message }}@enderror</p>
                        @endif
                        <button type="submit" class="master-btn master-btn-danger">{{ $manualCancellation ? 'Record confirmed cancellation' : 'Request cancellation' }}</button>
                    </form>
                </details>
            @elseif ($eInv->cancelled_at === null && $eInv->ack_date)
                <p class="master-help">The portal's 24-hour cancellation window closed
                    {{ $eInv->ack_date->copy()->addHours(24)->format('d M Y H:i') }} — corrections now move through a credit note.</p>
            @endif
            @if (! $eInv->isCancellable() || ! $manualCancellation)
                <details class="si-details">
                    <summary class="master-btn master-btn-light master-btn-sm">Record an already confirmed portal cancellation</summary>
                    <p class="master-help">Use only after this IRN has already been cancelled on the GST portal. This records external evidence, even if entered after the request window; it does not send a cancellation request.</p>
                    <form method="POST" action="{{ route('sales-invoices.einvoice.confirmed-cancellation', $invoice) }}" class="master-form">
                        @csrf
                        <div class="master-form-grid is-two">
                            <div class="master-field"><label class="master-label" for="confirmedCancelReference">Portal cancellation reference / evidence</label>
                                <input class="master-input" id="confirmedCancelReference" name="lookup_reference" minlength="8" maxlength="200" required></div>
                            <div class="master-field"><label class="master-label" for="confirmedCancelTime">Portal cancellation date and time</label>
                                <input class="master-input" id="confirmedCancelTime" name="portal_cancelled_at" type="datetime-local" required></div>
                            <div class="master-field"><label class="master-label" for="confirmedCancelReason">Portal reason</label>
                                <select class="master-select" id="confirmedCancelReason" name="cancel_reason">@foreach ($cancelReasons as $code => $label)<option value="{{ $code }}">{{ $code }} — {{ $label }}</option>@endforeach</select></div>
                        </div>
                        <label><input type="checkbox" name="portal_cancel_confirmed" value="1" required> I verified that this IRN was already cancelled on the portal.</label>
                        <button type="submit" class="master-btn master-btn-light">Record external cancellation</button>
                    </form>
                </details>
            @endif
        @elseif ($eInv->status === \App\Models\SalesInvoiceEInvoice::STATUS_CANCELLED)
            <div class="master-alert"><i class="fas fa-circle-info" aria-hidden="true"></i>
                <span>IRN cancelled {{ $eInv->cancelled_at?->format('d M Y H:i') }}
                    ({{ $cancelReasons[$eInv->cancel_reason] ?? 'unknown' }}@if ($eInv->cancel_remark): {{ $eInv->cancel_remark }}@endif).</span></div>
        @else
            @php
                $gatewayInFlight = $eInv->status === \App\Models\SalesInvoiceEInvoice::STATUS_SUBMITTING && $eInv->provider === 'http' && ! $eInv->gateway_finished_at;
            @endphp
            @if ($eInv->status === \App\Models\SalesInvoiceEInvoice::STATUS_SUBMITTING)
                <div class="master-alert master-alert-danger"><strong>Registration outcome unconfirmed.</strong> {{ $eInv->error ?: 'The gateway may still be processing this submission.' }} Check the GST portal before retrying or editing.</div>
                @if ($gatewayInFlight)
                    <p class="master-help">The ERP has not recorded its gateway call finishing. Wait for it to return; if its worker stopped, ask an administrator to reconcile it safely. Do not resubmit, edit or delete this invoice.</p>
                @else
                <details class="si-details">
                    <summary class="master-btn master-btn-light master-btn-sm">Record a no-IRN portal check</summary>
                    <p class="master-help">Wait at least five minutes after the ERP's gateway call finishes, then check both the GST portal and your GSP using the submitted document details. Confirm the provider has finished processing. If an IRN was issued, record its acknowledgement instead. This form records your check; it does not contact the portal or cancel an IRN.</p>
                    <form method="POST" action="{{ route('sales-invoices.einvoice.confirm-no-irn', $invoice) }}" class="master-form">
                        @csrf
                        <label class="master-label" for="irnLookupReference">Portal / GSP lookup reference or evidence</label>
                        <input class="master-input" id="irnLookupReference" name="lookup_reference" minlength="8" maxlength="200" required>
                        <p class="master-field-error">@error('lookup_reference'){{ $message }}@enderror</p>
                        <label><input type="checkbox" name="portal_no_irn_confirmed" value="1" required> The gateway has finished, and I checked both the portal and GSP: no IRN was issued for this submission.</label>
                        <p class="master-field-error">@error('portal_no_irn_confirmed'){{ $message }}@enderror</p>
                        <button type="submit" class="master-btn master-btn-light">Record confirmed no-IRN check</button>
                    </form>
                </details>
                @endif
            @endif
            {{-- pending: payload out, acknowledgement in --}}
            <details class="si-details">
                <summary class="master-btn master-btn-light"><i class="fas fa-code" aria-hidden="true"></i> The e-invoice payload (NIC schema JSON)</summary>
                @if ($eInv->status === \App\Models\SalesInvoiceEInvoice::STATUS_SUBMITTING)
                    <p class="master-help">Use this submitted payload to reconcile the outcome. Do not submit it again while the result is unconfirmed.</p>
                @else
                    <p class="master-help">Paste this into your GSP's generate-IRN call, or mirror the fields on
                        einvoice.gst.gov.in's "Generate IRN" form. If an IRN is issued, record it here before editing or deleting this invoice.</p>
                @endif
                <pre class="si-einvoice-payload" id="eInvoicePayload">{{ json_encode($eInv->request_payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                <button type="button" class="master-btn master-btn-light master-btn-sm" data-copy="#eInvoicePayload">
                    <i class="fas fa-copy" aria-hidden="true"></i> Copy JSON</button>
            </details>

            @if ($eInv->status === \App\Models\SalesInvoiceEInvoice::STATUS_PENDING || ($eInv->status === \App\Models\SalesInvoiceEInvoice::STATUS_SUBMITTING && ! $gatewayInFlight))
            <form method="POST" action="{{ route('sales-invoices.einvoice.record', $invoice) }}" class="master-form">
                @csrf
                <h3 class="master-section-title">Record the portal's acknowledgement</h3>
                <div class="master-form-grid is-two">
                    <div class="master-field">
                        <label class="master-label" for="eInvIrn">IRN (64 hex characters)</label>
                        <input class="master-input" id="eInvIrn" name="irn" minlength="64" maxlength="64" required
                            placeholder="a5c12d…" style="font-family: var(--ui-font-mono, monospace);">
                        <p class="master-field-error">@error('irn'){{ $message }}@enderror</p>
                    </div>
                    <div class="master-field">
                        <label class="master-label" for="eInvAckNo">Ack number</label>
                        <input class="master-input" id="eInvAckNo" name="ack_no" maxlength="30" placeholder="162510000123456">
                    </div>
                    <div class="master-field">
                        <label class="master-label" for="eInvAckDate">Ack date &amp; time</label>
                        <input class="master-input" id="eInvAckDate" name="ack_date" type="datetime-local">
                    </div>
                    <div class="master-field">
                        <label class="master-label" for="eInvQr">Signed QR string (from the portal response)</label>
                        <textarea class="master-input" id="eInvQr" name="signed_qr_code" rows="3"
                            placeholder="eyJhbGciOiJSUzI1NiIs…"></textarea>
                    </div>
                </div>
                <button type="submit" class="master-btn master-btn-primary"><i class="fas fa-check" aria-hidden="true"></i> Record registration</button>
            </form>
            @endif
        @endif
    @endunless
</section>

@if ($eInv && $eInv->isRegistered() && $eInv->signed_qr_code)
    @pushOnce('scripts')
        <script src="{{ $assetVer('assets/js/qr.js') }}"></script>
        <script>
            /* Render the portal's signed QR locally (offline, no external call). */
            document.querySelectorAll('[data-einvoice-qr]').forEach(function (node) {
                var payload = node.textContent.trim();
                try { node.innerHTML = window.ShipQR.svg(payload, { quiet: 2 }); }
                catch (e) { node.innerHTML = '<p class="master-help">QR payload is too long to render here; the print keeps it as text.</p>'; }
            });
        </script>
    @endPushOnce
@endif
