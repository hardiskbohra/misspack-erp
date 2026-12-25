<?php

namespace App\Http\Controllers;

use App\Helpers\DateRanges;
use App\Models\EmployeeDocument;
use App\Models\EmployeePayslip;
use App\Models\User;
use App\Services\DocumentUpload;
use App\Services\EmployeeProfile;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The user module — which is also the employee module, because an employee *is*
 * a user of this application with a smaller set of doors.
 *
 * Creating somebody therefore starts with the one question that decides
 * everything after it: are they the office or are they on the payroll? An
 * administrator gets the whole ERP; an employee gets their own record. The
 * fields each one needs are different, the checks are different, and both are
 * decided here rather than being spread across screens.
 *
 * Two rules exist purely to stop an office locking itself out: the last
 * administrator cannot be demoted, and nobody can delete themselves.
 */
class UserController extends Controller
{
    /** The filters this list understands, as they read on screen. */
    private const FILTER_KEYS = ['search', 'role', 'department', 'designation', 'status', 'code', 'joined'];

    /**
     * The record's tabs: the questions an office asks about a person, in the
     * order it asks them. Declared here so the strip, the panel and the
     * `?tab=` guard can never disagree about what exists.
     *
     * There is one salary tab, not two. A payslip *is* a month of this salary —
     * the same month the ledger row paid — and listing those months on a tab of
     * their own made the reader decide which of the two to believe.
     */
    private const TABS = [
        'overview' => 'Overview',
        'details' => 'Details',
        'salary' => 'Salary',
        'documents' => 'Documents',
        'work' => 'Work',
        'access' => 'Access',
    ];

    /**
     * Tabs that used to exist, and where they are now.
     *
     * A tab is a URL: it is in somebody's bookmark, in the row menu that was
     * rendered before the change, in the browser history, and in the key this
     * application keeps in localStorage for the last tab somebody opened. So the
     * old name resolves to the new one instead of falling back to Overview,
     * which would look like the page had lost the record.
     */
    private const TAB_ALIASES = [
        'payslips' => 'salary',
    ];

    /**
     * What a new slip starts from, when the reader arrived from a month's row.
     *
     * The button on a ledger row says "generate the payslip for this month", so
     * the dialog opens on that month, with the amount the ledger actually moved
     * and the day it moved on — the three facts the office would otherwise
     * retype from the row it just left.
     *
     * @param  \Illuminate\Support\Collection<int, \App\Models\CashflowEntry>  $entries
     * @return array<string, string>
     */
    private function payslipPrefill($entries): array
    {
        $month = (string) request()->query('month', '');

        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
            return [];
        }

        $entry = $entries
            ->filter(fn ($row) => $row->entry_date?->format('Y-m') === $month && $row->isMoneyOut())
            ->sortByDesc('entry_date')
            ->first();

