<?php

namespace App\Filament\Pages\Products;

use App\Enums\Permission;
use App\Filament\Pages\Pricing\PricePreviewPage;
use App\Filament\Resources\Products\ProductResource;
use App\Models\Setting;
use App\Services\Pricing\DynamicPriceService;
use App\Services\Pricing\LaborCalculator;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Modules\Product\Models\Product;

/**
 * WordPress-style «Products Labor Coefficients» screen: every dynamically
 * priced product against each time period × labor role, edited as a percent
 * and stored as a coefficient. Periods are switched with the same tabs used
 * on the price preview page.
 */
class ManageProductPricing extends Page
{
    private const BULK_ROLE_PERCENTAGES_SETTING = 'zioto_pricing_labor_role_percentages';

    protected static ?string $slug = 'products/manage-pricing';

    protected static ?string $title = 'تنظیمات ضریب';

    protected string $view = 'filament.pages.manage-product-pricing';

    /**
     * @var list<array{slug: string, name: string, start: string, end: string}>
     */
    public array $periods = [];

    /**
     * @var list<array{slug: string, name: string}>
     */
    public array $roles = [];

    /** @var list<array{slug: string, name: string}> */
    public array $bulkRoles = [];

    /**
     * Slug of the time period shown as the active tab.
     */
    public string $activePeriod = '';

    public bool $isEditing = false;

    /**
     * @var list<array{id: int, name: string, edit_url: string, metal_label: string, weight: float}>
     */
    public array $rows = [];

    /**
     * Percent of labor per product → period → role. Kept in percent, converted
     * to a coefficient only when saved.
     *
     * @var array<int, array<string, array<string, float|string>>>
     */
    public array $values = [];

    public int $productCount = 0;

    /**
     * Bulk nightly uplift percent (e.g. 20 means nightly = daily + 20%).
     * Applied to the form values only; persisted via save().
     */
    public ?string $bulkNightlyPercent = null;

