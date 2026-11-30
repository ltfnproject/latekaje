<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @return array<int, array{old_key: string, old_label: string, new_key: string, new_label: string}>
     */
    private function classMappings(): array
    {
        return [
            ['old_key' => 'x_tjkt_1', 'old_label' => 'X TJKT 1', 'new_key' => 'x_tjkt_a', 'new_label' => 'X TJKT A'],
            ['old_key' => 'x_tjkt_2', 'old_label' => 'X TJKT 2', 'new_key' => 'x_tjkt_b', 'new_label' => 'X TJKT B'],
            ['old_key' => 'xi_tjkt_1', 'old_label' => 'XI TJKT 1', 'new_key' => 'xi_tjkt_a', 'new_label' => 'XI TJKT A'],
            ['old_key' => 'xi_tjkt_2', 'old_label' => 'XI TJKT 2', 'new_key' => 'xi_tjkt_b', 'new_label' => 'XI TJKT B'],
            ['old_key' => 'xii_tjkt_1', 'old_label' => 'XII TJKT 1', 'new_key' => 'xii_tjkt_a', 'new_label' => 'XII TJKT A'],
            ['old_key' => 'xii_tjkt_2', 'old_label' => 'XII TJKT 2', 'new_key' => 'xii_tjkt_b', 'new_label' => 'XII TJKT B'],
        ];
    }

    public function up(): void
    {
        if (! Schema::hasTable('groups')) {
            return;
        }

        $now = now();
        $hasMembers = Schema::hasTable('members') && Schema::hasColumn('members', 'group');
        $hasLoans = Schema::hasTable('loans') && Schema::hasColumn('loans', 'group');

        foreach ($this->classMappings() as $map) {
            $target = DB::table('groups')
                ->where('key', $map['new_key'])
                ->orWhere('label', $map['new_label'])
                ->first();

            $legacy = DB::table('groups')
                ->where('key', $map['old_key'])
                ->orWhere('label', $map['old_label'])
                ->first();

            if ($legacy && ! $target) {
                DB::table('groups')
                    ->where('id', $legacy->id)
                    ->update([
                        'key' => $map['new_key'],
                        'label' => $map['new_label'],
                        'updated_at' => $now,
                    ]);
            } elseif ($legacy && $target) {
                DB::table('groups')
                    ->where('id', $target->id)
                    ->update([
                        'key' => $map['new_key'],
                        'label' => $map['new_label'],
                        'updated_at' => $now,
                    ]);

                if ($legacy->id !== $target->id) {
                    DB::table('groups')->where('id', $legacy->id)->delete();
                }
            } elseif (! $target) {
                DB::table('groups')->insert([
                    'key' => $map['new_key'],
                    'label' => $map['new_label'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            if ($hasMembers) {
                DB::table('members')
                    ->where('group', $map['old_label'])
                    ->update([
                        'group' => $map['new_label'],
                        'updated_at' => $now,
                    ]);
            }

            if ($hasLoans) {
                DB::table('loans')
                    ->where('group', $map['old_label'])
                    ->update([
                        'group' => $map['new_label'],
                        'updated_at' => $now,
                    ]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('groups')) {
            return;
        }

        $now = now();
        $hasMembers = Schema::hasTable('members') && Schema::hasColumn('members', 'group');
        $hasLoans = Schema::hasTable('loans') && Schema::hasColumn('loans', 'group');

        foreach ($this->classMappings() as $map) {
            $current = DB::table('groups')
                ->where('key', $map['new_key'])
                ->orWhere('label', $map['new_label'])
                ->first();

            $legacy = DB::table('groups')
                ->where('key', $map['old_key'])
                ->orWhere('label', $map['old_label'])
                ->first();

            if ($current && ! $legacy) {
                DB::table('groups')
                    ->where('id', $current->id)
                    ->update([
                        'key' => $map['old_key'],
                        'label' => $map['old_label'],
                        'updated_at' => $now,
                    ]);
            }

            if ($hasMembers) {
                DB::table('members')
                    ->where('group', $map['new_label'])
                    ->update([
                        'group' => $map['old_label'],
                        'updated_at' => $now,
                    ]);
            }

            if ($hasLoans) {
                DB::table('loans')
                    ->where('group', $map['new_label'])
                    ->update([
                        'group' => $map['old_label'],
                        'updated_at' => $now,
                    ]);
            }
        }
    }
};