        return [
            'period' => $month,
            /* On the first earning line, not in the net: a slip whose net is
               typed with nothing earned above it prints "Total earned ₹0 · Net
               ₹1,00,000". The office can split the figure into Basic, HRA and
               the rest from there, and the net is derived as usual. */
            'earning_amount' => $entry ? (string) $entry->amountMoved() : '',
            'paid_on' => $entry?->entry_date?->format('Y-m-d') ?? '',
        ];
    }

    /**
     * Which of the two payslip dialogs opens with the page, if either.
     *
     * Opened by the URL (?month= from a row's Generate, ?payslip= from its
     * Modify) and re-opened by a validation failure — which is what makes the
     * dialog a form the office can correct rather than one it loses its work
     * to. The fields are the payslip's own, so a failure on another form on
     * this page cannot open this one.
     */
    private function payslipDialog(?EmployeePayslip $editing): ?string
    {
        if ($editing) {
            return 'edit';
        }

        if (request()->has('month')) {
            return 'create';
        }

        $fields = ['period', 'gross_amount', 'net_amount', 'working_days', 'paid_days', 'paid_on', 'status', 'attachment', 'notes', 'earning_lines', 'deduction_lines'];
        $errors = session('errors');

        if (! $errors) {
            return null;
        }

        /* Prefix, not equality: a line's error is filed as
           `earning_lines.0.amount`, and a dialog that does not reopen on it is
           a dialog that throws away what the office typed. */
        foreach (array_keys($errors->getBag('default')->getMessages()) as $key) {
            if (Str::startsWith($key, $fields)) {
                return 'create';
            }
        }

        return null;
    }

    /**
     * The columns the search box reads. The list, the query and the chips all
     * read this one list, so a column can never be searched but not filtered,
     * or filtered but not searched.
     */
    private const SEARCH_COLUMNS = ['name', 'email', 'mobile', 'department', 'designation', 'employee_code'];

    /** The column behind each filter, by the name the query string uses. */
    private const FILTER_COLUMNS = [
        'role' => 'role',
        'department' => 'department',
        'designation' => 'designation',
        'status' => 'employment_status',
        'code' => 'employee_code',
        'joined' => 'date_of_joining',
    ];

    /** @var array<string, bool> */
    private static array $columns = [];

    /** The employee side of the module — one service, one definition of pay. */
    private function profile(): EmployeeProfile
    {
        return new EmployeeProfile();
    }

    /**
     * Does the table have this column *yet*?
     *
     * Half of this module's columns arrive with its own migration, and an
     * application deployed by hand is read on databases that have not caught
     * up. A page that offers fewer filters is a better answer than a 500 in
     * front of somebody's payroll — but the rule that matters more is the
     * second half: a filter is only *offered* when it can actually be applied.
     * A control that silently does nothing is worse than no control.
     */
    private function hasColumn(string $column): bool
    {
        return self::$columns[$column] ??= Schema::hasColumn('users', $column);
    }

    /**
     * Which filters this database can apply right now.
     *
     * @return array<string, bool>
     */
    private function availableFilters(): array
    {
        $available = ['search' => true];

        foreach (self::FILTER_COLUMNS as $key => $column) {
            $available[$key] = $this->hasColumn($column);
        }

        return $available;
    }

    /**
     * The payslip and document counts the list prints — asked for only when
     * their tables exist, so an unmigrated database still lists its people.
     */
    private function counting(Builder $query): Builder
    {
        $relations = [];

        foreach (['payslips' => 'employee_payslips', 'employeeDocuments' => 'employee_documents'] as $relation => $table) {
            if (Schema::hasTable($table)) {
                $relations[] = $relation;
            }
        }

        return $relations === [] ? $query : $query->withCount($relations);
    }

    /** List all users — the same list screen as shipments and the ledger. */
    public function index(Request $request)
    {
        /* Read by presence, never with `??`: an unset filter is empty, and the
           word "all" is a value the office might genuinely type into a box. */
        $filters = [];
        foreach (self::FILTER_KEYS as $key) {
            $value = $request->query($key);
            $filters[$key] = is_string($value) ? trim($value) : null;
        }

        $perPage = (int) $request->get('per_page', 10);
        $available = $this->availableFilters();
        $chips = $this->filterChips($filters, $available);
        $roleCounts = $this->roleCounts();
        $stats = $this->stats($roleCounts);

        $query = $this->counting($this->filtered($filters, $available));

        $users = $query->orderBy('id')->paginate($perPage ?: 10)->withQueryString();

        return view('users.index', array_merge($filters, [
            'users' => $users,
            'filters' => $filters,
            'filtersActive' => $chips !== [],
            'availableFilters' => $available,
            'filterChips' => $chips,
            'perPage' => $perPage,
            'roles' => User::ROLES,
            'roleCounts' => $roleCounts,
            'stats' => $stats,
            'departments' => $this->departments(),
            'employmentTypes' => User::EMPLOYMENT_TYPES,
            'employmentStatuses' => User::EMPLOYMENT_STATUSES,
        ]));
    }

    /**
     * One person's record, in tabs — the same shape as a vendor's page.
     *
     * Tabs, not one long page, because the questions are asked one at a time:
     * who is this, what are they paid, where are their papers. And the same
     * panels serve an administrator's record, which is why `employee` is a
     * boolean the view reads rather than four separate pages.
     */
    public function show(User $user, EmployeeProfile $profile): View
    {
        $yearFilter = (string) request()->query('year', 'all');
        $showAllSalary = $yearFilter === 'all' || ! preg_match('/^\d{4}$/', $yearFilter);
        $year = $showAllSalary ? (int) date('Y') : (int) $yearFilter;
        $tab = (string) request()->query('tab', 'overview');
        $tab = self::TAB_ALIASES[$tab] ?? $tab;
        $tab = array_key_exists($tab, self::TABS) ? $tab : 'overview';

        $record = $profile->profile($user);
        $checklist = $profile->documentChecklist($user);
        $payslips = $profile->payslips($user);
        $tasks = $profile->tasks($user);
        /* The year's ledger entries, read once and read *here*: a view array is
           evaluated top to bottom, so a variable first assigned inside it is an
           undefined variable at the line that reads it. */
        $salaryFrom = $showAllSalary ? $user->date_of_joining?->toDateString() : $year.'-01-01';
        $salaryTo = $showAllSalary ? now()->toDateString() : $year.'-12-31';
        $salaryEntries = $profile->salaryEntries($user, $salaryFrom, $salaryTo);
        $salaryPeriodLabel = $showAllSalary
            ? ($user->date_of_joining ? 'since joining on '.$user->date_of_joining->format('d M Y') : 'across all recorded years')
            : 'in '.$year;

        /* The payslip being corrected, if the page was opened from a row rather
           than from the record form. Read as an id and matched against this
           person's own slips, so a hand-typed number cannot pull another
           person's slip into the form. */
        $editingPayslip = $payslips->firstWhere('id', (int) request()->query('payslip'));

        return view('users.show', [
            'user' => $user,
            'employee' => $user->isEmployee(),
            'tab' => $tab,
            'tabs' => self::TABS,
            'tabCounts' => [
                'salary' => $profile->salaryEntries($user)->count(),
                'documents' => Schema::hasTable('employee_documents') ? $user->employeeDocuments()->count() : 0,
                'notes' => 0,
            ],
            'record' => $record,
            'checklist' => $checklist,
            'payslips' => $payslips,
            'editingPayslip' => $editingPayslip,
            /* One table on the salary tab: the ledger's months with the month's
               payslip on the same row. The slips are read once here and handed
               to the view, which is why the rows are built in the service
               rather than in the template. */
            'payRows' => $profile->payRows($showAllSalary ? null : $year, $salaryEntries, $payslips),
            'prefill' => $this->payslipPrefill($salaryEntries),
            'openPayslipDialog' => $this->payslipDialog($editingPayslip),
            'payslipLines' => [
                'earnings' => EmployeePayslip::EARNING_LINES,
                'deductions' => EmployeePayslip::DEDUCTION_LINES,
            ],
            'total' => $showAllSalary
                ? $profile->payTotals($user, $salaryFrom, $salaryTo)
                : $profile->yearTotal($user, $year),
            'months' => $showAllSalary ? [] : $profile->monthlyPay($user, $year),
            'years' => $profile->salaryYears($user),
            'showAllSalary' => $showAllSalary,
            'salaryPeriodLabel' => $salaryPeriodLabel,
            'salaryYearQuery' => $showAllSalary ? 'all' : $year,
            'salaryEntries' => $salaryEntries,
            'attachments' => $profile->attachments($user),
            'tasks' => $tasks,
            'openTasks' => $tasks->whereNotIn('status', ['completed'])->count(),
            'year' => $year,
            'documentTypes' => EmployeeDocument::documentTypeOptions(),
            'payslipStatuses' => EmployeePayslip::STATUSES,
            'employmentTypes' => User::EMPLOYMENT_TYPES,
            'employmentStatuses' => User::EMPLOYMENT_STATUSES,
            'roles' => User::ROLES,
            'isSelf' => (int) auth()->id() === (int) $user->id,
            'isLastAdmin' => $this->isLastAdmin($user),
            'permissionOptions' => app(\App\Services\PermissionMatrix::class)->options(),
        ]);
    }

    /**
     * The list's filter vocabulary, in one place.
     *
     * Written by presence, not with `??`: an unset filter is empty and the word
     * "all" is a value somebody might genuinely type into the search box — the
     * bug the ledger shipped twice, and this list is not going to repeat it.
     */
    private function filtered(array $filters, array $available)
    {
        $query = User::query();
        $search = $filters['search'] ?? null;

        if (filled($search)) {
            $columns = array_values(array_filter(self::SEARCH_COLUMNS, fn (string $column) => $this->hasColumn($column)));

            if ($columns !== []) {
                $query->where(function ($q) use ($columns, $search) {
                    foreach ($columns as $column) {
                        $q->orWhere($column, 'like', "%{$search}%");
                    }
                });
            }
        }

        foreach (['role', 'department', 'designation'] as $column) {
            $value = $filters[$column] ?? null;

            if (($available[$column] ?? false) && filled($value) && $value !== 'all') {
                $query->where($column, $value);
            }
        }

        $code = $filters['code'] ?? null;

        if (($available['code'] ?? false) && filled($code) && $code !== 'all') {
            /* with / without, not free text: an office asking "who has no code
               yet" is asking a complete question and typing nothing to ask it. */
            $code === 'missing'
                ? $query->where(fn ($q) => $q->whereNull('employee_code')->orWhere('employee_code', ''))
                : $query->whereNotNull('employee_code')->where('employee_code', '!=', '');
        }

        $status = $filters['status'] ?? null;

        if (($available['status'] ?? false) && filled($status) && $status !== 'all') {
            $status === 'exited'
                ? $query->where('employment_status', 'exited')
                : $query->where(fn ($q) => $q->where('employment_status', $status)->orWhereNull('employment_status'));
        }

        $joined = $filters['joined'] ?? null;

        if (($available['joined'] ?? false) && filled($joined) && $joined !== 'all') {
            $preset = DateRanges::presets()[$joined] ?? null;

            if ($preset) {
                $query->whereDate('date_of_joining', '>=', $preset['from'])
                      ->whereDate('date_of_joining', '<=', $preset['to']);
            }
        }

        return $query;
    }

    /** Is anything actually filtering? */
    /**
     * One removable chip per active filter — the applied strip every list wears.
     *
     * Built here rather than in the blade so the chip, its label and the value
     * it shows are one definition: a filter that can be applied and not removed
     * is a filter nobody dares use.
     *
     * @return array<int, array{key: string, label: string, value: string}>
     */
    private function filterChips(array $filters, array $available): array
    {
        $labels = [
            'search' => 'Search', 'role' => 'Role', 'department' => 'Department',
            'designation' => 'Designation', 'status' => 'Status', 'code' => 'Employee code',
            'joined' => 'Joined',
        ];
        $chips = [];

        foreach ($labels as $key => $label) {
            $value = $filters[$key] ?? null;

            /* A filter this database cannot apply is not a filter that is on:
               the chip would be a claim the query never made. */
            if (! ($available[$key] ?? false) || ! filled($value) || $value === 'all') {
                continue;
            }

            $shown = match (true) {
                $key === 'role' => User::ROLES[$value] ?? $value,
                $key === 'status' => User::EMPLOYMENT_STATUSES[$value] ?? $value,
                $key === 'code' => $value === 'missing' ? 'Not set yet' : 'On file',
                $key === 'joined' => DateRanges::LABELS[$value] ?? $value,
                default => $value,
            };

            $chips[] = ['key' => $key, 'label' => $label, 'value' => $shown];
        }

        return $chips;
    }

    /**
     * The five figures the list opens with — the same tile strip as shipments
     * and the ledger. They count the whole module, not the current page, and
     * they are the questions an office actually has about its people.
     *
     * @return array<string, int|float>
     */
    private function stats(array $counts): array
    {
        $hasRole = $this->hasColumn('role');

        /* What left the company for the team this month, read through the same
           query the person's own record uses — a tile and a page cannot mean two
           different things. */
        $paidToTeam = $this->profile()->paidToTeam(
            now()->startOfMonth()->toDateString(),
            now()->endOfMonth()->toDateString()
        );

        /* Who is on the payroll and has a code to be paid against — the same
           predicate as the `code=present` filter, so the tile and the filter
           can never mean two different things. */
        $withCode = $hasRole && $this->hasColumn('employee_code')
            ? User::query()->where('role', User::ROLE_EMPLOYEE)
                ->whereNotNull('employee_code')->where('employee_code', '!=', '')->count()
            : 0;

        $documents = Schema::hasTable('employee_documents') ? EmployeeDocument::query()->count() : 0;

        $missingFiles = 0;

        if ($hasRole && Schema::hasTable('employee_documents')) {
            /* Who is on the payroll with no identity paper at all — the one gap
               an audit asks about first. */
            $missingFiles = User::query()->where('role', User::ROLE_EMPLOYEE)
                ->whereDoesntHave('employeeDocuments', fn ($q) => $q->where('document_type', EmployeeDocument::TYPE_ID_PROOF))
                ->count();
        }

        return [
            'total' => $counts['all'] ?? 0,
            'employees' => $counts[User::ROLE_EMPLOYEE] ?? 0,
            'admins' => $counts[User::ROLE_ADMIN] ?? 0,
            'with_code' => $withCode,
            'paid_this_month' => $paidToTeam,
            'documents' => $documents,
            'missing_id_proof' => $missingFiles,
            'month_label' => now()->format('M Y'),
        ];
    }

    /** The departments actually in use, for the filter — never a stale list. */
    private function departments(): array
    {
        if (! $this->hasColumn('department')) {
            return [];
        }

        return User::query()
            ->whereNotNull('department')
            ->where('department', '!=', '')
            ->orderBy('department')
            ->distinct()
            ->pluck('department')
            ->all();
    }

    /**
     * The list as a spreadsheet — the same rows, the same filters, one click.
     *
     * CSV rather than a package: it opens in Excel, Google Sheets and Tally's
     * import, which is what an office actually does with a list of its people.
     */
    public function export(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $filters = [];
        foreach (self::FILTER_KEYS as $key) {
            $value = $request->query($key);
            $filters[$key] = is_string($value) ? trim($value) : null;
        }

        $rows = $this->counting($this->filtered($filters, $this->availableFilters()))
            ->orderBy('id')
            ->get();

        $handle = fopen('php://temp', 'r+');

        fputcsv($handle, [
            'Employee code', 'Name', 'Role', 'Email', 'Mobile', 'Department', 'Designation',
            'Employment type', 'Status', 'Date of joining', 'PAN', 'Bank', 'Account number',
            'IFSC', 'Payslips', 'Documents',
        ]);

        foreach ($rows as $person) {
            fputcsv($handle, [
                $person->employee_code,
                $person->name,
                $person->roleLabel(),
                $person->email,
                $person->mobile,
                $person->department,
                $person->designation,
                $person->employmentTypeLabel(),
                $person->employmentStatusLabel(),
                $person->date_of_joining?->format('Y-m-d'),
                /* the masked number, not the real one: an export is a file on
                   somebody's desktop, and a spreadsheet of account numbers is
                   the worst place for them. */
                $person->pan_number,
                $person->bank_name,
                (new EmployeeProfile())->mask($person->bank_account_number),
                $person->bank_ifsc,
                (int) $person->payslips_count,
                (int) $person->employee_documents_count,
            ]);
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return DocumentUpload::temporaryDownload(
            $csv,
            'employees-'.date('Y-m-d').'.csv'
        );
    }

    /** Role totals used by the summary tiles and the last-administrator guard. */
    private function roleCounts(): array
    {
        $counts = ['all' => User::query()->count()];

        if ($this->hasColumn('role')) {
            foreach (array_keys(User::ROLES) as $role) {
                $counts[$role] = User::query()->where('role', $role)->count();
            }
        }

        return $counts;
    }

    /** Return user data as JSON for the edit modal */
    public function getData(User $user)
    {
        return response()->json([
            'id'          => $user->id,
            'name'        => $user->name,
            'email'       => $user->email,
            'mobile'      => $user->mobile,
            'department'  => $user->department,
            'designation' => $user->designation,
            'avatar'      => $user->avatar_url,
            'verified'    => !is_null($user->email_verified_at),
            'role'        => $user->role ?: User::DEFAULT_ROLE,
            'employee_code' => $user->employee_code,
            'date_of_joining' => $user->date_of_joining?->format('Y-m-d'),
            'date_of_birth' => $user->date_of_birth?->format('Y-m-d'),
            'employment_type' => $user->employment_type,
            'employment_status' => $user->employment_status ?: 'active',
            'address' => $user->address,
            'emergency_contact_name' => $user->emergency_contact_name,
            'emergency_contact_mobile' => $user->emergency_contact_mobile,
            'pan_number' => $user->pan_number,
            'bank_name' => $user->bank_name,
            'bank_account_name' => $user->bank_account_name,
            'bank_account_number' => $user->bank_account_number,
            'bank_ifsc' => $user->bank_ifsc,
            'is_self' => (int) auth()->id() === (int) $user->id,
            'is_last_admin' => $this->isLastAdmin($user),
        ]);
    }

    /** Store new user */
    public function store(Request $request)
    {
        $data = $this->validated($request);

        $data['password'] = Hash::make($request->password);

        /* A new employee gets the next code in the series unless the office has
           its own numbering; leaving the field blank is the normal case. */
        if ($data['role'] === User::ROLE_EMPLOYEE && blank($data['employee_code'] ?? null)) {
            $data['employee_code'] = app(EmployeeProfile::class)->nextEmployeeCode();
        }

        if ($request->hasFile('avatar')) {
            $data['avatar'] = $request->file('avatar')->store('avatars', 'public');
        }

        $user = User::create($data);

        return back()->with('success', $data['role'] === User::ROLE_EMPLOYEE
            ? 'Employee added. Their workspace is ready at /my — they log in with this email and password.'
            : 'User added successfully!');
    }

    /** Update existing user */
    public function update(Request $request, User $user)
    {
        try {
            $data = $this->validated($request, $user);
        } catch (ValidationException $invalid) {
            /* Back to the *person's* dialog, not to the list: the office was
               correcting one record, and a redirect that drops them at the top
               of the page with an Add-user form open loses both the record and
               the work. The id travels in the query so the index can reopen the
               right dialog, and the input is kept so the fields come back. */
            return redirect()
                ->route('users.index', ['edit' => $user->getKey()])
                ->withInput()
                ->withErrors($invalid->validator);
        }

        if ($request->filled('password')) {
            $data['password'] = Hash::make($request->password);
        }

        $this->persistWithPhoto($request, $user, $data);

        return back()->with('success', 'User updated successfully!');
    }

    /** Photo-only edit from the record: no account/profile fields are accepted. */
    public function updatePhoto(Request $request, User $user)
    {
        $context = ['user' => $user];
        $tab = $request->query('tab');
        $year = $request->query('year');
        if (is_string($tab) && array_key_exists($tab, self::TABS)) {
            $context['tab'] = $tab;
        }
        if (is_string($year) && ($year === 'all' || preg_match('/^\d{4}$/', $year))) {
            $context['year'] = $year;
        }

        try {
            $request->validate($this->photoRules() + ['remove_avatar' => ['sometimes', 'boolean']]);
            if (! $request->hasFile('avatar') && ! $request->boolean('remove_avatar')) {
                throw ValidationException::withMessages(['avatar' => 'Choose a photo or remove the current photo.']);
            }
            $this->persistWithPhoto($request, $user);
        } catch (ValidationException $invalid) {
            return redirect()->route('users.show', $context)
                ->withErrors($invalid->validator, 'userPhoto')->with('edit_user_photo', $user->id);
        }

        return redirect()->route('users.show', $context)->with('success', 'Photo updated successfully!');
    }

    /** The same upload policy for add/edit user and the detail photo editor. */
    private function photoRules(): array
    {
        return ['avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,gif,webp', 'max:2048']];
    }

    /** Store first and delete the previous photo only after persistence succeeds. */
    private function persistWithPhoto(Request $request, User $user, array $data = []): void
    {
        $old = $user->avatar;
        $new = null;
        if ($request->hasFile('avatar')) {
            $new = $request->file('avatar')->store('avatars', 'public');
            if (! $new) {
                throw ValidationException::withMessages(['avatar' => 'The photo could not be stored. Please try again.']);
            }
            $data['avatar'] = $new;
        } elseif ($request->boolean('remove_avatar')) {
            $data['avatar'] = null;
        }

        try {
            $user->update($data);
        } catch (\Throwable $exception) {
            if ($new) {
                Storage::disk('public')->delete($new);
            }
            throw $exception;
        }
        if (array_key_exists('avatar', $data) && $old && $old !== $data['avatar']) {
            Storage::disk('public')->delete($old);
        }
    }

    /** Delete user */
    public function updatePermissions(Request $request, User $user)
    {
        abort_unless(auth()->user()?->hasPermission('permissions.manage'), 403);
        abort_if($user->isEmployee() && $request->input('access_profile') !== 'employee', 422, 'Employee accounts use self-service access only.');
        abort_if((int) auth()->id() === (int) $user->id && $request->input('access_profile') === 'custom'
            && ! in_array('permissions.manage', (array) $request->input('permissions', []), true), 422,
            'You cannot remove your own ability to manage access profiles.');

        $options = app(\App\Services\PermissionMatrix::class)->options();
        $profile = $user->isEmployee() ? 'employee' : (string) $request->validate([
            'access_profile' => ['required', Rule::in(['full','custom'])],
        ])['access_profile'];
        $permissions = $profile === 'custom'
            ? collect((array) $request->input('permissions', []))->filter(fn ($permission) => array_key_exists($permission, $options))->unique()->values()->all()
            : [];
        $before = ['access_profile' => $user->access_profile ?: 'full', 'permissions' => $user->permissions ?: []];
        $user->update([
            'access_profile' => $profile, 'permissions' => $permissions,
            'permissions_updated_at' => now(), 'permissions_updated_by' => auth()->id(),
        ]);
        app(\App\Services\AuditTrail::class)->event('permissions.updated', [
            'actor_type' => 'office_user', 'actor_id' => auth()->id(), 'actor_name' => auth()->user()->name,
            'actor_identifier' => auth()->user()->email, 'auditable_type' => User::class, 'auditable_id' => $user->id,
            'method' => 'PATCH', 'route_name' => 'users.permissions.update',
            'changed_fields' => ['access_profile','permissions'], 'context' => ['before' => $before, 'after' => ['access_profile' => $profile, 'permissions' => $permissions]],
        ]);
        return redirect()->route('users.show', ['user' => $user, 'tab' => 'access'])->with('success', 'Access profile updated.');
    }

    public function destroy(User $user)
    {
        if ($user->id === auth()->id()) {
            return back()->with('error', 'You cannot delete your own account.');
        }

        /* The office must always keep an administrator: deleting the last one
           locks everybody out of the ledger, the clients and this page. */
        if ($this->isLastAdmin($user)) {
            return back()->with('error', 'This is the last administrator. Give somebody else that role first.');
        }

        /* A person's file goes with them: payslips, documents and their uploaded
           papers, because a deleted row that still owns files is a leak. */
        foreach ($user->employeeDocuments as $document) {
            if ($document->file_path) {
                Storage::disk('public')->delete($document->file_path);
            }
        }

        foreach ($user->payslips as $payslip) {
            if ($payslip->file_path) {
                Storage::disk('public')->delete($payslip->file_path);
            }
        }

        if ($user->avatar) {
            Storage::disk('public')->delete($user->avatar);
        }

        $user->delete();

        return back()->with('success', 'User deleted successfully!');
    }

    /* ------------------------------------------------------------------ */

    /**
     * What a user form has to fill in, decided by the role it is creating.
     *
     * An **employee** is a person on a payroll: they need a designation, a
     * joining date and a mobile number, because those are what every later
     * screen assumes exists — the ledger's employee picker, their own profile,
     * the salary page. An **administrator** needs only a name, an email and a
     * password: they are not paid by this module.
     */
    private function validated(Request $request, ?User $user = null): array
    {
        $role = (string) $request->input('role', $user?->role ?: User::DEFAULT_ROLE);

        if (! array_key_exists($role, User::ROLES)) {
            $role = User::DEFAULT_ROLE;
        }

        /* The last administrator keeps the role: demoting them would leave an
           office with nobody who can open this page. */
        if ($user && $role !== User::ROLE_ADMIN && $this->isLastAdmin($user)) {
            throw ValidationException::withMessages([
                'role' => 'This is the last administrator, so the role cannot be changed. Make somebody else an administrator first.',
            ]);
        }

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', Rule::unique('users')->ignore($user?->id)],
            /* Same strength rule as the account page's own change —
               `Password::defaults()` says it once for every form that sets one. */
            'password' => [$user ? 'nullable' : 'required', 'string', 'confirmed', Password::defaults()],
            'role' => ['required', Rule::in(array_keys(User::ROLES))],
            'mobile' => ['nullable', 'string', 'max:20'],
            'department' => ['nullable', 'string', 'max:255'],
            'designation' => ['nullable', 'string', 'max:255'],
            ...$this->photoRules(),
            'employee_code' => ['nullable', 'string', 'max:40'],
            'date_of_joining' => ['nullable', 'date'],
            'date_of_birth' => ['nullable', 'date', 'before:today'],
            'employment_type' => ['nullable', Rule::in(array_keys(User::EMPLOYMENT_TYPES))],
            'employment_status' => ['nullable', Rule::in(array_keys(User::EMPLOYMENT_STATUSES))],
            'address' => ['nullable', 'string', 'max:1000'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_mobile' => ['nullable', 'string', 'max:20'],
            'pan_number' => ['nullable', 'string', 'max:20'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_account_name' => ['nullable', 'string', 'max:255'],
            'bank_account_number' => ['nullable', 'string', 'max:40'],
            'bank_ifsc' => ['nullable', 'string', 'max:20'],
        ];

        if ($role === User::ROLE_EMPLOYEE) {
            /* The three the rest of the application takes for granted. */
            $rules['designation'] = ['required', 'string', 'max:255'];
            $rules['date_of_joining'] = ['required', 'date'];
            $rules['mobile'] = ['required', 'string', 'max:20'];
        }

        $data = $request->validate($rules);

        unset($data['password'], $data['avatar']);

        /* An employee code, when given, is theirs alone. */
        if (filled($data['employee_code'] ?? null)) {
            $clash = User::query()
                ->where('employee_code', $data['employee_code'])
                ->when($user, fn ($q) => $q->whereKeyNot($user->id))
                ->exists();

            if ($clash) {
                throw ValidationException::withMessages([
                    'employee_code' => 'That employee code belongs to somebody else.',
                ]);
            }
        }

        $data['role'] = $role;
        $data['employment_status'] = $data['employment_status'] ?? 'active';

        return $data;
    }

    /** The only administrator left — the one account that must keep its power. */
    private function isLastAdmin(User $user): bool
    {
        if (! $user->isAdmin()) {
            return false;
        }

        return User::query()->where('role', '!=', User::ROLE_EMPLOYEE)->count() <= 1;
    }
}