    /** @var array<string, string> */
    public array $bulkRolePercentages = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can(Permission::ProductPricing->value) ?? false;
    }

    public static function getNavigationLabel(): string
    {
        return 'ضریب محصولات';
    }

    public static function getNavigationGroup(): string
    {
        return 'قیمت‌گذاری زیوتو';
    }

    public static function getNavigationSort(): ?int
    {
        return 6;
    }

    public static function getNavigationIcon(): string
    {
        return 'heroicon-o-adjustments-horizontal';
    }

    public function mount(): void
    {
        $labor = app(LaborCalculator::class);

        $this->periods = array_values($labor->getTimePeriods());
        $this->roles = array_values($labor->getRoles());
        $this->bulkRoles = $this->getNonDefaultRoles();
        $savedPercentages = Setting::getValue(self::BULK_ROLE_PERCENTAGES_SETTING, []);

        foreach ($this->bulkRoles as $role) {
            $savedPercent = is_array($savedPercentages) ? ($savedPercentages[$role['slug']] ?? null) : null;
            $this->bulkRolePercentages[$role['slug']] = is_numeric($savedPercent)
                && (float) $savedPercent >= 0
                && (float) $savedPercent <= 1000
                ? (string) $savedPercent
                : '100';
        }
        $this->activePeriod = $this->resolveDefaultPeriod($labor);

        $service = app(DynamicPriceService::class);

        $products = Product::query()
            ->whereNotNull('price_board_item')
            ->where('weight', '>', 0)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->filter(fn (Product $product): bool => $service->isEligibleProduct($product));

        foreach ($products as $product) {
            $matrix = $product->labor_coefficients ?: [];

            $this->rows[] = [
                'id' => $product->getKey(),
                'name' => $product->name,
                'edit_url' => ProductResource::getUrl('edit', ['record' => $product]),
                'metal_label' => PricePreviewPage::BOARD_LABELS[$product->price_board_item] ?? $product->price_board_item,
                'weight' => (float) $product->weight,
            ];

            foreach ($this->periods as $period) {
                foreach ($this->roles as $role) {
                    $coefficient = (float) ($matrix[$period['slug']][$role['slug']] ?? 1.0);
                    $this->values[$product->getKey()][$period['slug']][$role['slug']] = round($coefficient * 100, 7);
                }
            }
        }

        $this->productCount = count($this->rows);
    }

    /**
     * Switch the visible time period tab.
     */
    public function setPeriod(string $periodSlug): void
    {
        if (! in_array($periodSlug, array_column($this->periods, 'slug'), true)) {
            return;
        }

        $this->activePeriod = $periodSlug;
    }

    public function toggleEdit(): void
    {
        $this->isEditing = ! $this->isEditing;
    }

    /**
     * Fill every nightly cell from its daily cell plus the bulk percent.
     */
    public function applyBulkNightlyPercent(): void
    {
        $slugs = array_column($this->periods, 'slug');

        if (! in_array('daily', $slugs, true) || ! in_array('nightly', $slugs, true)) {
            Notification::make()
                ->title('خطا')
                ->body('بازه‌های روزانه و شبانه یافت نشد.')
                ->danger()
                ->send();

            return;
        }

        $percent = is_numeric($this->bulkNightlyPercent) ? (float) $this->bulkNightlyPercent : null;

        if ($percent === null || $percent < 0 || $percent > 1000) {
            Notification::make()
                ->title('خطا')
                ->body('درصد معتبر وارد کنید (۰ تا ۱۰۰۰).')
                ->danger()
                ->send();

            return;
        }

        $factor = 1 + $percent / 100;
        $applied = 0;

        foreach ($this->values as $productId => $periodValues) {
            foreach ($this->roles as $role) {
                $daily = $periodValues['daily'][$role['slug']] ?? null;

                if (! is_numeric($daily)) {
                    continue;
                }

                $this->values[$productId]['nightly'][$role['slug']] = round((float) $daily * $factor, 7);
                $applied++;
            }
        }

        Notification::make()
            ->title('اعمال شد')
            ->body("اجرت شبانه {$applied} سلول {$percent}٪ بیشتر از روزانه شد. برای ثبت نهایی، ذخیره را بزنید.")
            ->success()
            ->send();
    }

    /**
     * Fill every non-default role from the default role using its percentage.
     */
    public function applyBulkRolePercentages(): void
    {
        $defaultRole = $this->getDefaultRole();
        $roles = $this->getNonDefaultRoles();

        if ($defaultRole === null || $roles === []) {
            Notification::make()
                ->title('خطا')
                ->body('نقش پیش‌فرض یا نقش دیگری برای اعمال گروهی پیدا نشد.')
                ->danger()
                ->send();

            return;
        }

        if (! $this->hasValidBulkRolePercentages($roles)) {
            return;
        }

        $applied = 0;

        foreach ($this->values as $productId => $periodValues) {
            foreach ($periodValues as $periodSlug => $roleValues) {
                $defaultValue = $roleValues[$defaultRole['slug']] ?? null;

                if (! is_numeric($defaultValue)) {
                    continue;
                }

                foreach ($roles as $role) {
                    $percent = (float) $this->bulkRolePercentages[$role['slug']];
                    $this->values[$productId][$periodSlug][$role['slug']] = round((float) $defaultValue * $percent / 100, 7);
                    $applied++;
                }
            }
        }

        Notification::make()
            ->title('اعمال شد')
            ->body("درصد نقش‌ها در {$applied} خانه از نقش پایه محاسبه شد. برای ثبت نهایی، ذخیره را بزنید.")
            ->success()
            ->send();
    }

    public function save(): void
    {
        if (! auth()->user()?->can(Permission::ProductPricing->value)) {
            Notification::make()
                ->title('دسترسی غیرمجاز')
                ->danger()
                ->send();

            return;
        }

        if ($this->values === []) {
            Notification::make()
                ->title('خطا')
                ->body('هیچ محصولی برای بروزرسانی وجود ندارد.')
                ->danger()
                ->send();

            return;
        }

        $bulkRoles = $this->getNonDefaultRoles();

        if (! $this->hasValidBulkRolePercentages($bulkRoles)) {
            return;
        }

        $previous = Product::query()
            ->whereIn('id', array_keys($this->values))
            ->pluck('labor_coefficients', 'id');

        $updated = 0;

        foreach ($this->values as $productId => $periodValues) {
            $stored = $previous[$productId] ?: [];
            $matrix = [];

            foreach ($periodValues as $periodSlug => $roleValues) {
                foreach ($roleValues as $roleSlug => $percent) {
                    $matrix[$periodSlug][$roleSlug] = is_numeric($percent)
                        ? round(max(0, (float) $percent) / 100, 9)
                        : (float) ($stored[$periodSlug][$roleSlug] ?? 1.0);
                }
            }

            $product = Product::find($productId);

            if ($product !== null) {
                $product->update(['labor_coefficients' => $matrix]);
                $updated++;
            }
        }

        $savedPercentages = [];

        foreach ($bulkRoles as $role) {
            $savedPercentages[$role['slug']] = (string) $this->bulkRolePercentages[$role['slug']];
        }

        Setting::updateOrCreate(
            ['key' => self::BULK_ROLE_PERCENTAGES_SETTING],
            [
                'value' => json_encode($savedPercentages),
                'type' => 'json',
                'category' => 'pricing',
                'label' => 'درصد نقش‌های اجرت نسبت به پایه',
            ],
        );

        $this->isEditing = false;

        Notification::make()
            ->title('ذخیره شد')
            ->body("{$updated} محصول بروزرسانی شد.")
            ->success()
            ->send();
    }

    private function resolveDefaultPeriod(LaborCalculator $labor): string
    {
        $slugs = array_column($this->periods, 'slug');
        $current = $labor->getCurrentTimePeriod();

        return in_array($current, $slugs, true) ? $current : (string) ($slugs[0] ?? '');
    }

    /** @return array{slug: string, name: string}|null */
    private function getDefaultRole(): ?array
    {
        foreach ($this->roles as $role) {
            if (($role['is_default'] ?? false) === true) {
                return $role;
            }
        }

        foreach ($this->roles as $role) {
            if ($role['slug'] === 'basic') {
                return $role;
            }
        }

        return null;
    }

    /** @return list<array{slug: string, name: string}> */
    private function getNonDefaultRoles(): array
    {
        $defaultRole = $this->getDefaultRole();

        return array_values(array_filter(
            $this->roles,
            fn (array $role): bool => $defaultRole === null || $role['slug'] !== $defaultRole['slug'],
        ));
    }

    /** @param list<array{slug: string, name: string}> $roles */
    private function hasValidBulkRolePercentages(array $roles): bool
    {
        foreach ($roles as $role) {
            $percent = $this->bulkRolePercentages[$role['slug']] ?? null;

            if (! is_numeric($percent) || (float) $percent < 0 || (float) $percent > 1000) {
                Notification::make()
                    ->title('خطا')
                    ->body("درصد نقش {$role['name']} معتبر نیست (۰ تا ۱۰۰۰).")
                    ->danger()
                    ->send();

                return false;
            }
        }

        return true;
    }
}
