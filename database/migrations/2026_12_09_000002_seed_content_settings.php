<?php

use App\Models\Setting;
use App\Support\ContentFields;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * The content manager's field catalogue, written once so each key exists
     * with its section, control kind, label and description.
     *
     * From here the dashboard is the only writer: `Setting::put()` updates the
     * value and never the declared type, so a field cannot change shape under
     * the form that edits it. The defaults are the copy the product ships
     * with and every one of them is meant to be overwritten.
     */
    public function up(): void
    {
        foreach (ContentFields::rows() as $row) {
            Setting::updateOrCreate(['key' => $row['key']], $row);
        }
    }

    public function down(): void
    {
        Setting::whereIn('key', ContentFields::keys())->delete();
    }
};
