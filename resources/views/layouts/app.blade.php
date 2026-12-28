<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>English Billing System</title>
    <link rel="stylesheet" href="{{ asset('css/billing.css') }}?v={{ hash_file('sha256', public_path('css/billing.css')) }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @if(auth()->check() && auth()->user()->canAccessBilling())
        <script src="{{ asset('js/billing.js') }}?v={{ hash_file('sha256', public_path('js/billing.js')) }}" defer></script>
    @endif
    @auth <script src="{{ asset('js/edit-locks.js') }}" defer></script> @endauth
    @auth <script src="{{ asset('js/enrollment-confirm.js') }}" defer></script> @endauth
</head>
<body>
<header>
    <h1>English Billing System</h1>
    @auth
        <nav>
            <a href="{{ route('home') }}">Home</a>
            | <a href="{{ route('faculty-directory.index') }}">Faculty Directory</a>
            @if(auth()->user()->canUseEducationWorkspace())
                | <a href="{{ route('education.index') }}">Student Records</a>
                | <a href="{{ route('education.index') }}">Find a List of ALs</a>
                | <a href="{{ route('faculty-referrals.index') }}">Faculty Referrals</a>
                | <a href="{{ route('workflows.index') }}">Workflows</a>
            @else
            @if(!auth()->user()->canAccessBilling() && auth()->user()->canUseRecordsWorkspace())
                | <a href="{{ route('workspace.index') }}">Student Records</a>
            @endif
            @if(auth()->user()->canManageFacultyDocuments())
                | <a href="{{ route('faculty.index') }}">Faculty Documents</a>
            @endif
            @if(auth()->user()->canAccessBilling())
            | <a href="{{ route('students.index', ['reset' => 1]) }}">Browse all ALs</a>
            | <button type="button" data-open="find-dialog">Find a List of ALs</button>
            | <button type="button" data-open="find-invoices-dialog">Find ALs by Invoice</button>
            | <button type="button" data-open="find-transactions-dialog">Find ALs by Transaction</button>
            | <a href="{{ route('students.create') }}">Create an AL</a>
            | <a href="{{ route('workspace.index') }}">Brief Records View</a>
            @if(auth()->user()->canViewEducationWorkspace())
                | <a href="{{ route('education.index') }}">Education</a>
            @endif
            @if(auth()->user()->canManagePaymentPlans())
                | <a href="{{ route('plans.index') }}">Payment Plans</a>
            @endif
            @if(auth()->user()->canViewReports())
                | <a href="{{ route('reports.index') }}">Reports</a>
            @endif
            @endif
            | <a href="{{ route('forms.index') }}">Forms</a>
            @if(auth()->user()->canUseWorkflows())
                | <a href="{{ route('workflows.index') }}">Workflows</a>
            @endif
            @if(auth()->user()->canUseRecordsWorkspace())
                | <a href="{{ route('templates.index') }}">Email Templates</a>
            @endif
            @endif
            @if(auth()->user()->is_admin)
                | <a href="{{ route('users.index') }}">Users</a>
                | <a href="{{ route('locks.index') }}">Editing Locks</a>
                | <a href="{{ route('workflows.settings.edit') }}">Workflow Settings</a>
                | <a href="{{ route('utilities.index') }}">Utilities</a>
            @endif
            | {{ auth()->user()->name }}
            <form method="post" action="{{ route('logout') }}" class="inline">
                @csrf <button type="submit">Log Out</button>
            </form>
        </nav>
    @endauth
</header>
@auth <p id="session-state" role="status"></p> @endauth
@if(auth()->check() && auth()->user()->canAccessBilling())
<dialog id="find-dialog">
    <h2>Find all records with...</h2>
    @include('students.search', ['filters' => session('billing_search', [])])
    <button type="button" data-close-dialog>Close</button>
</dialog>
<dialog id="find-invoices-dialog">
    <h2>Find learners by invoice</h2>
    <p>All matching learners, including archived learners, are included. Enter one or more criteria; they must match the same invoice.</p>
    <form method="get" action="{{ route('students.index') }}">
        <input type="hidden" name="invoice_search" value="1">
        <label>Invoice number <input name="invoice_number" type="number" min="1"></label>
        <label>Sent from <input name="invoice_sent_from" type="date"></label>
        <label>Sent through <input name="invoice_sent_to" type="date"></label>
        <label>Due from <input name="invoice_due_from" type="date"></label>
        <label>Due through <input name="invoice_due_to" type="date"></label>
        <label>Minimum amount <input name="invoice_amount_min" inputmode="decimal"></label>
        <label>Maximum amount <input name="invoice_amount_max" inputmode="decimal"></label>
        <button>Search</button>
        <button type="submit" formaction="{{ route('students.export') }}">Download matching records (TSV)</button>
        <button type="button" data-close-dialog>Close</button>
    </form>
</dialog>
<dialog id="find-transactions-dialog">
    <h2>Find learners by transaction</h2>
    <p>All matching learners, including archived and unenrolled learners, are included. Criteria must match the same transaction. Amounts are signed; payments are usually negative.</p>
    <form method="get" action="{{ route('students.index') }}">
        <input type="hidden" name="transaction_search" value="1">
        <label>Transaction number <input name="transaction_number" type="number" min="1"></label>
        <label>Invoice number <input name="transaction_invoice" type="number" min="1"></label>
        <label>Transaction type <input name="transaction_search_type"></label>
        <label>Customer date from <input name="transaction_date_from" type="date"></label>
        <label>Customer date through <input name="transaction_date_to" type="date"></label>
        <label>Our date from <input name="transaction_processed_from" type="date"></label>
        <label>Our date through <input name="transaction_processed_to" type="date"></label>
        <label>Minimum amount <input name="transaction_amount_min" inputmode="decimal"></label>
        <label>Maximum amount <input name="transaction_amount_max" inputmode="decimal"></label>
        <button>Search</button>
        <button type="submit" formaction="{{ route('students.export') }}">Download matching records (TSV)</button>
        <button type="button" data-close-dialog>Close</button>
    </form>
</dialog>
@endif
<main>
    @if(session('status')) <p role="status">{{ session('status') }}</p> @endif
    @if($errors->any())
        <div role="alert">
            <ul>
                @foreach($errors->getMessages() as $field => $messages)
                    @foreach($messages as $error)
                        <li>
                            @if(preg_match('/\Areport_student\.(\d+)\z/', $field, $match))
                                <a href="{{ route('students.show', $match[1]) }}">{{ $error }}</a>
                            @else
                                {{ $error }}
                            @endif
                        </li>
                    @endforeach
                @endforeach
            </ul>
        </div>
    @endif
    @yield('content')
</main>
</body>
</html>
