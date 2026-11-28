<?php

use App\Models\SystemSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Chiffre les secrets déjà enregistrés en clair dans system_settings (SystemSetting::SECRET_KEYS).
 * Idempotent : une ligne déjà de type « encrypted » n'est pas rechiffrée.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('system_settings')
            ->whereIn('key', SystemSetting::SECRET_KEYS)
            ->where(fn ($q) => $q->where('type', '!=', 'encrypted')->orWhereNull('type'))
            ->get(['id', 'key', 'value']);

        foreach ($rows as $row) {
            $value = (string) ($row->value ?? '');
            DB::table('system_settings')->where('id', $row->id)->update([
                'type' => 'encrypted',
                'value' => $value === '' ? '' : Crypt::encryptString($value),
            ]);
            Cache::forget('system_setting_' . $row->key);
        }
    }

    public function down(): void
    {
        $rows = DB::table('system_settings')
            ->whereIn('key', SystemSetting::SECRET_KEYS)
            ->where('type', 'encrypted')
            ->get(['id', 'key', 'value']);

        foreach ($rows as $row) {
            $value = (string) ($row->value ?? '');
            DB::table('system_settings')->where('id', $row->id)->update([
                'type' => 'string',
                'value' => $value === '' ? '' : Crypt::decryptString($value),
            ]);
            Cache::forget('system_setting_' . $row->key);
        }
    }
};
