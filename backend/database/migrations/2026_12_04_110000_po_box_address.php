<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Postal entries now go to the PO Box. Only replaces the old default, never an address set in admin.
    public function up(): void
    {
        $old = json_encode('CyberTech Vaults Ltd, Clyde Offices, 48 West George Street, Glasgow, G2 1BP');
        DB::table('settings')->where('key', 'postal_entry_address')->where('value', $old)->update(['value' => json_encode('CyberTech Vaults, PO Box 312, Selby, YO8 1FT')]);
        Cache::forget('settings.all');
    }

    public function down(): void {}
};
