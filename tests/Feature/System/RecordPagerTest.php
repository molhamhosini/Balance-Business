<?php

namespace Tests\Feature\System;

use App\Filament\Admin\Resources\VehicleResource;
use App\Filament\Admin\Resources\VehicleResource\Pages\ListVehicles;
use App\Filament\Admin\Resources\VehicleResource\Pages\ViewVehicle;
use App\Models\User;
use App\Models\Vehicle;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Accounting\AccountingTestCase;

class RecordPagerTest extends AccountingTestCase
{
    public function test_record_page_steps_through_the_list_order(): void
    {
        $pro = User::factory()->create();
        $pro->assignRole('pro_officer');
        $pro->companies()->attach($this->company);
        $this->actingAs($pro);
        Filament::setTenant($this->company);
        $c = Vehicle::create(['company_id' => $this->company->id, 'plate_no' => 'C-300']);
        $a = Vehicle::create(['company_id' => $this->company->id, 'plate_no' => 'A-100']);
        $b = Vehicle::create(['company_id' => $this->company->id, 'plate_no' => 'B-200']);
        $url = fn ($v) => VehicleResource::getUrl('view', ['record' => $v]);

        // without the list: record order (id)
        Livewire::test(ViewVehicle::class, ['record' => $a->getRouteKey()])
            ->assertSee($url($c), false)->assertSee($url($b), false);

        // list sorted by plate: A, B, C
        Livewire::test(ListVehicles::class);
        Livewire::test(ViewVehicle::class, ['record' => $b->getRouteKey()])
            ->assertSee($url($a), false)->assertSee($url($c), false)->assertSee('2 من 3');
        Livewire::test(ViewVehicle::class, ['record' => $a->getRouteKey()])
            ->assertSee($url($b), false)->assertDontSee($url($c), false)->assertSee('1 من 3');

        // a search narrows the list
        Livewire::test(ListVehicles::class)->searchTable('B-200');
        Livewire::test(ViewVehicle::class, ['record' => $b->getRouteKey()])->assertDontSee($url($a), false)->assertDontSee($url($c), false);
    }
}
