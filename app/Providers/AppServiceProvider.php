<?php

namespace App\Providers;

use App\Listeners\ConvertMediaToWebp;
use App\Listeners\LogRolePermissionChanges;
use App\Models\Brand;
use App\Models\ContactMessage;
use App\Models\DiscountCode;
use App\Models\Setting;
use App\Models\ShippingMethod;
use App\Models\User;
use App\Observers\DigiExpressOrderObserver;
use App\Observers\DiscountCodeUsageObserver;
use App\Observers\HesabfaObserver;
use App\Observers\OrderLaborSpendingObserver;
use App\Observers\OrderSmsNotificationObserver;
use App\Observers\PricingSettingAuditObserver;
use App\Observers\ProductImageObserver;
use App\Observers\ProductPricingAuditObserver;
use App\Observers\RahkaranInvoiceObserver;
use App\Observers\RolePermissionAuditObserver;
use App\Observers\StockReservationObserver;
use App\Policies\BlogCategoryPolicy;
use App\Policies\BlogPostPolicy;
use App\Policies\BlogTagPolicy;
use App\Policies\BrandPolicy;
use App\Policies\ContactMessagePolicy;
use App\Policies\DiscountCodePolicy;
use App\Policies\OrderPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\PermissionPolicy;
use App\Policies\ProductCategoryPolicy;
use App\Policies\ProductPolicy;
use App\Policies\RolePolicy;
use App\Policies\ShippingMethodPolicy;
use App\Policies\UserPolicy;
use App\Services\WebpConverter;
use App\Support\TenantScope;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\ServiceProvider;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Modules\Blog\Models\BlogCategory;
use Modules\Blog\Models\BlogPost;
use Modules\Blog\Models\BlogTag;
use Modules\Order\Models\Order;
use Modules\Payment\Models\Payment;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductCategory;
use Modules\Product\Models\ProductImage;
use Spatie\MediaLibrary\MediaCollections\Events\MediaAdded;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;
use Spatie\Permission\Models\Permission as PermissionModel;
use Spatie\Permission\Models\Role as RoleModel;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Eloquent builders can call ->withoutTenantScope() directly
        // (e.g. Filament's getEloquentQuery() returns a Builder).
        Builder::macro('withoutTenantScope', function (): Builder {
            /** @var Builder $this */
            return $this->withoutGlobalScope(TenantScope::class);
        });

        $this->registerPolicies();
        $this->registerFilamentDeleteAuthorization();

        Order::observe(HesabfaObserver::class);
        Order::observe(DiscountCodeUsageObserver::class);
        Order::observe(StockReservationObserver::class);
        Order::observe(RahkaranInvoiceObserver::class);
        Order::observe(OrderSmsNotificationObserver::class);
        Order::observe(OrderLaborSpendingObserver::class);
        Order::observe(DigiExpressOrderObserver::class);
        ProductImage::observe(ProductImageObserver::class);
        Product::observe(ProductPricingAuditObserver::class);
        Setting::observe(PricingSettingAuditObserver::class);

        $this->app['events']->listen(MediaAdded::class, ConvertMediaToWebp::class);

        FileUpload::configureUsing(static function (FileUpload $component): void {
            // Spatie's upload component has its own media-library save handler;
            // its MediaAdded listener converts the stored original instead.
            if ($component instanceof SpatieMediaLibraryFileUpload) {
                return;
            }

            $component->saveUploadedFileUsing(static function (BaseFileUpload $component, TemporaryUploadedFile $file): ?string {
                $optimizedFile = WebpConverter::convertUploadedFile($file);

                if ($optimizedFile === $file) {
                    return $component->saveUploadedFile($file);
                }

                try {
                    $storedName = $component->getUploadedFileNameForStorage($file);
                    $webpName = pathinfo($storedName, PATHINFO_FILENAME).'.webp';
                    $path = $component->getDisk()->putFileAs(
                        $component->getDirectory() ?? '',
                        $optimizedFile,
                        $webpName,
                        [
                            'mimetype' => 'image/webp',
                            'visibility' => $component->getVisibility(),
                        ],
                    );

                    return is_string($path) ? $path : $component->saveUploadedFile($file);
                } catch (\Throwable $exception) {
                    report($exception);

                    return $component->saveUploadedFile($file);
                } finally {
                    $temporaryPath = $optimizedFile->getRealPath();

                    if ($temporaryPath && $optimizedFile !== $file && is_file($temporaryPath)) {
                        @unlink($temporaryPath);
                    }
                }
            });
        }, isImportant: true);

        foreach ([RichEditor::class, MarkdownEditor::class] as $editorClass) {
            $editorClass::configureUsing(static function (RichEditor|MarkdownEditor $component): void {
                $component->saveUploadedFileAttachmentUsing(static function (RichEditor|MarkdownEditor $component, TemporaryUploadedFile $file): mixed {
                    return self::storeRichTextAttachment($component, $file);
                });
            }, isImportant: true);
        }

        $this->app['events']->listen(
            RoleAttachedEvent::class,
            [LogRolePermissionChanges::class, 'handleRoleAttached'],
        );
        $this->app['events']->listen(
            RoleDetachedEvent::class,
            [LogRolePermissionChanges::class, 'handleRoleDetached'],
        );
        $this->app['events']->listen(
            PermissionAttachedEvent::class,
            [LogRolePermissionChanges::class, 'handlePermissionAttached'],
        );
        $this->app['events']->listen(
            PermissionDetachedEvent::class,
            [LogRolePermissionChanges::class, 'handlePermissionDetached'],
        );

        RoleModel::observe(RolePermissionAuditObserver::class);
        PermissionModel::observe(RolePermissionAuditObserver::class);

        $this->app->booted(function () {
            Gate::define('viewPulse', fn (User $user): bool => $user->isStaff());
        });

        $interval = config('hesabfa.sync_interval', 60);
        Schedule::command('hesabfa:sync-stock')->cron("*/{$interval} * * * *")->withoutOverlapping();

        $rahkaranInterval = max(1, config('rahkaran.stock_sync_interval', 5));
        Schedule::command('rahkaran:sync-stock')->cron("*/{$rahkaranInterval} * * * *")->withoutOverlapping();
        Schedule::command('hesabfa:recalculate-reserved')->dailyAt('03:00')->withoutOverlapping();

        RateLimiter::for('otp', function (Request $request) {
            $phone = $request->input('phone');
            $key = is_string($phone) && preg_match('/^09[0-9]{9}$/D', $phone) ? $phone : $request->ip();

            return Limit::perHour(5)->by($key)->response(function () {
                return response()->json(['message' => 'تعداد درخواست‌ها بیش از حد مجاز است، لطفاً بعداً تلاش کنید'], 429);
            });
        });

        RateLimiter::for('otp-verify', function (Request $request) {
            $phone = $request->input('phone');
            $key = is_string($phone) && preg_match('/^09[0-9]{9}$/D', $phone) ? $phone : $request->ip();

            return Limit::perMinute(10)->by($key);
        });

        RateLimiter::for('phone-change-verify', function (Request $request) {
            $user = $request->user('api');

            return Limit::perHour(5)->by($user ? 'user:'.$user->id : $request->ip());
        });

        RateLimiter::for('shahkar', function (Request $request) {
            // Key by the national code being verified (sent in the body),
            // falling back to IP. Prevents a shared Nginx IP blocking everyone.
            $nationalCode = $request->input('national_code');

            $key = is_string($nationalCode) && preg_match('/^[0-9]{10}$/D', $nationalCode) ? $nationalCode : $request->ip();

            return Limit::perHour(5)->by($key)->response(function () {
                return response()->json(['message' => 'تعداد درخواست‌ها بیش از حد مجاز است، لطفاً بعداً تلاش کنید'], 429);
            });
        });
    }

    private static function storeRichTextAttachment(RichEditor|MarkdownEditor $component, TemporaryUploadedFile $file): mixed
    {
        $optimizedFile = WebpConverter::convertUploadedFile($file);

        if ($optimizedFile === $file) {
            return self::storeOriginalRichTextAttachment($component, $file);
        }

        try {
            $path = $component->getFileAttachmentsDisk()->putFile(
                $component->getFileAttachmentsDirectory(),
                $optimizedFile,
                [
                    'mimetype' => 'image/webp',
                    'visibility' => $component->getFileAttachmentsVisibility(),
                ],
            );

            return is_string($path) ? $path : self::storeOriginalRichTextAttachment($component, $file);
        } catch (\Throwable $exception) {
            report($exception);

            return self::storeOriginalRichTextAttachment($component, $file);
        } finally {
            $temporaryPath = $optimizedFile->getRealPath();

            if ($temporaryPath && $optimizedFile !== $file && is_file($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }
    }

    private static function storeOriginalRichTextAttachment(RichEditor|MarkdownEditor $component, TemporaryUploadedFile $file): mixed
    {
        if (filled($savedFile = $component->defaultSaveUploadedFileAttachment($file))) {
            return $savedFile;
        }

        $path = $file->store($component->getFileAttachmentsDirectory(), [
            'disk' => $component->getFileAttachmentsDiskName(),
            'mimetype' => $file->getMimeType(),
        ]);

        if ($component->getFileAttachmentsVisibility() === 'public') {
            rescue(fn () => $component->getFileAttachmentsDisk()->setVisibility($path, 'public'), report: false);
        }

        return $path;
    }

    private function registerPolicies(): void
    {
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(ProductCategory::class, ProductCategoryPolicy::class);
        Gate::policy(Brand::class, BrandPolicy::class);
        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);
        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(ShippingMethod::class, ShippingMethodPolicy::class);
        Gate::policy(BlogPost::class, BlogPostPolicy::class);
        Gate::policy(BlogCategory::class, BlogCategoryPolicy::class);
        Gate::policy(BlogTag::class, BlogTagPolicy::class);
        Gate::policy(ContactMessage::class, ContactMessagePolicy::class);
        Gate::policy(DiscountCode::class, DiscountCodePolicy::class);
        Gate::policy(RoleModel::class, RolePolicy::class);
        Gate::policy(PermissionModel::class, PermissionPolicy::class);
    }

    private function registerFilamentDeleteAuthorization(): void
    {
        $configureAction = static function (Action $action): void {
            $isAuthorizedForDeletion = static function () use ($action): bool {
                if (! (auth()->user()?->isAdmin() ?? false)) {
                    return false;
                }

                if (($action instanceof DeleteAction || $action instanceof ForceDeleteAction) && ! $action->getRecord()) {
                    return true;
                }

                $response = $action->getHasActionsLivewire()?->getDefaultActionAuthorizationResponse($action);

                return $response?->allowed() ?? true;
            };

            $action
                ->visible(fn (): bool => auth()->user()?->isAdmin() ?? false)
                ->authorize($isAuthorizedForDeletion)
                ->authorizationNotification()
                ->authorizationMessage('فقط کاربر دارای نقش admin اجازه حذف دارد.');
        };

        DeleteAction::configureUsing($configureAction);
        ForceDeleteAction::configureUsing($configureAction);

        DeleteBulkAction::configureUsing(static function (DeleteBulkAction $action) use ($configureAction): void {
            $configureAction($action);
            $action->authorizeIndividualRecords();
        });

        ForceDeleteBulkAction::configureUsing(static function (ForceDeleteBulkAction $action) use ($configureAction): void {
            $configureAction($action);
            $action->authorizeIndividualRecords();
        });
    }
}
