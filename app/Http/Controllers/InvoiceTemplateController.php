<?php

namespace App\Http\Controllers;

use App\Billing\InvoiceEmail;
use App\Billing\RecordVersion;
use App\Models\EmailTemplate;
use App\Workflows\EmailTemplates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class InvoiceTemplateController extends Controller
{
    public function index()
    {
        return view('invoice-templates.index', ['templates' => InvoiceEmail::templates()->get()]);
    }

    public function create()
    {
        $definition = InvoiceEmail::definition();

        return view('invoice-templates.form', ['template' => new EmailTemplate(['subject' => $definition->subject,
            'body' => $definition->body]), 'definition' => $definition]);
    }

    public function edit(int $invoiceTemplate)
    {
        return view('invoice-templates.form', ['template' => InvoiceEmail::templates()->findOrFail($invoiceTemplate),
            'definition' => InvoiceEmail::definition()]);
    }

    public function store(Request $request)
    {
        return $this->save($request, null);
    }

    public function update(Request $request, int $invoiceTemplate)
    {
        return $this->save($request, $invoiceTemplate);
    }

    private function save(Request $request, ?int $id)
    {
        $data = $request->validate([
            'invoice_name' => ['required', 'string', 'max:120'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:20000'],
            'is_html' => ['sometimes', 'boolean'],
            'version' => [$id ? 'required' : 'nullable', 'string'],
        ]);
        $data['invoice_name'] = trim($data['invoice_name']);
        $data['subject'] = trim(preg_replace('/\s+/', ' ', $data['subject']));
        if ($data['invoice_name'] === '' || $data['subject'] === '') {
            throw ValidationException::withMessages(['invoice_name' => 'Name and subject cannot be blank.']);
        }
        $problems = EmailTemplates::problems(InvoiceEmail::KEY, $data['subject'], $data['body']);
        if ($problems) {
            throw ValidationException::withMessages($problems);
        }
        DB::transaction(function () use ($request, $id, $data) {
            $template = $id ? InvoiceEmail::templates()->lockForUpdate()->findOrFail($id) : new EmailTemplate;
            if ($id) {
                RecordVersion::check($template, $data['version']);
            } else {
                $template->key = 'invoice-'.Str::uuid();
            }
            $template->forceFill(['invoice_name' => $data['invoice_name'], 'subject' => $data['subject'],
                'body' => str_replace("\r\n", "\n", $data['body']), 'is_html' => $request->boolean('is_html'),
                'updated_by' => $request->user()->id])->save();
        });

        return redirect()->route('invoice-templates.index')->with('status', 'Invoice template saved.');
    }

    public function destroy(Request $request, int $invoiceTemplate)
    {
        $data = $request->validate(['version' => ['required', 'string']]);
        DB::transaction(function () use ($invoiceTemplate, $data) {
            $templates = InvoiceEmail::templates()->lockForUpdate()->get();
            $template = $templates->firstWhere('id', $invoiceTemplate);
            abort_unless($template, 404);
            RecordVersion::check($template, $data['version']);
            if ($templates->count() <= 1) {
                throw ValidationException::withMessages(['template' => 'Keep at least one invoice template. Create another before deleting this one.']);
            }
            $template->delete();
        });

        return redirect()->route('invoice-templates.index')->with('status', 'Invoice template deleted.');
    }
}
