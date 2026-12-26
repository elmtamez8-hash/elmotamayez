<?php

declare(strict_types=1);

use App\Models\User;
use Filament\Facades\Filament;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Livewire\Livewire;

/*
| A sortable header, a search box and a filter are queries nobody runs until an
| officer presses one: «المرحلة» on the school years answered 500 while the page
| itself opened. Every table of the panel is walked, so a new one is covered.
|
| ⚠️ The query is run HERE, not left to the page: a paginator that counts zero
| rows never sends the ordered query, and most tables are empty in a test.
*/
it('runs every sort, search and filter of every table of the panel', function (): void {
    $this->actingAs(User::factory()->create(['is_super_admin' => true]));
    $panel = Filament::getPanel('admin');
    Filament::setCurrentPanel($panel);

    $pages = $panel->getPages();
    foreach ($panel->getResources() as $resource) {
        foreach ($resource::getPages() as $registration) {
            $pages[] = $registration->getPage();
        }
    }

    $failed = [];
    $ran = 0;

    foreach ($pages as $page) {
        if (! is_subclass_of($page, HasTable::class)) {
            continue;
        }

        $component = Livewire::test($page)->instance();
        $table = $component->getTable();
        $tries = $table->isSearchable() ? ['search' => ['tableSearch' => "ا'%"]] : [];

        foreach ($table->getColumns() as $column) {
            if ($column->isSortable()) {
                $tries['sort '.$column->getName()] = ['tableSort' => $column->getName().':asc'];
            }
        }

        foreach ($table->getFilters() as $filter) {
            $value = $filter instanceof SelectFilter
                ? ['value' => array_key_first($filter->getOptions()) ?? 1, 'values' => [1]]
                : ['isActive' => true, 'value' => true];
            $tries['filter '.$filter->getName()] = ['tableFilters' => [$filter->getName() => $value]];
        }

        foreach ($tries as $what => $state) {
            $component->tableSearch = '';
            $component->tableSort = null;
            $component->tableFilters = [];

            foreach ($state as $property => $value) {
                $component->{$property} = $value;
            }

            try {
                $component->getFilteredSortedTableQuery()?->limit(1)->get();
                $ran++;
            } catch (Throwable $e) {
                $failed[] = class_basename($page).' · '.$what.' · '.$e->getMessage();
            }
        }
    }

    expect($failed)->toBe([])->and($ran)->toBeGreaterThan(100);
});
