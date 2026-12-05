<?php

namespace App\Filament\Resources\BlogPosts\Pages;

use App\Filament\Resources\BlogPosts\BlogPostResource;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Http;
use Modules\Blog\Models\BlogPost;

class EditBlogPost extends EditRecord
{
    protected static string $resource = BlogPostResource::class;

    protected static ?string $title = 'ویرایش پست';

    protected function getHeaderActions(): array
    {
        return [
            Action::make('clearPublicPageCache')
                ->label('پاک کردن کش صفحه سایت')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->action(function (): void {
                    $secret = config('services.blog_revalidation.secret');
                    $url = config('services.blog_revalidation.url');

                    if (! is_string($secret) || $secret === '' || ! is_string($url) || $url === '') {
                        Notification::make()
                            ->title('تنظیمات پاک‌کردن کش کامل نیست')
                            ->body('BLOG_REVALIDATION_SECRET را در فرانت‌اند و بک‌اند با یک مقدار یکسان تنظیم کنید.')
                            ->danger()
                            ->send();

                        return;
                    }

                    $post = $this->getRecord();

                    if (! $post instanceof BlogPost) {
                        Notification::make()
                            ->title('مقاله برای پاک‌کردن کش پیدا نشد')
                            ->danger()
                            ->send();

                        return;
                    }

                    try {
                        $response = Http::connectTimeout(3)
                            ->timeout(8)
                            ->withToken($secret)
                            ->post($url, ['slug' => $post->slug]);
                    } catch (\Throwable) {
                        Notification::make()
                            ->title('ارتباط با فرانت‌اند برقرار نشد')
                            ->danger()
                            ->send();

                        return;
                    }

                    if (! $response->successful()) {
                        Notification::make()
                            ->title('پاک‌کردن کش صفحه انجام نشد')
                            ->body('فرانت‌اند پاسخ موفق برنگرداند. وضعیت: '.$response->status())
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('کش صفحه برای بازسازی آماده شد')
                        ->body('با بازدید بعدی از صفحهٔ عمومی، اطلاعات مقاله تازه‌سازی می‌شود.')
                        ->success()
                        ->send();
                }),
            DeleteAction::make()
                ->label('حذف پست'),
        ];
    }
}
