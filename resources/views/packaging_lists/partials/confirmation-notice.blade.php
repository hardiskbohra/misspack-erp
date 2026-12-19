@if ($list->status === 'draft')
    <section class="master-card master-card--flat master-section pl-confirmation-notice" role="note" aria-labelledby="plConfirmationTitle">
        <i class="fa-solid fa-circle-info pl-confirmation-icon" aria-hidden="true"></i>
        <div>
            <h2 class="master-section-title" id="plConfirmationTitle">Packaging list not confirmed</h2>
            <p class="master-sub">This list is still a draft. Review the document, then mark it as Confirmed. Confirmation does not dispatch the shipment.</p>
            @unless (auth()->user()?->hasPermission('operations.manage'))
                <p class="master-sub">Ask an Operations manager to confirm this list after review.</p>
            @endunless
            @if (auth()->user()?->hasPermission('operations.manage'))
                <div class="pl-confirmation-actions">
                    <form method="POST" action="{{ route('packaging-lists.status', $list) }}"
                        data-confirm="Mark this packaging list as Confirmed? This does not dispatch the shipment."
                        data-confirm-title="Confirm packaging list" data-confirm-text="Yes" data-confirm-danger="false">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="status" value="confirmed">
                        <button type="submit" class="master-btn master-btn-primary">Mark as Confirmed</button>
                    </form>
                </div>
            @endif
        </div>
    </section>
@endif
