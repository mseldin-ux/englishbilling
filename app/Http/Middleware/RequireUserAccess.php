<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class RequireUserAccess
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        $allowed = $request->routeIs('faculty-referrals.*')
            ? ($user->canManageFacultyDocuments() || $user->canUseEducationWorkspace())
            : ($request->routeIs('faculty.*')
            ? $user->canManageFacultyDocuments()
            : ($user->canAccessBilling() || $request->routeIs('home', 'logout', 'session.status', 'session.activity', 'faculty-directory.*')
                || ($user->canUseEducationWorkspace() && $request->routeIs('education.*', 'workflows.*'))
                || (! $user->canUseEducationWorkspace() && $request->routeIs('forms.*'))
                || ($user->canUseRecordsWorkspace() && $request->routeIs('workspace.*', 'templates.*', 'workflows.*'))));
        if (! $allowed) {
            abort(403, $user->canUseEducationWorkspace()
                ? 'Your user level only allows access to the education workspace and workflows.'
                : ($user->canUseRecordsWorkspace()
                ? 'Your user level only allows access to the student records workspace, forms and workflows.'
                : 'Your user level only allows access to forms.'));
        }
        if ($request->routeIs('reports.*') && ! $user->canViewReports()) {
            abort(403, 'Your user level does not allow access to reports.');
        }
        if ($request->routeIs('plans.*') && ! $user->canManagePaymentPlans()) {
            abort(403, 'Your user level does not allow access to payment-plan templates.');
        }
        if ($request->routeIs('workspace.status-history.*') && ! $user->canManageStatusHistory()) {
            abort(403, 'Your user level does not allow modifying status history.');
        }
        if ($request->routeIs('invoice-templates.index', 'invoice-templates.edit', 'invoice-templates.update')
            && ! $user->canEditInvoiceTemplates()) {
            abort(403, 'Your user level does not allow editing invoice templates.');
        }
        if ($request->routeIs('invoice-templates.create', 'invoice-templates.store', 'invoice-templates.destroy')
            && ! $user->canManageInvoiceTemplates()) {
            abort(403, 'Your user level does not allow management of invoice templates.');
        }

        return $next($request);
    }
}
