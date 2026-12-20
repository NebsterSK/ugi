<?php

namespace App\Livewire;

use App\Models\Entry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Rappasoft\LaravelLivewireTables\DataTableComponent;
use Rappasoft\LaravelLivewireTables\Views\Column;
use Rappasoft\LaravelLivewireTables\Views\Columns\LinkColumn;

class NewEntryTable extends DataTableComponent
{
    /** @var class-string<Entry> */
    protected $model = Entry::class;

    public function configure(): void
    {
        $this->setPrimaryKey('id');
        $this->setTableAttributes([
            'class' => 'table-bordered table-striped table-hover text-nowrap',
        ]);
        $this->setDefaultSort('id', 'desc');
        $this->setTdAttributes(fn (Column $column, Entry $row): array => $column->isField('price_per_sqm')
            ? ['style' => '--bs-table-bg: '.$row->price_per_sqm_background]
            : []);
        $this->setBulkActions([
            'markSelectedAsViewed' => 'View',
            'deleteSelected' => 'Delete',
        ]);
        $this->setBulkActionConfirms(['deleteSelected']);
        $this->setBulkActionConfirmMessage('deleteSelected', 'Delete the selected entries?');
    }

    /**
     * Mark the selected entries as seen, which moves them from New to Seen.
     */
    public function markSelectedAsViewed(): void
    {
        Entry::query()->newState()->whereKey($this->getSelected())->update(['seen_at' => now()]);

        $this->clearSelected();
    }

    public function deleteSelected(): void
    {
        Entry::query()->newState()->whereKey($this->getSelected())->delete();

        $this->clearSelected();
    }

    /**
     * @return array<int, Column>
     */
    public function columns(): array
    {
        return [
            Column::make('ID', 'id')
                ->searchable()
                ->sortable(),

            LinkColumn::make('Title')
                ->searchable(fn (Builder $query, $searchTerm) => $query->orWhere('title', 'LIKE', "%{$searchTerm}%"))
                // @phpstan-ignore method.notFound (Column::make() is typed Column but returns static, a LinkColumn here)
                ->title(fn ($row) => Str::of($row->title)->limit(70))
                ->location(fn ($row) => route('entries.show', $row)),
            Column::make('Rooms', 'rooms')
                ->searchable()
                ->sortable(),
            Column::make('Area', 'area')
                ->searchable()
                ->sortable(),
            Column::make('District', 'district')
                ->searchable()
                ->sortable(),
            Column::make('Price', 'price')
                ->searchable()
                ->sortable()
                ->format(fn ($value, Entry $row, Column $column) => number_format($value, 0, ',', ' ')),
            Column::make('Price per m2', 'price_per_sqm')
                ->searchable()
                ->sortable()
                ->format(fn ($value, Entry $row, Column $column) => '<span'.($row->is_price_per_sqm_extreme ? ' class="fw-bold"' : '').'>'.number_format($value, 0, ',', ' ').'</span>')
                ->html(),

            Column::make('Created at', 'created_at')
                ->searchable()
                ->sortable()
                ->format(fn ($value, Entry $row, Column $column) => $value->format('Y-m-d')),
        ];
    }

    /**
     * @return Builder<Entry>
     */
    public function builder(): Builder
    {
        return Entry::newState()->select([
            'id',
            'title',
            'created_at',
        ]);
    }
}
