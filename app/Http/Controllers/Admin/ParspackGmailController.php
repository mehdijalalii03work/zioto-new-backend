<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ParspackInvoiceMonitor;
use Filament\Notifications\Notification;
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
            Notification::make()
                ->title('تنظیمات اتصال Gmail کامل نیست')
                ->body('مقادیر PARSPACK_GMAIL_CLIENT_ID، PARSPACK_GMAIL_CLIENT_SECRET و PARSPACK_INVOICE_EMAIL_SENDER را روی سرور تنظیم کنید.')
                ->danger()
                ->persistent()
                ->send();

            return redirect('/admin');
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
            Notification::make()
                ->title('اتصال Gmail کامل نشد')
                ->body('مجوز Google لغو شد یا کد تأیید دریافت نشد. دوباره تلاش کنید.')
                ->warning()
                ->send();

            return redirect('/admin');
        }

        try {
            $connection = $monitor->connect((string) $request->query('code'));
        } catch (Throwable $exception) {
            Log::warning('Parspack Gmail OAuth callback failed', ['exception' => $exception::class]);
            Notification::make()
                ->title('اتصال Gmail برقرار نشد')
                ->body('تنظیمات OAuth و آدرس callback در Google Cloud را بررسی کنید.')
                ->danger()
                ->persistent()
                ->send();

            return redirect('/admin');
        }

        Notification::make()
            ->title('Gmail متصل شد')
            ->body('حساب '.$connection->email.' برای پایش ایمیل‌های پارس‌پک متصل شد.')
            ->success()
            ->send();

        return redirect('/admin');
    }
}
