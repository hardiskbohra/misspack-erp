/* ==========================================================================
   SALES-INVOICES.JS — Sales invoices module
   --------------------------------------------------------------------------
   Two screens' behaviour, one file:

     the form   the line-item builder (add/remove rows, product autofill), the
                live GST/discount/total preview and the client snapshot prefill
                (the client's own record, in one list the form carries).
                The product options and existing items arrive through data
                attributes on #invoiceItemsBody (Blade cannot render inside an
                external script);
     the list   the shared list chrome every module's listing wears — clickable
                rows, the shared table behavior — plus the two
                actions that only exist here: the receipt dialog (which posts to
                the cashflow ledger, so its form's action is filled in from the
                row that opened it) and the client link, copied to the clipboard.

   The list half is keyed off `.si-index`, so a page without the list boots
   nothing, and the modal is opened through the shared `MasterModal`.
   ========================================================================== */
(function () {
    'use strict';

    function onReady(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    onReady(function () {
        var portalPromptForm = document.querySelector('[data-invoice-portal-confirm]');
        if (portalPromptForm) {
            var portalPromptOpen = false;
            var continueAfterPortalChoice = false;

            portalPromptForm.addEventListener('submit', function (event) {
                if (continueAfterPortalChoice) {
                    continueAfterPortalChoice = false;
                    return;
                }

                var portalChoice = portalPromptForm.querySelector('[data-invoice-portal-choice]');
                if (!portalChoice) return;

                event.preventDefault();
                if (portalPromptOpen) return;
                portalPromptOpen = true;

                var submitter = event.submitter || null;
                function submitWithVisibility(showInPortal) {
                    portalChoice.value = showInPortal ? '1' : '0';
                    portalPromptOpen = false;
                    continueAfterPortalChoice = true;

                    if (typeof portalPromptForm.requestSubmit === 'function') {
                        if (submitter && portalPromptForm.contains(submitter)) {
                            portalPromptForm.requestSubmit(submitter);
                        } else {
                            portalPromptForm.requestSubmit();
                        }
                    } else {
                        portalPromptForm.submit();
                    }
                }

                if (!window.MasterAlert || typeof window.MasterAlert.confirm !== 'function') {
                    submitWithVisibility(false);
                    return;
                }

                window.MasterAlert.confirm(
                    'Choose Yes to make the invoice visible to the client, or No to create it privately.',
                    {
                        title: 'Show this invoice in the client portal?',
                        confirmText: 'Yes',
                        cancelText: 'No',
                        danger: false
                    }
                ).then(submitWithVisibility).catch(function () {
                    submitWithVisibility(false);
                });
            });
        }

        var body = document.getElementById('invoiceItemsBody');
        if (!body) return;

        var productOptions = [];
        var initialItems = [];
        try {
            productOptions = JSON.parse(body.getAttribute('data-product-options') || '[]');
        } catch (e) { /* ignore malformed payload */ }
        try {
            initialItems = JSON.parse(body.getAttribute('data-initial-items') || '[]');
        } catch (e) { /* ignore malformed payload */ }

        var rowIndex = 0;
        var ledgerReceived = parseFloat(body.getAttribute('data-ledger-received')) || 0;
        var autoRound = document.getElementById('autoRoundTotal');
        var roundOffInput = document.getElementById('roundOff');
        var autoRoundActive = false;
        // An automatically calculated saved value is not a manual override.
        var manualRoundOff = autoRound && autoRound.checked ? '0.00' : (roundOffInput ? roundOffInput.value : '');

        function money(v) {
            var code = fieldText('invoiceCurrency') || 'INR';
            var symbol = code === 'RMB' ? '¥ ' : (code === 'USD' ? '$ ' : '₹ ');
            return symbol + (Number(v || 0)).toLocaleString('en-IN', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 3
            });
        }

        /* A figure that moves the total down is written as a subtraction, not as
           a negative amount: "− ₹ 1,000.00", never "₹ -1,000.00". */
        function minus(v) {
            var amount = roundCash(Math.abs(Number(v) || 0));
            return amount === 0 ? money(0) : '− ' + money(amount);
        }

        // Match PHP half-up, including binary floating-point half cases.
        function roundTo(v, precision) {
            var number = Number(v || 0), absolute = Math.abs(number), factor = Math.pow(10, precision);
            var units = Math.round((absolute + Number.EPSILON * Math.max(1, absolute)) * factor);
            return (number < 0 ? -units : units) / factor;
        }
        function roundDoc(v) { return roundTo(v, fieldText('invoiceType') === 'tax' ? 2 : 3); }
        function roundCash(v) { return roundTo(v, 3); }

        /* Everything the office types into a field ends up inside an attribute
           or a text node: a product description with a quote in it must not be
           able to break the row it is typed into. */
        function esc(value) {
            return String(value === undefined || value === null ? '' : value)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;')
                .replace(/'/g, '&#39;');
        }

        /* An empty field is not a zero: `val(item.quantity, 1)` keeps the row's
           own default, where `item.quantity || 1` would turn a typed 0 into 1. */
        function val(value, fallback) {
            return (value === undefined || value === null || value === '') ? fallback : value;
        }

        function fieldValue(id) {
            var el = document.getElementById(id);
            return el ? (parseFloat(el.value) || 0) : 0;
        }

        function fieldText(id) {
            var el = document.getElementById(id);
            return el ? (el.value || '') : '';
        }

        function setText(id, text) {
            var el = document.getElementById(id);
            if (el) el.textContent = text;
        }

        /* One line of the money ledger: the value, and whether the line applies
           at all. A ledger of eleven rows of ₹ 0.00 hides the two that matter. */
        function setRow(rowId, valueId, text, show) {
            var row = document.getElementById(rowId);
            if (row) row.hidden = !show;
            setText(valueId, text);
        }

        /* A pick made in a select2 is announced with `$el.trigger('change')` —
           a **jQuery** trigger, which runs jQuery handlers and the inline
           `onchange` and dispatches no DOM event at all. A plain
           `addEventListener('change', …)` never hears it, so a handler bound
           that way fills nothing when the office chooses from the list; every
           `.master-select` in this app is a select2. Bind the way the pick is
           announced: jQuery when it is here (the shell loads it, and select2
           needs it anyway), the native listener as the fallback. */
        function onChange(el, handler) {
            if (!el) return;

            if (window.jQuery && window.jQuery.fn) {
                window.jQuery(el).on('change', handler);
            } else {
                el.addEventListener('change', handler);
            }
        }

        function productSelect(name, selected) {
            var html = '<select class="master-select master-product-select" name="' + name + '"><option value="">Manual</option>';
            productOptions.forEach(function (p) {
                html += '<option value="' + esc(p.id) + '"' + (String(selected || '') === String(p.id) ? ' selected' : '') + '>' + esc(p.no) + ' : ' + esc(p.name) + '</option>';
            });
            return html + '</select>';
        }

        /* ------------------------------------------------------------- the money
           The office sees the invoice before it is saved, and the figures they
           see have to be the figures that get stored. This mirrors
           `SalesInvoiceController::syncItemsAndTotals()` step for step: gross,
           the line's own discount, taxable, the invoice discount, the tax
           scaled by the discount's ratio, the charges, the round off, the total
           — and then the model's balance rule, with the receipts already in the
           ledger (handed over in `data-ledger-received`) on the same side of the
           subtraction. A preview that adds up a different invoice is how the
           office learns not to trust either figure. */
        function calculateTotals() {
            var gstType = fieldText('gstType');
            var cashInvoice = fieldText('invoiceType') === 'cash';
            var exportSale = cashInvoice || gstType === 'export';
            var invoiceRoot = document.querySelector('.si-form');
            if (invoiceRoot) invoiceRoot.dataset.siCash = cashInvoice ? 'true' : 'false';
            var typeSelect = document.getElementById('invoiceType');
            var typeLabel = document.querySelector('[data-invoice-type-label]');
            if (typeLabel && typeSelect && typeSelect.selectedIndex >= 0) typeLabel.textContent = typeSelect.options[typeSelect.selectedIndex].text;

            var gross = 0;
            var taxable = 0;
            var cgst = 0;
            var sgst = 0;
            var igst = 0;

            body.querySelectorAll('tr').forEach(function (row) {
                var qty = parseFloat((row.querySelector('input[name$="[quantity]"]') || {}).value) || 0;
                var rate = parseFloat((row.querySelector('input[name$="[unit_price]"]') || {}).value) || 0;
                var discount = parseFloat((row.querySelector('input[name$="[discount_percent]"]') || {}).value) || 0;
                var gst = parseFloat((row.querySelector('input[name$="[gst_percent]"]') || {}).value) || 0;

                var lineGross = roundDoc(qty * rate);
                var lineTaxable = Math.max(roundDoc(lineGross - roundDoc(lineGross * discount / 100)), 0);
                var lineTax = 0;

                if (!exportSale) {
                    if (gstType === 'inter_state') {
                        lineTax = roundDoc(lineTaxable * gst / 100);
                    } else {
                        var half = roundDoc(lineTaxable * (gst / 200));
                        lineTax = roundDoc(half * 2);
                    }
                }

                gross += lineGross;
                taxable += lineTaxable;

                if (!exportSale) {
                    if (gstType === 'inter_state') {
                        igst += lineTax;
                    } else {
                        cgst += roundDoc(lineTax / 2);
                        sgst += roundDoc(lineTax - roundDoc(lineTax / 2));
                    }
                }

                var total = row.querySelector('.line-total');
                if (total) total.textContent = money(roundDoc(lineTaxable + lineTax));
            });

            var discountValue = fieldValue('discountValue');
            var discountType = fieldText('discountType') || 'amount';
            var invoiceDiscount = discountType === 'percent'
                ? roundDoc(taxable * discountValue / 100)
                : Math.min(discountValue, taxable);

            var taxableAfter = Math.max(roundDoc(taxable - invoiceDiscount), 0);
            var ratio = taxable > 0 ? (taxableAfter / taxable) : 1;

            cgst = roundDoc(cgst * ratio);
            sgst = roundDoc(sgst * ratio);
            igst = roundDoc(igst * ratio);

            var freight = fieldValue('freightAmount');
            var packing = fieldValue('packingAmount');
            var other = fieldValue('otherCharges');
            var charges = roundDoc(freight + packing + other);
            var tax = roundDoc(cgst + sgst + igst);
            var beforeRoundOff = roundDoc(taxableAfter + tax + charges);
            var eligible = fieldText('invoiceCurrency') === 'INR' && !cashInvoice;
            var automatic = !!(autoRound && autoRound.checked && eligible);
            if (autoRound) autoRound.disabled = !eligible;
            if (roundOffInput) {
                roundOffInput.step = fieldText('invoiceType') === 'tax' ? '0.01' : '0.001';
                if (automatic) {
                    // Work in the document's smallest unit before whole-INR rounding.
                    var precision = fieldText('invoiceType') === 'tax' ? 2 : 3;
                    var factor = Math.pow(10, precision);
                    var units = Math.round(beforeRoundOff * factor);
                    var roundedUnits = Math.floor((units + factor / 2) / factor) * factor;
                    var fixed = ((roundedUnits - units) / factor).toFixed(precision);
                    roundOffInput.value = precision === 3 && fixed.endsWith('0') ? fixed.slice(0, -1) : fixed;
                } else if (autoRoundActive) {
                    roundOffInput.value = manualRoundOff;
                }
                roundOffInput.readOnly = automatic;
            }
            autoRoundActive = automatic;
            var roundOff = fieldValue('roundOff');
            var total = roundDoc(beforeRoundOff + roundOff);
            var received = roundCash(fieldValue('amountPaid') + ledgerReceived);
            var balance = Math.max(roundCash(total - received), 0);

            setRow('rowSubtotal', 'previewSubtotal', money(gross), true);
            setRow('rowLineDiscount', 'previewLineDiscount', minus(taxable - gross), roundDoc(taxable - gross) !== 0);
            setRow('rowInvoiceDiscount', 'previewInvoiceDiscount', minus(invoiceDiscount), invoiceDiscount > 0);
            setRow('rowTaxable', 'previewTaxable', money(taxableAfter), true);
            setRow('rowCgst', 'previewCgst', money(cgst), cgst !== 0);
            setRow('rowSgst', 'previewSgst', money(sgst), sgst !== 0);
            setRow('rowIgst', 'previewIgst', money(igst), igst !== 0);
            setRow('rowFreight', 'previewFreight', money(freight), freight !== 0);
            setRow('rowPacking', 'previewPacking', money(packing), packing !== 0);
            setRow('rowOther', 'previewOther', money(other), other !== 0);
            setRow('rowRoundOff', 'previewRoundOff', money(roundOff), roundOff !== 0);
            setRow('rowTotal', 'previewTotal', money(total), true);
            setRow('rowReceived', 'previewReceived', minus(received), received !== 0);
            setRow('rowBalance', 'previewBalance', money(balance), true);

            /* Red while money is owed, green when nothing is: the same two tones
               the listing's balance column reads. */
            var balanceText = document.getElementById('previewBalance');
            if (balanceText) balanceText.className = balance > 0 ? 'si-due' : 'si-clear';
        }

        /* One line of the invoice. Every name here is one
           `SalesInvoiceController::syncItemsAndTotals()` reads — including
           `discount_percent`, which the row did not post at all: the office
           could type a line discount into the database and the next save of the
           invoice wrote it back as zero. */
        function addRow(item) {
            item = item || {};
            var i = rowIndex++;

            var html = [
                '<tr>',
                '    <td>',
                '        ' + productSelect('items[' + i + '][product_id]', val(item.product_id, '')),
                '        <input type="hidden" name="items[' + i + '][id]" value="' + esc(val(item.id, '')) + '">',
                '        <input type="hidden" name="items[' + i + '][project_product_id]" value="' + esc(val(item.project_product_id, '')) + '">',
                '        <input class="master-input" name="items[' + i + '][product_name]" value="' + esc(val(item.product_name, '')) + '" placeholder="Product name">',
                '        <textarea class="master-textarea" rows="3" name="items[' + i + '][description]" placeholder="Description">' + esc(val(item.description, '')) + '</textarea>',
                '    </td>',
                '    <td data-si-tax><input class="master-input" name="items[' + i + '][hsn_sac]" value="' + esc(val(item.hsn_sac, '')) + '" placeholder="HSN"></td>',
                '    <td class="is-num"><input class="master-input calc" type="number" step="0.001" min="0" name="items[' + i + '][quantity]" value="' + esc(val(item.quantity, 1)) + '"></td>',
                '    <td><input class="master-input" name="items[' + i + '][unit]" value="' + esc(val(item.unit, 'pcs')) + '"></td>',
                '    <td class="is-num"><input class="master-input calc" type="number" step="0.001" min="0" name="items[' + i + '][unit_price]" value="' + esc(val(item.unit_price, 0)) + '"></td>',
                '    <td class="is-num"><input class="master-input calc" type="number" step="0.01" min="0" name="items[' + i + '][discount_percent]" value="' + esc(val(item.discount_percent, 0)) + '"></td>',
                '    <td class="is-num" data-si-tax><input class="master-input calc" type="number" step="0.05" min="0" name="items[' + i + '][gst_percent]" value="' + esc(val(item.gst_percent, 18)) + '"></td>',
                '    <td class="is-num"><strong class="line-total">₹ 0.00</strong>',
                '        <input type="hidden" name="items[' + i + '][remarks]" value="' + esc(val(item.remarks, '')) + '"></td>',
                '    <td class="is-num"><button type="button" class="master-btn master-btn-ghost master-remove" aria-label="Remove this line"><i class="fas fa-xmark" aria-hidden="true"></i></button></td>',
                '</tr>'
            ].join('\n');

            body.insertAdjacentHTML('beforeend', html);
            calculateTotals();
        }

        initialItems.forEach(function (item) { addRow(item); });

        var addItemRow = document.getElementById('addItemRow');
        if (addItemRow) {
            addItemRow.addEventListener('click', function () { addRow({}); });
        }

        body.addEventListener('input', function (e) {
            if (e.target.classList.contains('calc')) calculateTotals();
        });

        /* The same trap as the client select: the row's product list is a
           select2 too (the shell decorates every `.master-select`, including the
           rows this file injects). */
        onChange(body, function (e) {
            if (e.target.classList.contains('master-product-select')) {
                var product = productOptions.find(function (p) { return String(p.id) === String(e.target.value); });
                var row = e.target.closest('tr');
                if (product && row) {
                    var nameInput = row.querySelector('input[name$="[product_name]"]');
                    var descInput = row.querySelector('textarea[name$="[description]"]');
                    if (nameInput && !nameInput.value) nameInput.value = product.name || '';
                    if (descInput && !descInput.value) descInput.value = product.description || '';
                }
            }
        });

        body.addEventListener('click', function (e) {
            /* the button carries an icon: the click may land on the <i> inside
               it, so the handler walks up to the control itself */
            var remove = e.target.closest ? e.target.closest('.master-remove') : null;

            if (remove) {
                remove.closest('tr').remove();
                calculateTotals();
            }
        });

        ['discountValue', 'freightAmount', 'packingAmount', 'otherCharges', 'amountPaid'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) el.addEventListener('input', calculateTotals);
        });
        if (roundOffInput) roundOffInput.addEventListener('input', function () {
            if (!autoRoundActive) manualRoundOff = roundOffInput.value;
            calculateTotals();
        });
        if (autoRound) autoRound.addEventListener('change', function () {
            if (autoRound.checked && !autoRoundActive && roundOffInput) manualRoundOff = roundOffInput.value;
            calculateTotals();
        });
        onChange(document.getElementById('invoiceCurrency'), calculateTotals);
        onChange(document.getElementById('invoiceType'), function () {
            calculateTotals();
            var root = document.querySelector('.si-form');
            var terms = document.querySelector('[name=terms_conditions]');
            if (root && terms && (!terms.value || terms.value === root.dataset.defaultTerms || terms.value === root.dataset.cashTerms)) {
                terms.value = fieldText('invoiceType') === 'cash' ? root.dataset.cashTerms : root.dataset.defaultTerms;
            }
            if (root && root.dataset.invoiceEdit === 'false') document.getElementById('invoiceNumber').value = '';
        });
        ['discountType', 'gstType'].forEach(function (id) {
            // Select2 announces a pick with a jQuery change, not a DOM event.
            onChange(document.getElementById(id), calculateTotals);
        });

        /* ------------------------------------------ the client's own record
           The invoice keeps a copy of the client, and the form has a field for
           every part of that copy. Both sides read ONE list: the controller
           writes it onto the option as JSON, and this applies it by field name,
           so a column added there arrives here with no edit to this file — and
           there is no second list to fall out of step with the first — and the
           handler is bound through `onChange` below, because a select2 announces
           a pick with a jQuery trigger that a DOM listener never hears. */
        var clientSelect = document.getElementById('clientSelect');
        if (clientSelect) {
            var clientForm = clientSelect.closest('.master-form') || document;

            function readJson(text) {
                try {
                    return JSON.parse(text);
                } catch (e) {
                    return null;
                }
            }

            var snapshotFields = readJson(clientSelect.dataset.snapshotFields) || [];
            var gstStateCodes = {
                jammukashmir: '01', jammuandkashmir: '01', jandk: '01', jk: '01',
                himachalpradesh: '02', hp: '02', punjab: '03', pb: '03', chandigarh: '04', ch: '04',
                uttarakhand: '05', uttaranchal: '05', uk: '05', haryana: '06', hr: '06',
                delhi: '07', nctofdelhi: '07', dl: '07', rajasthan: '08', rj: '08',
                uttarpradesh: '09', up: '09', bihar: '10', br: '10', sikkim: '11', sk: '11',
                arunachalpradesh: '12', ar: '12', nagaland: '13', nl: '13',
                manipur: '14', mn: '14', mizoram: '15', mz: '15', tripura: '16', tr: '16',
                meghalaya: '17', ml: '17', assam: '18', as: '18',
                westbengal: '19', wb: '19', jharkhand: '20', jh: '20',
                odisha: '21', orissa: '21', od: '21', or: '21',
                chhattisgarh: '22', cg: '22', madhyapradesh: '23', mp: '23',
                gujarat: '24', gujrat: '24', gj: '24', guj: '24',
                damananddiu: '25', dd: '25', dadraandnagarhaveli: '26', dn: '26',
                dadraandnagarhavelianddamananddiu: '26', maharashtra: '27', mh: '27',
                andhrapradesh: '37', ap: '37', karnataka: '29', ka: '29', goa: '30', ga: '30',
                lakshadweep: '31', ld: '31', kerala: '32', kl: '32',
                tamilnadu: '33', tn: '33', puducherry: '34', pondicherry: '34', py: '34',
                andamanandnicobarislands: '35', andamanandnicobar: '35', an: '35',
                telangana: '36', ts: '36', ladakh: '38', la: '38'
            };
            var gstStateNames = Object.keys(gstStateCodes).sort(function (a, b) {
                return b.length - a.length;
            });

            function stateCodeFromName(value) {
                var state = String(value || '').trim().toLowerCase().replace(/&/g, 'and').replace(/[^a-z0-9]/g, '');
                var numeric = state.match(/^(\d{2})/);
                if (numeric) return numeric[1];

                for (var i = 0; i < gstStateNames.length; i++) {
                    if (state === gstStateNames[i] || state.indexOf(gstStateNames[i]) === 0) {
                        return gstStateCodes[gstStateNames[i]];
                    }
                }
                return '';
            }

            function stateCodeFromGstin(value) {
                var match = String(value || '').replace(/\s+/g, '').match(/^(\d{2})/);
                return match ? match[1] : '';
            }

            var gstTypeSelect = clientForm.querySelector('[name="gst_type"]');
            var gstAutoState = portalPromptForm && portalPromptForm.querySelector('[name="_invoice_auto_gst"]');
            var gstTypeManuallyChanged = Boolean(
                portalPromptForm && portalPromptForm.getAttribute('data-invoice-auto-gst') === 'false'
            );
            var settingGstType = false;

            function autoSelectGstType() {
                if (!gstTypeSelect || gstTypeManuallyChanged) return;

                var billingState = clientForm.querySelector('[name="billing_state"]');
                var clientGstin = clientForm.querySelector('[name="client_gstin"]');
                var sellerState = clientForm.querySelector('[name="seller_state"]');
                var sellerGstin = clientForm.querySelector('[name="seller_gstin"]');
                var clientStateCode = stateCodeFromName(billingState && billingState.value)
                    || stateCodeFromGstin(clientGstin && clientGstin.value);
                var sellerStateCode = stateCodeFromName(sellerState && sellerState.value)
                    || stateCodeFromGstin(sellerGstin && sellerGstin.value)
                    || '24';
                if (!clientStateCode) return;

                var nextType = clientStateCode !== sellerStateCode
                    ? 'inter_state'
                    : 'intra_state';
                if (gstTypeSelect.value === nextType) return;

                settingGstType = true;
                if (window.jQuery && window.jQuery.fn) {
                    window.jQuery(gstTypeSelect).val(nextType).trigger('change');
                } else {
                    gstTypeSelect.value = nextType;
                    gstTypeSelect.dispatchEvent(new Event('change', { bubbles: true }));
                }
                settingGstType = false;
                calculateTotals();
            }

            if (gstTypeSelect) {
                onChange(gstTypeSelect, function () {
                    if (!settingGstType) {
                        gstTypeManuallyChanged = true;
                        if (gstAutoState) gstAutoState.value = 'false';
                    }
                    calculateTotals();
                });
            }

            ['billing_state', 'client_gstin'].forEach(function (name) {
                var field = clientForm.querySelector('[name="' + name + '"]');
                if (field) field.addEventListener('input', autoSelectGstType);
            });

            /* `onlyEmpty` is the difference between showing and choosing. An
               invoice already holds the office's copy of the client — sometimes
               a copy older than the client record — and a screen that rewrote it
               on sight would change a sent invoice's address by being opened.
               Picking a client is the office saying whose details they want now:
               that pass fills every field, and clears what the last one had. */
            function applySnapshot(option, onlyEmpty) {
                var snapshot = option ? readJson(option.dataset.snapshot) : null;
                if (!snapshot) return;

                snapshotFields.forEach(function (name) {
                    var el = clientForm.querySelector('[name="' + name + '"]');
                    if (!el) return;
                    if (onlyEmpty && el.value) return;
                    el.value = snapshot[name] || '';
                });
            }

            function clientChosen() {
                /* The placeholder is not a client: picking it leaves what the
                   office has typed where it is. */
                if (!clientSelect.value) return;
                gstTypeManuallyChanged = false;
                if (gstAutoState) gstAutoState.value = 'true';
                applySnapshot(clientSelect.options[clientSelect.selectedIndex], false);
                autoSelectGstType();
            }

            /* Through `onChange`, so a pick made in the select2 list is heard:
               a DOM `change` listener is the one binding select2 never fires. */
            onChange(clientSelect, clientChosen);

            applySnapshot(clientSelect.options[clientSelect.selectedIndex], true);
            if (portalPromptForm && portalPromptForm.getAttribute('data-invoice-auto-gst') === 'true') {
                autoSelectGstType();
            }

            /* Shipping is usually the billing address: one click, five fields. */
            var copyBilling = clientForm.querySelector('[data-copy-billing]');
            if (copyBilling) {
                copyBilling.addEventListener('click', function () {
                    ['address', 'city', 'state', 'country', 'pincode'].forEach(function (part) {
                        var from = clientForm.querySelector('[name="billing_' + part + '"]');
                        var to = clientForm.querySelector('[name="shipping_' + part + '"]');
                        if (from && to) to.value = from.value;
                    });
                });
            }
        }

        calculateTotals();
    });

    /* ============================================================ the list
       The invoice list wears the same chrome as every other listing in the
       office: it is the module's job to boot it and the shell's job to draw it.
       Every piece is guarded, because this same file loads on the form, which
       has none of it. */
    onReady(function () {
        var list = document.querySelector('.si-index');
        if (!list || typeof window.MasterList === 'undefined') return;

        window.MasterList.rowNavigation({ root: '.si-index' });
        window.MasterList.gridShadow({ root: '.si-index' });
    });

    /* --------------------------------------------------- the receipt dialog
       One dialog serves the whole page; the row that opens it says which
       invoice it is for, and the form's action comes from the template the
       controller's route rendered (so the route lives in Blade, not here). */
    onReady(function () {
        var modal = document.getElementById('paymentModal');
        var form = modal ? modal.querySelector('[data-payment-form]') : null;
        var triggers = document.querySelectorAll('[data-open-payment]');

        if (!modal || !form || !triggers.length) return;

        var template = form.getAttribute('data-action-template') || '';
        var subtitle = modal.querySelector('[data-payment-subtitle]');
        var amount = modal.querySelector('input[name="amount"]');
        var account = modal.querySelector('select[name="account_id"]');
        var balancePanel = modal.querySelector('[data-account-balance]');
        var currentBalance = modal.querySelector('[data-account-current]');
        var projectedBalance = modal.querySelector('[data-account-projected]');
        var invoiceLabel = modal.querySelector('[data-payment-invoice]');
        var clientLabel = modal.querySelector('[data-payment-client]');
        var outstandingLabel = modal.querySelector('[data-payment-outstanding]');
        var currencyLabel = modal.querySelector('[data-payment-currency]');
        var contextId = modal.querySelector('[data-payment-context-id]');
        var contextNumber = modal.querySelector('[data-payment-context-number]');
        var contextClient = modal.querySelector('[data-payment-context-client]');
        var contextBalance = modal.querySelector('[data-payment-context-balance]');
        var contextCurrency = modal.querySelector('[data-payment-context-currency]');
        var activeCurrency = contextCurrency ? (contextCurrency.value || 'INR') : 'INR';

        function receiptMoney(value, currency) {
            return (currency || 'INR') + ' ' + (Number(value) || 0).toLocaleString('en-IN', {
                minimumFractionDigits: 2,
                maximumFractionDigits: 3
            });
        }

        function refreshAccountProjection() {
            if (!account || !balancePanel) return;
            var option = account.options[account.selectedIndex];
            var hasAccount = option && option.value;
            balancePanel.hidden = !hasAccount;
            if (!hasAccount) return;

            var opening = parseFloat(option.getAttribute('data-balance')) || 0;
            var received = parseFloat(amount ? amount.value : 0) || 0;
            var currency = option.getAttribute('data-currency') || activeCurrency;
            if (currentBalance) currentBalance.textContent = receiptMoney(opening, currency);
            if (projectedBalance) projectedBalance.textContent = receiptMoney(opening + received, currency);
        }

        if (account) {
            account.addEventListener('change', refreshAccountProjection);
            if (window.jQuery) window.jQuery(account).on('change', refreshAccountProjection);
        }
        if (amount) amount.addEventListener('input', refreshAccountProjection);

        triggers.forEach(function (trigger) {
            trigger.addEventListener('click', function () {
                var id = trigger.getAttribute('data-invoice-id');
                var number = trigger.getAttribute('data-invoice-number') || 'this invoice';
                var balance = trigger.getAttribute('data-invoice-balance') || '';
                var client = trigger.getAttribute('data-invoice-client') || 'Client not recorded';
                activeCurrency = trigger.getAttribute('data-invoice-currency') || 'INR';

                form.reset();
                form.setAttribute('action', template.replace('__INVOICE__', id));
                if (contextId) contextId.value = id;
                if (contextNumber) contextNumber.value = number;
                if (contextClient) contextClient.value = client;
                if (contextBalance) contextBalance.value = balance;
                if (contextCurrency) contextCurrency.value = activeCurrency;

                if (window.jQuery && account) window.jQuery(account).val('').trigger('change');
                if (subtitle) subtitle.textContent = 'Post this receipt to the cashflow ledger and selected account';
                if (invoiceLabel) invoiceLabel.textContent = number;
                if (clientLabel) clientLabel.textContent = client;
                if (outstandingLabel) outstandingLabel.textContent = balance || '—';
                if (currencyLabel) currencyLabel.textContent = activeCurrency;

                /* What is owed is opened ready to be confirmed, not retyped. */
                if (amount) {
                    amount.value = trigger.getAttribute('data-invoice-amount') || balance.replace(/[^0-9.]/g, '');
                }
                refreshAccountProjection();

                if (window.MasterModal) {
                    window.MasterModal.open(modal);
                }
            });
        });

        /* Validation returns with the same invoice and fields, so the reopened
           dialog remains submit-ready instead of pointing at the route template. */
        if (contextId && contextId.value) {
            form.setAttribute('action', template.replace('__INVOICE__', contextId.value));
            activeCurrency = contextCurrency ? (contextCurrency.value || 'INR') : 'INR';
            if (invoiceLabel) invoiceLabel.textContent = contextNumber ? contextNumber.value : '—';
            if (clientLabel) clientLabel.textContent = contextClient ? contextClient.value : '—';
            if (outstandingLabel) outstandingLabel.textContent = contextBalance ? contextBalance.value : '—';
            if (currencyLabel) currencyLabel.textContent = activeCurrency;
            refreshAccountProjection();
        }
    });

    /* ----------------------------------------------------------- clipboard
       The office sends an invoice by WhatsApp far more often than by email, so
       the link, and the words that ask for the money, go to the clipboard. Two
       sources, one helper: the button may carry the text (`data-copy-text`), or
       name the field whose *current* value to copy (`data-copy-target`) — the
       reminder dialog's message, which the office may have edited a moment ago.
       Neither works on plain HTTP, so both fall back to selecting the text. */
    function copyText(text, button) {
        var label = button.innerHTML;
        var done = function () {
            button.innerHTML = '<i class="fas fa-check" aria-hidden="true"></i> Copied';

            window.setTimeout(function () {
                button.innerHTML = label;
            }, 1600);
        };

        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, function () {
                window.prompt('Copy', text);
            });

            return;
        }

        window.prompt('Copy', text);
    }

    onReady(function () {
        document.querySelectorAll('[data-copy-link], [data-copy-text]').forEach(function (button) {
            button.addEventListener('click', function () {
                copyText(button.getAttribute('data-copy-link') || button.getAttribute('data-copy-text') || '', button);
            });
        });

        document.querySelectorAll('[data-copy-target]').forEach(function (button) {
            button.addEventListener('click', function () {
                var field = document.getElementById(button.getAttribute('data-copy-target'));
                if (!field) return;

                /* a field the office is editing is copied as it stands */
                copyText(field.value || field.textContent || '', button);
            });
        });
    });

    /* --------------------------------------------------- the compose dialog
       Same one-dialog family as the reminder: the trigger carries the defaults
       the model wrote (`SalesInvoice::emailDefaults()`), the office edits them,
       and whatever leaves the form is exactly what the send log stores. */
    onReady(function () {
        var modal = document.getElementById('emailInvoiceModal');
        var form = modal ? modal.querySelector('[data-email-form]') : null;
        var triggers = document.querySelectorAll('[data-open-email]');

        if (!modal || !form || !triggers.length) return;

        var template = form.getAttribute('data-action-template') || '';
        var subtitle = modal.querySelector('[data-email-subtitle]');
        var to = modal.querySelector('[data-email-to]');
        var cc = modal.querySelector('[data-email-cc]');
        var subject = modal.querySelector('[data-email-subject]');
        var message = modal.querySelector('[data-email-message]');

        var payloadFor = function (id) {
            var island = document.querySelector('[data-email-payload="' + id + '"]');
            if (!island) return { to: '', subject: '', message: '' };
            try {
                return JSON.parse(island.textContent) || { to: '', subject: '', message: '' };
            } catch (e) {
                return { to: '', subject: '', message: '' };
            }
        };

        triggers.forEach(function (trigger) {
            trigger.addEventListener('click', function () {
                var id = trigger.getAttribute('data-invoice-id');
                var number = trigger.getAttribute('data-invoice-number') || 'this invoice';
                var defaults = payloadFor(id);

                form.setAttribute('action', template.replace('__INVOICE__', id));

                if (subtitle) {
                    subtitle.textContent = number + ' — the invoice as the client reads it';
                }
                /* fresh defaults on every open: text the office already typed in
                   a half-closed dialog must never leak into the next invoice */
                if (to) to.value = defaults.to || '';
                if (cc) cc.value = '';
                if (subject) subject.value = defaults.subject || '';
                if (message) message.value = defaults.message || '';

                if (window.MasterModal) {
                    window.MasterModal.open(modal);
                }
            });
        });
    });

    /* --------------------------------------------------- the reminder dialog
       One dialog for the page, exactly like the receipt dialog beside it: the
       row says which invoice, the words come from the model, and the office may
       edit them before sending — the copy button then copies what they wrote. */
    onReady(function () {
        var modal = document.getElementById('reminderModal');
        var form = modal ? modal.querySelector('[data-reminder-form]') : null;
        var triggers = document.querySelectorAll('[data-open-reminder]');

        if (!modal || !form || !triggers.length) return;

        var template = form.getAttribute('data-action-template') || '';
        var subtitle = modal.querySelector('[data-reminder-subtitle]');
        var message = modal.querySelector('[data-reminder-message]');

        triggers.forEach(function (trigger) {
            trigger.addEventListener('click', function () {
                var id = trigger.getAttribute('data-invoice-id');
                var number = trigger.getAttribute('data-invoice-number') || 'this invoice';

                form.setAttribute('action', template.replace('__INVOICE__', id));

                if (subtitle) {
                    subtitle.textContent = 'Against ' + number + ' — what was asked, and when';
                }

                if (message) {
                    message.value = trigger.getAttribute('data-invoice-message') || '';
                }

                if (window.MasterModal) {
                    window.MasterModal.open(modal);
                }
            });
        });
    });

    /* ---------------------------------------------------------- the sweep
       Ticking rows is the month-end move: mark a batch sent, push it to the
       portal, log one reminder for a dozen clients, or take the selection to the
       CSV and the GST summary. The checkboxes are attached to the bulk form by
       id, so the bar can live in the toolbar while the boxes live in the table. */
    onReady(function () {
        var form = document.getElementById('bulkForm');
        var bar = document.querySelector('[data-bulk-bar]');
        var picks = document.querySelectorAll('[data-bulk-pick]');

        if (!form || !bar || !picks.length) return;

        var count = form.querySelector('[data-bulk-count]');
        var all = document.querySelector('[data-bulk-all]');
        var exportLink = form.querySelector('[data-bulk-export]');
        var gstLink = form.querySelector('[data-bulk-gst]');
        var clear = form.querySelector('[data-bulk-clear]');

        var selected = function () {
            return Array.prototype.filter.call(picks, function (pick) { return pick.checked; });
        };

        var withIds = function (link, ids) {
            if (!link) return;

            /* Keep the active module and filters on a selected export. A bare
               id list would otherwise jump back to the all-invoices report. */
            var url = new URL(link.href, window.location.href);
            url.searchParams.delete('ids[]');
            ids.forEach(function (id) { url.searchParams.append('ids[]', id); });
            link.setAttribute('href', url.toString());
        };

        var sync = function () {
            var ids = selected().map(function (pick) { return pick.value; });

            bar.hidden = ids.length === 0;

            if (count) {
                count.textContent = ids.length === 1 ? '1 selected' : ids.length + ' selected';
            }

            /* "export the selected rows" is the screen's own exporter, narrowed */
            withIds(exportLink, ids);
            withIds(gstLink, ids);

            if (all) {
                all.checked = ids.length > 0 && ids.length === picks.length;
                all.indeterminate = ids.length > 0 && ids.length < picks.length;
            }
        };

        picks.forEach(function (pick) {
            pick.addEventListener('change', sync);
        });

        if (all) {
            all.addEventListener('change', function () {
                picks.forEach(function (pick) { pick.checked = all.checked; });
                sync();
            });
        }

        if (clear) {
            clear.addEventListener('click', function () {
                picks.forEach(function (pick) { pick.checked = false; });
                if (all) all.checked = false;
                sync();
            });
        }

        sync();
    });

    onReady(function () {
        var card = document.getElementById('cashInvoiceConversion');
        if (!card) return;
        var mode = document.getElementById('cashConversionMode');
        var value = document.getElementById('cashConversionValue');
        var transfer = document.getElementById('cashTransferReceived');
        if (!mode || !value || !transfer) return;
        var manualTransfer = transfer.dataset.preserveTransfer === 'true';
        function updateTransfer() {
            var remainder = Math.max(Number(card.dataset.convertible) || 0, 0);
            var amount = Number(value.value) || 0;
            if (mode.value === 'percent') amount = remainder * amount / 100;
            amount = Math.round(Math.max(0, Math.min(amount, remainder)) * 1000) / 1000;
            var limit = Math.min(amount, Math.max(Number(card.dataset.received) || 0, 0));
            transfer.max = limit.toFixed(3);
            if (!manualTransfer) transfer.value = limit.toFixed(3);
            var summary = document.getElementById('cashTransferSummary');
            if (summary) {
                var chosen = Number(transfer.value);
                var format = function (money) { return money.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 3 }) + ' ' + card.dataset.currency; };
                summary.textContent = Number.isFinite(chosen) && chosen >= 0 && chosen <= limit
                    ? format(chosen) + ' to Cash Invoice; ' + format(Math.max(Number(card.dataset.received) - chosen, 0)) + ' stays with PI.'
                    : 'Choose a transfer between 0 and ' + format(limit) + '. Excess receipts stay with the PI.';
            }
        }
        transfer.addEventListener('input', function () { manualTransfer = true; updateTransfer(); });
        value.addEventListener('input', updateTransfer);
        value.addEventListener('change', updateTransfer);
        function setLimit(reset) {
            value.max = mode.value === 'percent' ? '100' : card.dataset.convertible;
            if (reset) value.value = value.max;
            updateTransfer();
        }
        if (window.jQuery && window.jQuery.fn) {
            window.jQuery(mode).on('change', function () { setLimit(true); });
        } else {
            mode.addEventListener('change', function () { setLimit(true); });
        }
        setLimit(false);
    });

    /* A failed save comes back with the input kept and the errors on the bag:
       the marker names the dialog it came from, so it reopens with the office's
       typing still in it. */
    onReady(function () {
        var marker = document.querySelector('[data-open-dialog]');
        var reopen = marker ? marker.getAttribute('data-open-dialog') : '';
        var dialog = reopen ? document.getElementById(reopen) : null;

        if (dialog && window.MasterModal) {
            window.MasterModal.open(dialog);
        }
    });
})();
