<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ParspackInvoiceMonitor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class ParspackGmailController extends Controller
{
    public function connect(Request $request, ParspackInvoiceMonitor $monitor): RedirectResponse
    {
        abort_unless($request->user()?->hasRole('admin'), 403);

        if (! $monitor->isConfigured()) {
            return redirect('/admin')->with('parspack_gmail_error', 'تنظیمات OAuth و آدرس فرستنده ایمیل کامل نیست.');
        }

        $state = bin2hex(random_bytes(32));
        $request->session()->put('parspack_gmail_oauth_state', $state);

        return redirect()->away($monitor->authorizationUrl($state));
    }

    public function callback(Request $request, ParspackInvoiceMonitor $monitor): RedirectResponse
    {
        abort_unless($request->user()?->hasRole('admin'), 403);

        $expectedState = $request->session()->pull('parspack_gmail_oauth_state');
        if (blank($expectedState) || ! hash_equals($expectedState, (string) $request->query('state'))) {
            abort(403);
        }

        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect('/admin')->with('parspack_gmail_error', 'اتصال Gmail لغو شد یا کد مجوز دریافت نشد.');
        }

        try {
            $connection = $monitor->connect((string) $request->query('code'));
        } catch (Throwable $exception) {
            Log::warning('Parspack Gmail OAuth callback failed', ['exception' => $exception::class]);

            return redirect('/admin')->with('parspack_gmail_error', 'اتصال Gmail برقرار نشد؛ تنظیمات OAuth را بررسی کنید.');
        }

        return redirect('/admin')->with('parspack_gmail_connected', $connection->email);
    }
}
