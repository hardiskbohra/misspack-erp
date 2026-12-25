<?php

namespace Tests\Integration;

use App\Models\SalesInvoice;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\IsolatedDatabase;
use Tests\TestCase;

/** The three sales-document modules are separate views over one conversion family. */
class SalesInvoiceModulesTest extends TestCase
{
    use IsolatedDatabase;

    /** @var array<string, SalesInvoice> */
    private array $invoices = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolatedDatabase();
        $this->assertSame(0, Artisan::call('migrate', ['--database' => 'sqlite', '--force' => true]), Artisan::output());
        $this->actingAs(User::create([
            'name' => 'Accounts',
            'email' => 'sales-invoice-modules@example.test',
            'password' => 'fixture',
            'role' => 'admin',
            'access_profile' => 'full',
        ]));

        foreach (['proforma', 'cash', 'tax'] as $type) {
            $this->invoices[$type] = SalesInvoice::create([
                'invoice_number' => strtoupper($type).'-MODULE',
                'invoice_type' => $type,
                'status' => 'draft',
                'currency' => 'INR',
                'gst_type' => $type === 'cash' ? 'none' : 'export',
                'subtotal' => 100,
                'taxable_amount' => 100,
                'total_amount' => 100,
                'balance_amount' => 100,
            ]);
        }
    }

    public function test_each_module_lists_only_its_own_document_type_while_the_legacy_all_list_remains_available(): void
    {
        $modules = [
            'proforma' => 'proforma-invoices.index',
            'cash' => 'cash-invoices.index',
            'tax' => 'tax-invoices.index',
        ];

        foreach ($modules as $type => $route) {
            $response = $this->get(route($route))->assertOk();
            $this->assertSame($type, $response->viewData('invoiceModule')['type']);
            $this->assertSame(
                [$this->invoices[$type]->id],
                $response->viewData('invoices')->getCollection()->pluck('id')->all()
            );
            $response->assertSee($this->invoices[$type]->invoice_number);
            foreach ($this->invoices as $otherType => $otherInvoice) {
                if ($otherType !== $type) $response->assertDontSee($otherInvoice->invoice_number);
            }
        }

        $all = $this->get(route('sales-invoices.index'))->assertOk();
        $this->assertCount(3, $all->viewData('invoices')->getCollection());

        $forcedModule = $this->get(route('proforma-invoices.index', ['invoice_type' => 'cash']))->assertOk();
        $this->assertSame([$this->invoices['proforma']->id],
            $forcedModule->viewData('invoices')->getCollection()->pluck('id')->all());
        $this->assertSame([], array_values(array_filter($forcedModule->viewData('appliedChips'),
            fn (array $chip) => $chip['key'] === 'type')));
    }

    public function test_module_create_form_starts_with_a_fixed_invoice_type(): void
    {
        $modules = [
            'proforma' => ['create' => 'proforma-invoices.create', 'store' => 'proforma-invoices.store'],
            'cash' => ['create' => 'cash-invoices.create', 'store' => 'cash-invoices.store'],
            'tax' => ['create' => 'tax-invoices.create', 'store' => 'tax-invoices.store'],
        ];

        foreach ($modules as $type => $routes) {
            $response = $this->get(route($routes['create']))
                ->assertOk()
                ->assertViewHas('invoice', fn (SalesInvoice $invoice) => $invoice->invoice_type === $type)
                ->assertViewHas('invoiceModule', fn (array $module) => $module['type'] === $type)
                ->assertSee('name="invoice_type" id="invoiceType" value="'.$type.'"', false)
                ->assertSee('action="'.route($routes['store']).'"', false);

            $response->assertDontSee('<select class="master-select" name="invoice_type"', false);
        }
    }

    public function test_module_store_route_enforces_its_document_type(): void
    {
        $modules = [
            'proforma' => ['store' => 'proforma-invoices.store', 'forgedType' => 'tax'],
            'cash' => ['store' => 'cash-invoices.store', 'forgedType' => 'tax'],
            'tax' => ['store' => 'tax-invoices.store', 'forgedType' => 'cash'],
        ];

        foreach ($modules as $type => $module) {
            $response = $this->post(route($module['store']), [
                'invoice_type' => $module['forgedType'],
                'status' => 'draft',
                'currency' => 'INR',
                'gst_type' => 'export',
            ])->assertSessionHasNoErrors();

            $created = SalesInvoice::query()->latest('id')->firstOrFail();
            $this->assertSame($type, $created->invoice_type);
            $response->assertRedirect(route(str_replace('.store', '.show', $module['store']), $created));
        }
    }

    public function test_module_edit_keeps_the_document_type_fixed_on_screen_and_on_update(): void
    {
        $cash = $this->invoices['cash'];

        $this->get(route('cash-invoices.edit', $cash))
            ->assertOk()
            ->assertViewHas('invoiceModuleScoped', true)
            ->assertSee('name="invoice_type" id="invoiceType" value="cash"', false)
            ->assertSee('action="'.route('cash-invoices.update', $cash).'"', false)
            ->assertDontSee('<select class="master-select" name="invoice_type"', false);

        $this->put(route('cash-invoices.update', $cash), [
            'invoice_type' => 'tax',
            'status' => 'draft',
            'currency' => 'INR',
            'gst_type' => 'export',
        ])->assertSessionHasNoErrors()
            ->assertRedirect(route('cash-invoices.show', $cash));

        $this->assertSame('cash', $cash->fresh()->invoice_type);
    }

    public function test_module_detail_routes_match_the_document_type_and_keep_conversion_links_separate(): void
    {
        foreach ([
            'proforma' => 'proforma-invoices.show',
            'cash' => 'cash-invoices.show',
            'tax' => 'tax-invoices.show',
        ] as $type => $route) {
            $this->get(route($route, $this->invoices[$type]))
                ->assertOk()
                ->assertViewHas('invoiceModule', fn (array $module) => $module['type'] === $type);
        }

        $this->get(route('tax-invoices.show', $this->invoices['proforma']))->assertNotFound();
        $this->get(route('cash-invoices.edit', $this->invoices['proforma']))->assertNotFound();
    }

}
