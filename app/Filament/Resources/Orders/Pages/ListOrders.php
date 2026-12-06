<?php

namespace App\Filament\Resources\Orders\Pages;

use App\Filament\Resources\Orders\Exports\OrderExcelExport;
use App\Filament\Resources\Orders\OrderResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs as SchemaTabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\View\PanelsRenderHook;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;
use Modules\Order\Models\Order;
use Morilog\Jalali\Jalalian;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    protected static ?string $title = 'لیست سفارشات';

    #[Url(as: 'platform')]
    public string $activePlatform = 'all';

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('سفارش جدید'),

            Action::make('export_current_month')
                ->label('خروجی اکسل ماه جاری')
                ->icon('heroicon-o-arrow-down-tray')
                ->authorize('order.view')
                ->action(function () {
                    $now = Jalalian::now();
                    $startDate = $now->getFirstDayOfMonth()->toCarbon()->startOfDay();
                    $endDate = $now->getEndDayOfMonth()->toCarbon()->endOfDay();

                    $query = Order::query()
                        ->whereBetween('created_at', [$startDate, $endDate]);

                    return app(OrderExcelExport::class)->exportFromQuery($query);
                }),
        ];
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make('سفارشات فعال')
                ->query(fn ($query) => $query->where('status', '!=', 'cancelled'))
                ->badge(fn () => Order::where('status', '!=', 'cancelled')->count())
                ->extraAttributes(fn (): array => $this->activeTabAttributes('activeTab', 'all')),
            'pending' => Tab::make('در انتظار بررسی')
                ->query(fn ($query) => $query->where('status', 'pending'))
                ->badge(fn () => Order::where('status', 'pending')->count())
                ->extraAttributes(fn (): array => $this->activeTabAttributes('activeTab', 'pending')),
            'confirmed' => Tab::make('تایید شده')
                ->query(fn ($query) => $query->where('status', 'confirmed'))
                ->badge(fn () => Order::where('status', 'confirmed')->count())
                ->extraAttributes(fn (): array => $this->activeTabAttributes('activeTab', 'confirmed')),
            'completed' => Tab::make('تکمیل شده')
                ->query(fn ($query) => $query->where('status', 'completed'))
                ->badge(fn () => Order::where('status', 'completed')->count())
                ->extraAttributes(fn (): array => $this->activeTabAttributes('activeTab', 'completed')),
            'cancelled' => Tab::make('لغو شده')
                ->query(fn ($query) => $query->where('status', 'cancelled'))
                ->badge(fn () => Order::where('status', 'cancelled')->count())
                ->extraAttributes(fn (): array => $this->activeTabAttributes('activeTab', 'cancelled')),
        ];
    }

    protected function modifyQueryWithActiveTab(Builder $query, bool $isResolvingRecord = false): Builder
    {
        $query = parent::modifyQueryWithActiveTab($query, $isResolvingRecord);

        if (in_array($this->activePlatform, ['main', 'nopay', 'tapsi'], true)) {
            $query->where('platform', $this->activePlatform);
        }

        return $query;
    }

    private function activeTabAttributes(string $property, string $tab): array
    {
        return $this->{$property} === $tab
            ? ['style' => 'background-color: var(--primary-100);']
            : [];
    }

    public function updatedActivePlatform(): void
    {
        $this->resetPage();
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(1)
                    ->schema([
                        Section::make('وضعیت سفارش')
                            ->compact()
                            ->schema([
                                $this->getTabsContentComponent()
                                    ->contained(false)
                                    ->scrollable()
                                    ->extraAttributes(['class' => 'min-w-0 max-w-full']),
                            ])
                            ->extraAttributes(['style' => 'width: fit-content; max-width: 100%; margin-inline-end: auto;']),
                        Section::make('پلتفرم')
                            ->compact()
                            ->schema([
                                SchemaTabs::make('پلتفرم')
                                    ->key('platformTabs')
                                    ->livewireProperty('activePlatform')
                                    ->tabs([
                                        'all' => Tab::make('همه پلتفرم‌ها')
                                            ->badge(fn (): int => Order::withoutTenantScope()->count())
                                            ->extraAttributes(fn (): array => $this->activeTabAttributes('activePlatform', 'all')),
                                        'main' => Tab::make('زیوتو')
                                            ->badge(fn (): int => Order::withoutTenantScope()->where('platform', 'main')->count())
                                            ->extraAttributes(fn (): array => $this->activeTabAttributes('activePlatform', 'main')),
                                        'nopay' => Tab::make('نوپی')
                                            ->badge(fn (): int => Order::withoutTenantScope()->where('platform', 'nopay')->count())
                                            ->extraAttributes(fn (): array => $this->activeTabAttributes('activePlatform', 'nopay')),
                                        'tapsi' => Tab::make('تپسی‌شاپ')
                                            ->badge(fn (): int => Order::withoutTenantScope()->where('platform', 'tapsi')->count())
                                            ->extraAttributes(fn (): array => $this->activeTabAttributes('activePlatform', 'tapsi')),
                                    ])
                                    ->contained(false)
                                    ->scrollable()
                                    ->extraAttributes(['class' => 'min-w-0 max-w-full']),
                            ])
                            ->extraAttributes(['style' => 'width: fit-content; max-width: 100%; margin-inline-end: auto;']),
                    ])
                    ->dense()
                    ->extraAttributes(['style' => 'row-gap: 0.5rem;'])
                    ->columnSpanFull(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                EmbeddedTable::make(),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
            ]);
    }
}
