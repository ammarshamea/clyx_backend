<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Data only, no row is deleted.
 * - Projects still showing stock Unsplash photos are hidden from the public site until real work is uploaded.
 * - "Flafelcom" (real photos) and "Falafelcom" (stock photo, no category) are the same falafel brand:
 *   the real one keeps its photos under the correct spelling "Falafelcom"; the placeholder stays hidden.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('projects')
            ->where('image', 'like', '%images.unsplash.com%')
            ->update(['is_active' => false, 'updated_at' => now()]);

        $real = DB::table('projects')->where('slug', 'flafelcom')->first();
        if (! $real) {
            return;
        }
        $placeholder = DB::table('projects')->where('slug', 'falafelcom')->first();
        if ($placeholder) {
            DB::table('projects')->where('id', $placeholder->id)->update([
                'slug' => 'falafelcom-placeholder-'.$placeholder->id,
                'is_active' => false,
                'updated_at' => now(),
            ]);
        }
        DB::table('projects')->where('id', $real->id)->update([
            'slug' => 'falafelcom',
            'title' => 'Falafelcom',
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $real = DB::table('projects')->where('slug', 'falafelcom')->first();
        if ($real) {
            DB::table('projects')->where('id', $real->id)->update(['slug' => 'flafelcom', 'title' => 'Flafelcom']);
        }
        $placeholder = DB::table('projects')->where('slug', 'like', 'falafelcom-placeholder-%')->first();
        if ($placeholder) {
            DB::table('projects')->where('id', $placeholder->id)->update(['slug' => 'falafelcom']);
        }
    }
};
