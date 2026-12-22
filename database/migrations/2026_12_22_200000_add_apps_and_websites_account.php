<?php

use App\Services\Accounting\CompanySetup;
use Illuminate\Database\Migrations\Migration;

/** Account 6240 «Apps and websites subscriptions» for the new government relations fee kind (marketing uses 6310). */
return new class extends Migration
{
    public function up(): void
    {
        app(CompanySetup::class)->upgradeAll();
    }

    public function down(): void {}
};
