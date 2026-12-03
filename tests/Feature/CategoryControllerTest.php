<?php

namespace Tests\Feature;

use App\Models\Profile;
use Tests\TestCase;

class CategoryControllerTest extends TestCase
{
    public function test_only_admin_can_open_the_category_and_price_page(): void
    {
        $this->actingAs(Profile::where('role', 'officer')->firstOrFail());
        $this->get(route('admin.categories.index'))->assertForbidden();
        $this->get(route('admin.dashboard'))->assertOk()->assertDontSee(route('admin.categories.index'));

        $this->actingAs(Profile::where('role', 'admin')->firstOrFail());
        $this->get(route('admin.categories.index'))->assertOk()->assertSee('Katalog Komoditas');
        $this->get(route('admin.dashboard'))->assertOk()->assertSee(route('admin.categories.index'));
    }
}
