<?php

namespace App\Filament\Pages;

use App\Enums\Permission;
use Ariaieboy\Jalali\CalendarUtils;
use Ariaieboy\Jalali\Jalali;
use Filament\Pages\Dashboard as BaseDashboard;

class Dashboard extends BaseDashboard
{
    // use HasAnalyticsFiltersForm;

    public static function canAccess(): bool
    {
        return auth()->user()?->can(Permission::DashboardView->value) ?? false;
    }

    /**
     * @return int|array<string, int>
     */
    public function getColumns(): int|array
    {
        return ['@lg' => 2, '@2xl' => 3];
    }

    public function getSubheading(): ?string
    {
        $date = Jalali::now()->toFormattedDayDateString();

        return CalendarUtils::convertNumbers($date);
    }
}
